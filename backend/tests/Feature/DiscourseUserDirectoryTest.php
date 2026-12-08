<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\DiscourseUserContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DiscourseUserDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private const FORUM = 'https://forum.example.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bridge.mock_mode' => false,
            'bridge.discourse.callback' => self::FORUM.'/session/sso_login',
            'bridge.discourse.secret' => str_repeat('s', 40),
            'services.discourse.base_url' => self::FORUM,
            'services.discourse.api_key' => 'test-api-key',
            'services.discourse.api_username' => 'test-api-user',
            'auth.backend_admin.enabled' => true,
            'auth.backend_admin.email' => 'admin@example.test',
            'auth.backend_admin.password' => 'test-admin-password',
        ]);
        $this->artisan('backend:sync-admin')->assertSuccessful();
        Http::preventStrayRequests();
    }

    public function test_directory_reads_all_user_pages_with_search_and_uses_saved_api_credentials(): void
    {
        $users = array_map(fn (int $id) => ['id' => $id, 'username' => 'resident-'.$id, 'admin' => $id === 1], range(1, 100));
        Http::fake([self::FORUM.'/admin/users.json*' => Http::sequence()
            ->push($users)->push([['id' => 101, 'username' => 'another-resident', 'admin' => false, 'email' => 'private@example.test']])]);

        $this->get('/admin/discourse-admins')->assertRedirect('/admin/login');
        Http::assertNothingSent();
        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->get('/admin/discourse-admins')->assertOk()->assertSee('Trang sau')->assertSee('@resident-100');
        $this->get('/admin/discourse-admins?users_page=2&users_query=another')->assertOk()
            ->assertSee('Cấp quyền Admin cho another-resident')->assertSee('Trang trước')->assertDontSee('private@example.test');

        Http::assertSent(fn (Request $request) => $request['page'] === 2 && $request['filter'] === 'another'
            && $request['show_emails'] === 'false' && $request->hasHeader('Api-Key', 'test-api-key')
            && $request->hasHeader('Api-Username', 'test-api-user'));
    }

    public function test_a_contact_phone_is_encrypted_and_cannot_be_saved_to_a_stale_target(): void
    {
        Http::fake([
            self::FORUM.'/admin/users/42.json' => Http::response($this->resident(true)),
            self::FORUM.'/admin/users.json*' => Http::response([$this->resident(true)]),
        ]);
        $route = '/admin/discourse-admins/users/42/phone';
        $data = $this->target() + ['discourse_contact_phone' => '+84 900 000 123'];
        $this->post($route, $data)->assertRedirect('/admin/login');

        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post($route, ['forum_key' => hash('sha256', 'https://wrong.example.test')] + $data)
            ->assertSessionHasErrors('directory_user');
        Http::assertNothingSent();
        $this->post($route, ['username' => 'changed-user'] + $data)->assertSessionHasErrors('directory_user');
        $this->assertDatabaseEmpty('discourse_user_contacts');

        $this->post($route, $data)->assertSessionHas('status', 'Đã lưu số điện thoại liên hệ.');
        $this->assertSame('+84900000123', DiscourseUserContact::sole()->phone);
        $this->assertNotSame('+84900000123', DB::table('discourse_user_contacts')->value('phone'));
        $this->get('/admin/discourse-admins')->assertOk()->assertSee('Sửa số điện thoại')->assertSee('+84900000123');
        $this->assertDatabaseEmpty('external_identities');
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET' || str_contains($request->url(), '900000123'));

        $this->post($route, ['discourse_contact_phone' => ''] + $data)->assertSessionHas('status', 'Đã xóa số điện thoại liên hệ.');
        $this->assertDatabaseEmpty('discourse_user_contacts');
    }

    public function test_native_grant_respects_confirmation_and_checks_real_admin_status(): void
    {
        Http::fake([
            self::FORUM.'/admin/users/42.json' => Http::sequence()
                ->push($this->resident())->push($this->resident())->push($this->resident())->push($this->resident(true)),
            self::FORUM.'/admin/users/42/grant_admin.json' => Http::sequence()
                ->push(['success' => 'OK', 'email_confirmation_required' => true])
                ->push(['second_factor_challenge_nonce' => 'test-challenge'], 403)->push(['success' => 'OK']),
        ]);
        $route = '/admin/discourse-admins/users/42/grant';
        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post($route, $this->target())->assertSessionHas('status', 'Discourse yêu cầu quản trị viên xác nhận qua email trước khi cấp quyền.');
        $this->post($route, $this->target())->assertSessionHas('status', 'Discourse yêu cầu xác minh hai bước. Mở hồ sơ quản trị tài khoản trên diễn đàn để hoàn tất.');
        $this->post($route, $this->target())->assertSessionHas('status', 'Đã cấp quyền Quản trị viên trên Discourse.');
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->url() === self::FORUM.'/admin/users/42/grant_admin.json');
    }

    public function test_a_zalo_web_account_is_granted_via_the_existing_authentik_policy(): void
    {
        config([
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_users' => true,
            'services.authentik.web.enabled' => true,
            'services.authentik.web.client_id' => 'test-client',
            'services.authentik.web.client_secret' => 'test-client-secret',
            'services.authentik.web.signing_key' => base64_encode('test-public-key'),
        ]);
        $member = User::factory()->create(['bridge_subject' => (string) Str::uuid()]);
        $member->externalIdentities()->create([
            'provider' => 'zalo', 'app_scope' => config('bridge.zalo.web_app_scope'), 'external_subject' => 'web-resident',
        ]);
        Http::fake([self::FORUM.'/admin/users/42.json' => Http::response($this->resident() + [
            'single_sign_on_record' => ['external_id' => $member->bridge_subject],
        ])]);

        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post('/admin/discourse-admins/users/42/grant', $this->target())->assertSessionHas('status');
        $this->assertDatabaseHas('discourse_admin_roles', [
            'user_id' => $member->id, 'forum_callback' => self::FORUM.'/session/sso_login', 'enabled' => true,
        ]);
        Http::assertSentCount(1);
    }

    private function target(): array
    {
        return ['forum_key' => hash('sha256', self::FORUM), 'username' => 'resident'];
    }

    private function resident(bool $admin = false): array
    {
        return ['id' => 42, 'username' => 'resident', 'admin' => $admin, 'can_grant_admin' => true];
    }
}
