<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DiscourseAdminRoleTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://forum.example.test/session/sso_login';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'auth.backend_admin.enabled' => true,
            'auth.backend_admin.email' => 'admin@example.test',
            'auth.backend_admin.password' => 'test-admin-password',
            'bridge.mock_mode' => false,
            'bridge.zalo.web_app_scope' => 'web',
            'bridge.zalo.miniapp_app_scope' => 'miniapp',
            'bridge.discourse.callback' => self::CALLBACK,
            'bridge.discourse.secret' => str_repeat('s', 40),
            'bridge.discourse.require_authentik' => false,
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_users' => true,
            'services.authentik.provision_token' => 'test-token',
            'services.authentik.web.enabled' => true,
            'services.authentik.web.client_id' => 'test-client',
            'services.authentik.web.client_secret' => 'test-client-secret',
            'services.authentik.web.signing_key' => base64_encode('test-public-key'),
        ]);
        $this->artisan('backend:sync-admin')->assertSuccessful();
    }

    public function test_admin_search_requires_a_verified_unambiguous_phone_or_the_web_account_code(): void
    {
        $user = $this->webUser();
        $phone = '0900000123';
        $phoneIdentity = $user->externalIdentities()->create([
            'provider' => 'zalo',
            'app_scope' => 'miniapp',
            'external_subject' => 'miniapp-one',
            'phone_lookup_hash' => hash_hmac('sha256', '84'.substr($phone, 1), (string) config('app.key')),
        ]);
        $lookup = ['discourse_role_lookup' => '0900 000 123'];

        $this->actingAs($user, 'web');
        $this->post('/admin/discourse-admins/find', $lookup)->assertRedirect('/admin/login');
        $this->post('/admin/discourse-admins', $this->roleInput($user, true))->assertRedirect('/admin/login');
        $this->assertDatabaseEmpty('discourse_admin_roles');

        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->get('/admin')->assertOk()->assertSee('Quản trị viên Discourse');
        $this->post('/admin/discourse-admins/find', $lookup)
            ->assertSessionHasErrors('discourse_role_lookup')->assertSessionMissing('_old_input.discourse_role_lookup');

        $phoneIdentity->update(['phone_verified_at' => now()]);
        $this->post('/admin/discourse-admins/find', $lookup)->assertRedirect('/admin/discourse-admins');
        $this->get('/admin/discourse-admins')->assertOk()->assertSee($user->bridge_subject)->assertDontSee($phone);

        $this->webUser()->externalIdentities()->create([
            'provider' => 'zalo',
            'app_scope' => 'miniapp',
            'external_subject' => 'miniapp-two',
            'phone_lookup_hash' => hash_hmac('sha256', $phone, (string) config('app.key')),
            'phone_verified_at' => now(),
        ]);
        $this->post('/admin/discourse-admins/find', $lookup)->assertSessionHasErrors('discourse_role_lookup');
        $this->post('/admin/discourse-admins/find', ['discourse_role_lookup' => $user->bridge_subject])
            ->assertRedirect('/admin/discourse-admins');
        $this->get('/admin/discourse-admins')->assertSee($user->bridge_subject);
    }

    public function test_discourse_admin_role_requires_authentik_and_only_affects_the_selected_account_and_forum(): void
    {
        $user = $this->webUser();
        $other = $this->webUser();
        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post('/admin/discourse-admins', ['forum_callback' => 'https://wrong.example.test/session/sso_login'] + $this->roleInput($user, true))
            ->assertConflict();
        $this->post('/admin/discourse-admins', $this->roleInput($other, false))->assertRedirect('/admin/discourse-admins');
        $this->assertDatabaseEmpty('discourse_admin_roles');
        $this->post('/admin/discourse-admins', $this->roleInput($user, true))->assertRedirect('/admin/discourse-admins');
        $this->get('/admin/discourse-admins')->assertOk()->assertSee('Thu hồi quyền');
        $this->assertDatabaseHas('audit_events', ['event' => 'discourse.admin_granted', 'user_id' => $user->id]);

        Http::preventStrayRequests();
        Http::fake(['https://authentik.example.test/api/v3/core/users/*' => Http::response(['results' => [[
            'username' => 'zalo-'.$user->bridge_subject,
            'attributes' => ['zalo_bridge_sub' => $user->bridge_subject],
        ]]])]);

        $this->actingAs($user, 'web')->withSession([
            'bridge.live_zalo_user' => $user->bridge_subject,
            'bridge.authentik_web_verified_user' => $other->bridge_subject,
        ]);
        $location = $this->get($this->loginUrl(self::CALLBACK))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://authentik.example.test/application/o/authorize/', $location);

        $this->withSession(['bridge.authentik_web_verified_user' => $user->bridge_subject]);
        $this->get('/me')->assertSee($user->bridge_subject);
        $payload = $this->payload($this->get('/auth/discourse')->assertRedirect()->headers->get('Location'), self::CALLBACK);
        $this->assertSame($user->bridge_subject, $payload['external_id']);
        $this->assertSame('true', $payload['admin']);

        $otherForum = 'https://other.example.test/session/sso_login';
        config(['bridge.discourse.callback' => $otherForum]);
        Route::getRoutes()->getByName('auth.discourse')->flushController();
        $location = $this->get($this->loginUrl($otherForum))->assertRedirect()->headers->get('Location');
        $this->assertArrayNotHasKey('admin', $this->payload($location, $otherForum));
        config(['bridge.discourse.callback' => self::CALLBACK]);
        Route::getRoutes()->getByName('auth.discourse')->flushController();

        $this->actingAs($other, 'web')->withSession(['bridge.live_zalo_user' => $other->bridge_subject]);
        $location = $this->get($this->loginUrl(self::CALLBACK))->assertRedirect()->headers->get('Location');
        $this->assertArrayNotHasKey('admin', $this->payload($location, self::CALLBACK));

        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post('/admin/discourse-admins', $this->roleInput($user, false))->assertRedirect('/admin/discourse-admins');
        $this->assertDatabaseHas('audit_events', ['event' => 'discourse.admin_revoked', 'user_id' => $user->id]);
        $this->actingAs($user, 'web')->withSession(['bridge.live_zalo_user' => $user->bridge_subject]);
        $location = $this->get($this->loginUrl(self::CALLBACK))->assertRedirect()->headers->get('Location');
        $this->assertSame('false', $this->payload($location, self::CALLBACK)['admin']);
    }

    private function webUser(): User
    {
        $user = User::factory()->create(['bridge_subject' => (string) Str::uuid()]);
        $user->externalIdentities()->create([
            'provider' => 'zalo', 'app_scope' => 'web', 'external_subject' => (string) Str::uuid(),
        ]);

        return $user;
    }

    private function roleInput(User $user, bool $enabled): array
    {
        return ['subject' => $user->bridge_subject, 'enabled' => $enabled, 'forum_callback' => self::CALLBACK];
    }

    private function loginUrl(string $callback): string
    {
        $sso = base64_encode(http_build_query(['nonce' => Str::random(32), 'return_sso_url' => $callback]));

        return '/auth/discourse?'.http_build_query([
            'sso' => $sso, 'sig' => hash_hmac('sha256', $sso, config('bridge.discourse.secret')),
        ]);
    }

    private function payload(string $location, string $callback): array
    {
        $this->assertStringStartsWith($callback.'?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(hash_hmac('sha256', $query['sso'], config('bridge.discourse.secret')), $query['sig']);
        parse_str(base64_decode($query['sso'], true), $payload);

        return $payload;
    }
}
