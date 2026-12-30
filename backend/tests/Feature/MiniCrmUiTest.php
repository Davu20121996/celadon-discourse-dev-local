<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\ExternalIdentity;
use App\Models\DiscourseUserContact;
use App\Models\ServiceAccountLink;
use App\Models\User;
use App\Services\IdentityLinkResult;
use App\Services\ZaloMiniAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MiniCrmUiTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/v1/minicrm/admin';

    private const API = '/api/v1/minicrm';

    /**
     * Contract smoke test: asserts the exact response shapes consumed by
     * resources/MiniCrm/js/admin.js and resident.js (UI_HANDOFF.md §3–§4).
     */
    public function test_admin_and_resident_api_shapes_used_by_ui(): void
    {
        config(['auth.backend_admin.enabled' => true, 'bridge.mock_mode' => false]);
        $admin = BackendAdmin::forceCreate(['id' => 1, 'email' => 'ui@example.test', 'password' => 'test-password']);
        $this->actingAs($admin, 'backend_admin');

        $this->getJson(self::ADMIN.'/me')
            ->assertOk()
            ->assertJsonPath('data.roles', ['super_admin'])
            ->assertJsonPath('data.actor', 'admin:1');

        $aptId = $this->postJson(self::ADMIN.'/apartments', [
            'code' => 'A6-1501', 'building' => 'A6', 'floor' => '15', 'bedrooms' => 2,
        ])->assertCreated()->json('data.id');

        $this->patchJson(self::ADMIN.'/settings/activation', ['is_active' => true])->assertOk();
        $owner = User::factory()->create(['name' => 'Nguyen Van A']);
        $forum = 'https://forum.example.test';
        config(['services.discourse.base_url' => $forum, 'services.discourse.api_key' => 'test-key', 'services.discourse.api_username' => 'system']);
        ServiceAccountLink::remember($owner, 'discourse', $forum, '42', 'nguyen');
        Http::fake([$forum.'/admin/users/list/active.json*' => Http::response([
            ['id' => 42, 'username' => 'nguyen', 'admin' => false, 'active' => true],
        ])]);
        $membershipId = $this->postJson(self::ADMIN."/apartments/$aptId/members", [
            'user_id' => $owner->id, 'role' => 'owner',
        ])->assertOk()->json('data.id');
        $this->patchJson(self::ADMIN."/apartments/$aptId/activation", ['is_active' => true])->assertOk();

        // Dashboard counters.
        $this->getJson(self::ADMIN.'/dashboard')
            ->assertOk()
            ->assertJsonPath('data.apartments', 1)
            ->assertJsonPath('data.active_memberships', 1)
            ->assertJsonPath('data.pending_verifications', 0)
            ->assertJsonPath('data.pending_cards', 0);

        // Paginator top-level shape + UI fields (tags, apartment_count).
        $this->getJson(self::ADMIN.'/users?search=Nguyen')
            ->assertOk()
            ->assertJsonPath('data.0.tags', ['owner'])
            ->assertJsonPath('data.0.apartment_count', 1)
            ->assertJsonPath('total', 1);

        // User detail consumed by the admin UI.
        $this->getJson(self::ADMIN.'/users/'.$owner->id)
            ->assertOk()
            ->assertJsonPath('data.apartments.0.effective', true)
            ->assertJsonPath('data.apartments.0.apartment.code', 'A6-1501')
            ->assertJsonPath('data.apartments.0.membership.id', $membershipId)
            ->assertJsonPath('data.staff_roles', []);

        // Apartment list/detail: capacity + member_count + members[].name/effective.
        $this->getJson(self::ADMIN.'/apartments')
            ->assertOk()
            ->assertJsonPath('data.0.capacity', 7)
            ->assertJsonPath('data.0.member_count', 1);
        $this->getJson(self::ADMIN.'/apartments/options')
            ->assertOk()
            ->assertExactJson(['data' => [['id' => $aptId, 'code' => 'A6-1501']]]);
        // The GLPI resident-group migration seeds both options on a fresh DB.
        $this->getJson(self::ADMIN.'/groups/options')->assertOk()->assertJsonCount(2,'data')
            ->assertJsonFragment(['slug'=>'glpi-chu-so-huu','name'=>'Chủ sở hữu'])
            ->assertJsonFragment(['slug'=>'glpi-cu-dan','name'=>'Cư dân']);
        $this->getJson(self::ADMIN."/apartments/$aptId")
            ->assertOk()
            ->assertJsonPath('data.members.0.name', 'Nguyen Van A')
            ->assertJsonPath('data.members.0.effective', true);

        // Card row enrichment fields used by both UIs.
        $cardId = $this->postJson(self::ADMIN."/apartments/$aptId/cards", [
            'membership_id' => $membershipId, 'type' => 'resident',
        ])->assertCreated()->json('data.id');
        $this->getJson(self::ADMIN.'/cards?apartment_id='.$aptId)
            ->assertOk()
            ->assertJsonPath('data.0.apartment_code', 'A6-1501')
            ->assertJsonPath('data.0.user_id', $owner->id)
            ->assertJsonPath('data.0.user_name', 'Nguyen Van A')
            ->assertJsonPath('data.0.effective_status', 'pending');

        // Remaining admin list endpoints stay paginated for the UI.
        foreach (['groups', 'verifications', 'voting-sessions', 'audit-logs'] as $path) {
            $this->getJson(self::ADMIN.'/'.$path)
                ->assertOk()
                ->assertJsonStructure(['data', 'current_page', 'last_page', 'per_page', 'total']);
        }
        $this->assertNotEmpty($cardId);

        // Resident (Mini App) contract.
        $this->mock(ZaloMiniAppService::class, function ($mock) use ($owner) {
            $mock->shouldReceive('authenticate')->with('test-zalo-token', null, true)
                ->andReturn(new IdentityLinkResult($owner, new ExternalIdentity, false));
        });
        $this->withToken('test-zalo-token');

        $this->getJson(self::API.'/me')
            ->assertOk()
            ->assertJsonPath('data.tags', ['owner'])
            ->assertJsonPath('data.apartments.0.capacity', 7)
            ->assertJsonPath('data.apartments.0.member_count', 1)
            ->assertJsonPath('data.apartments.0.can_manage_members', true)
            ->assertJsonPath('data.apartments.0.membership.id', $membershipId);

        $this->getJson(self::API."/apartments/$aptId")
            ->assertOk()
            ->assertJsonPath('data.can_manage_members', true)
            ->assertJsonPath('data.members.0.name', 'Nguyen Van A')
            ->assertJsonPath('data.cards.0.effective_status', 'pending');

        $this->getJson(self::API.'/cards')
            ->assertOk()
            ->assertJsonPath('data.0.apartment_code', 'A6-1501')
            ->assertJsonPath('data.0.effective_status', 'pending');

        foreach (['verifications', 'voting-sessions'] as $path) {
            $this->getJson(self::API.'/'.$path)
                ->assertOk()
                ->assertJsonStructure(['data', 'current_page', 'last_page', 'total']);
        }
    }

    public function test_directory_only_shows_active_linked_forum_users_and_saved_zalo_avatars(): void
    {
        $forum = 'https://forum.example.test';
        config(['auth.backend_admin.enabled' => true, 'bridge.mock_mode' => false,
            'services.discourse.base_url' => $forum, 'services.discourse.api_key' => 'test-key', 'services.discourse.api_username' => 'system']);
        $this->actingAs(BackendAdmin::forceCreate(['email' => 'active@example.test', 'password' => 'test-password']), 'backend_admin');
        $active = User::factory()->create(['name' => 'Vu']);
        $orphan = User::factory()->create(['name' => 'Vu']);
        $inactive = User::factory()->create(['name' => 'Vu']);
        $legacy = User::factory()->create(['name' => 'Legacy']);
        $otherForum = User::factory()->create(['name' => 'Other']);
        ServiceAccountLink::remember($active, 'discourse', $forum, '42', 'vu');
        ServiceAccountLink::remember($inactive, 'discourse', $forum, '43', 'inactive');
        ServiceAccountLink::remember($otherForum, 'discourse', 'https://other.example.test', '44', 'other');
        $avatar = 'https://s120-ava-talk.zadn.vn/example.jpg';
        ExternalIdentity::forceCreate(['user_id' => $active->id, 'provider' => 'zalo', 'app_scope' => 'miniapp', 'external_subject' => 'active', 'avatar_url' => $avatar]);
        $legacyIdentity = ExternalIdentity::forceCreate(['user_id' => $legacy->id, 'provider' => 'zalo', 'app_scope' => 'miniapp', 'external_subject' => 'legacy', 'avatar_url' => 'https://outside.example.test/image.jpg']);
        $orphanIdentity = ExternalIdentity::forceCreate(['user_id' => $orphan->id, 'provider' => 'zalo', 'app_scope' => 'miniapp', 'external_subject' => 'orphan']);
        DiscourseUserContact::create(['forum_key' => ServiceAccountLink::instanceKey($forum), 'discourse_user_id' => '45', 'zalo_identity_id' => $legacyIdentity->id]);
        DiscourseUserContact::create(['forum_key' => ServiceAccountLink::instanceKey($forum), 'discourse_user_id' => '42', 'zalo_identity_id' => $orphanIdentity->id]);
        Http::preventStrayRequests();
        Http::fake([$forum.'/admin/users/list/active.json*' => Http::response([
            ['id' => 42, 'username' => 'vu', 'admin' => false, 'active' => true],
            ['id' => 43, 'username' => 'inactive', 'admin' => false, 'active' => false],
            ['id' => 44, 'username' => 'other', 'admin' => false, 'active' => true],
            ['id' => 45, 'username' => 'legacy', 'admin' => false, 'active' => true],
        ])]);

        $this->getJson(self::ADMIN.'/users')->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', $active->id)->assertJsonPath('data.0.avatar_url', $avatar)
            ->assertJsonPath('data.1.id', $legacy->id)->assertJsonPath('data.1.avatar_url', null)
            ->assertJsonMissing(['id' => $orphan->id])->assertJsonMissing(['id' => $inactive->id]);
        $this->getJson(self::ADMIN.'/users?search=Vu&role=visitor')->assertOk()->assertJsonPath('total', 1);
        $this->getJson(self::ADMIN.'/users/'.$active->id)->assertOk()->assertJsonPath('data.avatar_url', $avatar);
        $this->getJson(self::ADMIN.'/dashboard')->assertOk()->assertJsonPath('data.users', 2);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('users', ['id' => $orphan->id]);
    }

    public function test_directory_never_falls_back_to_all_users_when_active_api_fails(): void
    {
        $forum = 'https://forum.example.test';
        config(['auth.backend_admin.enabled' => true, 'bridge.mock_mode' => false,
            'services.discourse.base_url' => $forum, 'services.discourse.api_key' => 'test-key', 'services.discourse.api_username' => 'system']);
        $this->actingAs(BackendAdmin::forceCreate(['email' => 'failure@example.test', 'password' => 'test-password']), 'backend_admin');
        User::factory()->create();
        Http::preventStrayRequests();
        Http::fake([$forum.'/admin/users/list/active.json*' => Http::response([], 403)]);
        $this->getJson(self::ADMIN.'/users')->assertStatus(502)->assertJsonMissingPath('data');
        Http::assertSentCount(1);
    }

    public function test_invitation_listing_is_scoped_and_never_exposes_the_token(): void
    {
        config(['auth.backend_admin.enabled' => true, 'bridge.mock_mode' => false]);
        $admin = BackendAdmin::forceCreate(['id' => 1, 'email' => 'ui@example.test', 'password' => 'test-password']);
        $this->actingAs($admin, 'backend_admin');
        $apt = $this->postJson(self::ADMIN.'/apartments', ['code' => 'A-101', 'building' => 'A', 'floor' => '1', 'bedrooms' => 2])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN.'/settings/activation', ['is_active' => true])->assertOk();
        $owner = User::factory()->create(['name' => 'Owner']);
        $guest = User::factory()->create(['name' => 'Guest']);
        $this->postJson(self::ADMIN."/apartments/$apt/members", ['user_id' => $owner->id, 'role' => 'owner'])->assertOk();
        $this->patchJson(self::ADMIN."/apartments/$apt/activation", ['is_active' => true])->assertOk();
        $this->mock(ZaloMiniAppService::class, function ($mock) use ($owner, $guest) {
            $mock->shouldReceive('authenticate')->with('owner-zalo-token', null, true)->andReturn(new IdentityLinkResult($owner, new ExternalIdentity, false));
            $mock->shouldReceive('authenticate')->with('guest-zalo-token', null, true)->andReturn(new IdentityLinkResult($guest, new ExternalIdentity, false));
        });
        $path = self::API."/apartments/$apt/invitations";
        $this->withToken('owner-zalo-token');
        $invite = $this->postJson($path)->assertCreated()->json('data');
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.inviter_name', 'Owner')->assertJsonMissingPath('data.0.token_hash')->assertJsonMissingPath('data.0.token');
        $this->deleteJson($path.'/'.$invite['id'])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.status', 'revoked');
        $second = $this->postJson($path)->assertCreated()->json('data');
        $this->withToken('guest-zalo-token');
        $this->getJson($path)->assertForbidden();
        $this->postJson(self::API.'/invitations/accept', ['token' => $invite['token']])->assertConflict();
        $this->postJson(self::API.'/invitations/accept', ['token' => $second['token']])->assertCreated();
        $this->getJson($path)->assertForbidden();
        $this->withToken('owner-zalo-token');
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.status', 'accepted')->assertJsonPath('data.0.recipient_name', 'Guest');
    }

    public function test_verification_and_eligibility_lists_include_display_names(): void
    {
        config(['auth.backend_admin.enabled' => true, 'bridge.mock_mode' => false]);
        $admin = BackendAdmin::forceCreate(['id' => 1, 'email' => 'ui@example.test', 'password' => 'test-password']);
        $this->actingAs($admin, 'backend_admin');
        $apt = $this->postJson(self::ADMIN.'/apartments', ['code' => 'A-101', 'building' => 'A', 'floor' => '1', 'bedrooms' => 2])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN.'/settings/activation', ['is_active' => true])->assertOk();
        $owner = User::factory()->create(['name' => 'Owner']);
        $this->mock(ZaloMiniAppService::class, function ($mock) use ($owner) {
            $mock->shouldReceive('authenticate')->with('owner-zalo-token', null, true)->andReturn(new IdentityLinkResult($owner, new ExternalIdentity, false));
        });
        $this->postJson(self::ADMIN."/apartments/$apt/members", ['user_id'=>$owner->id,'role'=>'owner'])->assertOk();
        $this->patchJson(self::ADMIN."/apartments/$apt/activation", ['is_active'=>true])->assertOk();
        $this->withToken('owner-zalo-token');
        $verification = $this->postJson(self::API.'/verifications', ['apartment_code' => 'A-101', 'role' => 'owner'])->assertCreated()->json('data.id');
        $this->getJson(self::API.'/verifications')->assertOk()->assertJsonPath('data.0.apartment_code', 'A-101');
        $this->getJson(self::ADMIN.'/verifications')->assertOk()->assertJsonPath('data.0.user_name', 'Owner')->assertJsonPath('data.0.apartment_code', 'A-101');
        $this->patchJson(self::ADMIN."/verifications/$verification", ['status' => 'approved', 'decision_note' => 'Checked'])->assertOk();
        $membership = $this->getJson(self::ADMIN."/apartments/$apt")->assertOk()->json('data.members.0.id');
        $voting = $this->postJson(self::ADMIN.'/voting-sessions', ['title' => 'Vote'])->assertCreated()->json('data.id');
        $this->getJson(self::ADMIN."/voting-sessions/$voting/eligibilities")->assertOk()
            ->assertJsonPath('data.0.user_name', 'Owner')->assertJsonPath('data.0.apartment_count', 1);
        $card = $this->postJson(self::ADMIN."/apartments/$apt/cards", ['membership_id' => $membership, 'type' => 'resident'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card", ['status' => 'active', 'code' => 'CARD-01'])->assertOk();
        DB::table('minicrm_cards')->where('id', $card)->update(['valid_until' => now()->subDay()]);
        $this->getJson(self::ADMIN.'/cards?status=expired')->assertOk()->assertJsonPath('data.0.id', $card);
        $this->getJson(self::ADMIN.'/cards?status=active')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_admin_shell_is_served_with_csrf_and_assets(): void
    {
        $this->get('/admin/minicrm')
            ->assertOk()
            ->assertSee('name="csrf-token"', false)
            ->assertSee('/minicrm/ui-assets/admin.css', false)
            ->assertSee('/minicrm/ui-assets/admin.js', false)
            ->assertSee('data-crm-content', false)
            ->assertSee('data-crm-guide hidden', false)
            ->assertSee('data-crm-guide-dialog', false)
            ->assertSee('aria-labelledby="crm-guide-title"', false)
            ->assertSee('Hướng dẫn sử dụng Mini CRM')
            ->assertSee('data-guide-content', false);
    }

    public function test_resident_shell_is_served(): void
    {
        $this->get('/minicrm')
            ->assertOk()
            ->assertSee('/minicrm/ui-assets/resident.css', false)
            ->assertSee('/minicrm/ui-assets/resident.js', false)
            ->assertSee('data-resident-root', false);
    }

    public function test_zalo_mini_app_cross_origin_preflight_accepts_bearer_and_json(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'https://h5.zdn.vn',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization,content-type',
        ])->options(self::API.'/invitations/accept');

        $response->assertNoContent();
        $headers = strtolower((string) $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertStringContainsString('authorization', $headers);
        $this->assertStringContainsString('content-type', $headers);
        $this->assertNotSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
    }

    public function test_ui_assets_are_served_with_js_mime_type(): void
    {
        foreach (['admin.js', 'resident.js', 'api.js', 'format.js', 'ui.js'] as $asset) {
            $this->get('/minicrm/ui-assets/'.$asset)
                ->assertOk()
                ->assertHeader('Content-Type', 'application/javascript; charset=UTF-8');
        }

        $this->get('/minicrm/ui-assets/admin.css')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/css; charset=UTF-8');
    }

    public function test_unknown_and_traversal_assets_are_rejected(): void
    {
        $this->get('/minicrm/ui-assets/not-whitelisted.js')->assertNotFound();
        $this->get('/minicrm/ui-assets/..%2F..%2Fapp%2FMiniCrm%2Fadmin-routes.php')->assertNotFound();
    }
}
