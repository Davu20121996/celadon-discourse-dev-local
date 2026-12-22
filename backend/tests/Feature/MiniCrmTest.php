<?php

namespace Tests\Feature;

use App\MiniCrm\Services\Crm;
use App\Models\BackendAdmin;
use App\Models\ExternalIdentity;
use App\Models\User;
use App\Services\IdentityLinkResult;
use App\Services\ZaloMiniAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MiniCrmTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_verification_and_voting_eligibility(): void
    {
        $this->admin();
        $a = $this->apartment('A6-1501');
        $u = User::factory()->create();
        $this->asResident($u);
        $v = $this->postJson(self::API.'/verifications', ['apartment_code' => 'A6-1501', 'role' => 'owner'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/verifications/$v", ['status' => 'approved', 'decision_note' => 'Checked offline'])->assertOk();
        $m = Crm::table('memberships')->where('user_id', $u->id)->first()->id;
        $g = $this->postJson(self::ADMIN.'/groups', ['slug' => 'tower-a6', 'name' => 'Tower A6'])->assertCreated()->json('data.id');
        $this->putJson(self::ADMIN."/groups/$g/users/".$u->id)->assertOk();
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.tags', ['owner'])->assertJsonCount(1, 'data.groups');
        $session = $this->postJson(self::ADMIN.'/voting-sessions', ['title' => 'Meeting', 'opens_at' => now()->addDay()->toISOString(), 'closes_at' => now()->addDays(2)->toISOString()])->assertCreated()->json('data.id');
        $this->putJson(self::ADMIN."/voting-sessions/$session/eligibilities", ['membership_id' => $m, 'eligible' => true])->assertOk();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonPath('data.0.id', $session);
        $card = $this->postJson(self::API."/apartments/$a/cards", ['membership_id' => $m, 'type' => 'resident'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card", ['status' => 'active', 'code' => 'CD-001'])->assertOk();
        $this->getJson(self::ADMIN.'/cards?apartment_id='.$a)->assertOk()->assertJsonPath('data.0.apartment_code', 'A6-1501');
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.0.effective_status', 'active');
        Crm::table('cards')->where('id', $card)->update(['valid_until' => now()->subDay()]);
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.0.effective_status', 'expired');
    }

    public function test_voting_list_only_shows_confirmed_operational_memberships(): void
    {
        $this->admin();
        $a = $this->apartment('A6-1501');
        $b = $this->apartment('A6-1502');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $ma = $this->member($a, $owner, 'owner');
        $mb = $this->member($b, $owner, 'co_owner');
        $otherMember = $this->member($b, $other, 'owner');
        $meeting = fn ($title) => $this->postJson(self::ADMIN.'/voting-sessions', ['title' => $title, 'opens_at' => now()->addDay()->toISOString(), 'closes_at' => now()->addDays(2)->toISOString()])->assertCreated()->json('data.id');
        $first = $meeting('First');
        $second = $meeting('Second');
        $private = $meeting('Other owner only');
        $this->asResident($owner);
        $this->getJson(self::API.'/voting-sessions?page=1')->assertOk()->assertJsonCount(0, 'data');
        foreach ([[$first, $ma], [$first, $mb], [$second, $mb], [$private, $otherMember]] as [$session, $member]) {
            $this->putJson(self::ADMIN."/voting-sessions/$session/eligibilities", ['membership_id' => $member, 'eligible' => true])->assertOk();
        }
        $this->getJson(self::API.'/voting-sessions?page=1')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $second)->assertJsonPath('data.1.id', $first);
        $this->patchJson(self::ADMIN."/apartments/$b/activation", ['is_active' => false])->assertOk();
        $this->getJson(self::API.'/voting-sessions?page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first);
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active' => false])->assertOk();
        $this->getJson(self::API.'/voting-sessions?page=1')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson(self::ADMIN.'/settings/activation', ['is_active' => false])->assertOk();
        $this->getJson(self::API.'/voting-sessions?page=1')->assertForbidden();
        $this->assertDatabaseCount('minicrm_voting_eligibilities', 4);
    }

    public function test_voting_creation_requires_future_opening_and_allows_pre_open_confirmation(): void
    {
        $this->freezeSecond();
        $this->admin();
        $a = $this->apartment('A6-1501');
        $owner = User::factory()->create();
        $m = $this->member($a, $owner, 'owner');
        $this->postJson(self::ADMIN.'/voting-sessions', ['title' => 'Already open', 'opens_at' => now()->toISOString(), 'closes_at' => now()->addDay()->toISOString()])->assertUnprocessable()->assertJsonValidationErrors('opens_at');
        $session = $this->postJson(self::ADMIN.'/voting-sessions', ['title' => 'Scheduled', 'opens_at' => now()->addMinutes(15)->toISOString(), 'closes_at' => now()->addDay()->toISOString()])->assertCreated()->json('data.id');
        $this->asResident($owner);
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson(self::ADMIN."/voting-sessions/$session/eligibilities", ['membership_id' => $m, 'eligible' => true])->assertOk();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonPath('data.0.id', $session);
        $this->travel(16)->minutes();
        $this->putJson(self::ADMIN."/voting-sessions/$session/eligibilities", ['membership_id' => $m, 'eligible' => false])->assertConflict();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonPath('data.0.id', $session);
        $this->travelBack();
    }

    public function test_voting_requires_membership_to_outlast_close(): void
    {
        $this->freezeSecond();
        $this->admin();
        $a = $this->apartment('A6-1501');
        $closes = now()->addDay();
        $short = $this->member($a, User::factory()->create(), 'tenant_representative', $closes->copy()->subHour()->toISOString());
        $equal = $this->member($a, User::factory()->create(), 'tenant_representative', $closes->toISOString());
        $long = $this->member($a, User::factory()->create(), 'tenant_representative', $closes->copy()->addMinute()->toISOString());
        $owner = $this->member($a, User::factory()->create(), 'owner');
        $session = $this->postJson(self::ADMIN.'/voting-sessions', ['title' => 'Meeting', 'opens_at' => now()->addHour()->toISOString(), 'closes_at' => $closes->toISOString()])->assertCreated()->json('data.id');
        foreach ([$short, $equal] as $id) {
            $this->putJson(self::ADMIN."/voting-sessions/$session/eligibilities", ['membership_id' => $id, 'eligible' => true])->assertConflict()->assertJsonPath('message', 'membership_expires_before_close');
            $this->assertDatabaseMissing('minicrm_voting_eligibilities', ['session_id' => $session, 'membership_id' => $id]);
        }
        foreach ([$long, $owner] as $id) {
            $this->putJson(self::ADMIN."/voting-sessions/$session/eligibilities", ['membership_id' => $id, 'eligible' => true])->assertOk();
            $this->assertDatabaseHas('minicrm_voting_eligibilities', ['session_id' => $session, 'membership_id' => $id]);
        }
    }

    public function test_delete_voting_removes_only_selected_session_and_eligibilities(): void
    {
        $this->freezeSecond();
        $this->admin();
        $a = $this->apartment('A6-1501');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $m = $this->member($a, $owner, 'owner');
        $m2 = $this->member($a, $other, 'co_owner');
        $create = fn ($title) => $this->postJson(self::ADMIN.'/voting-sessions', ['title' => $title, 'opens_at' => now()->addMinutes(15)->toISOString(), 'closes_at' => now()->addDay()->toISOString()])->assertCreated()->json('data.id');
        $remove = $create('Demo');
        $keep = $create('Keep');
        foreach ([[$remove, $m], [$remove, $m2], [$keep, $m]] as [$session, $member]) {
            $this->putJson(self::ADMIN."/voting-sessions/$session/eligibilities", ['membership_id' => $member, 'eligible' => true])->assertOk();
        }
        $this->asResident($owner);
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(2, 'data');
        // An already open session can also be deleted; eligibility edits remain locked.
        $this->travel(16)->minutes();
        $this->deleteJson(self::ADMIN."/voting-sessions/$remove")->assertOk()->assertJsonPath('data.deleted', true)->assertJsonPath('data.deleted_eligibilities', 2);
        $this->assertDatabaseMissing('minicrm_voting_sessions', ['id' => $remove]);
        $this->assertDatabaseMissing('minicrm_voting_eligibilities', ['session_id' => $remove]);
        $this->assertDatabaseHas('minicrm_voting_eligibilities', ['session_id' => $keep, 'membership_id' => $m]);
        $this->assertDatabaseHas('minicrm_memberships', ['id' => $m, 'user_id' => $owner->id]);
        $this->assertDatabaseHas('minicrm_apartments', ['id' => $a]);
        $this->assertDatabaseHas('users', ['id' => $other->id]);
        $this->assertDatabaseHas('minicrm_audit_logs', ['action' => 'voting.deleted', 'entity_id' => $remove]);
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $keep);
        $this->deleteJson(self::ADMIN."/voting-sessions/$remove")->assertNotFound();
        $this->travelBack();
    }

    public function test_voting_delete_requires_bqt_or_super_admin_even_in_demo(): void
    {
        $this->admin(false);
        $session = $this->postJson(self::ADMIN.'/voting-sessions', ['title' => 'Demo', 'opens_at' => now()->addDay()->toISOString(), 'closes_at' => now()->addDays(2)->toISOString()])->assertCreated()->json('data.id');
        $staff = User::factory()->create();
        $staff->forceFill(['bridge_subject' => (string) \Illuminate\Support\Str::uuid()])->save();
        ExternalIdentity::forceCreate(['user_id' => $staff->id, 'provider' => 'zalo', 'app_scope' => 'miniapp', 'external_subject' => 'voting-staff']);
        $this->putJson(self::ADMIN.'/users/'.$staff->id.'/staff', ['roles' => ['bql']])->assertOk();
        config(['auth.backend_admin.enabled' => false]);
        $this->actingAs($staff, 'web')->withSession(['bridge.live_zalo_user' => $staff->bridge_subject]);
        $this->deleteJson(self::ADMIN."/voting-sessions/$session")->assertForbidden();
        $this->assertDatabaseHas('minicrm_voting_sessions', ['id' => $session]);
        Crm::table('staff')->where('user_id', $staff->id)->update(['role' => 'bqt']);
        $this->deleteJson(self::ADMIN."/voting-sessions/$session")->assertOk()->assertJsonPath('data.deleted_eligibilities', 0);
        $this->assertDatabaseMissing('minicrm_voting_sessions', ['id' => $session]);
    }

    private const ADMIN = '/api/v1/minicrm/admin';

    private const API = '/api/v1/minicrm';

    private function admin(bool $activate = true): void
    {
        config(['auth.backend_admin.enabled' => true, 'bridge.mock_mode' => false]);
        $admin = BackendAdmin::forceCreate(['id' => 1, 'email' => 'crm@example.test', 'password' => 'test-password']);
        $this->actingAs($admin, 'backend_admin');
        if ($activate) $this->patchJson(self::ADMIN.'/settings/activation', ['is_active' => true])->assertOk();
    }

    private function apartment(string $code, int $bedrooms = 2, bool $activate = true): int
    {
        $id = $this->postJson(self::ADMIN.'/apartments', ['code' => $code, 'building' => 'A6', 'floor' => '15', 'bedrooms' => $bedrooms, 'is_active' => true])->assertCreated()->assertJsonPath('data.is_active', false)->json('data.id');
        if ($activate) $this->patchJson(self::ADMIN."/apartments/$id/activation", ['is_active' => true])->assertOk();
        return $id;
    }

    private function member(int $apt, User $user, string $role = 'resident', ?string $until = null): int
    {
        return $this->postJson(self::ADMIN."/apartments/$apt/members", ['user_id' => $user->id, 'role' => $role, 'valid_until' => $until])->assertOk()->json('data.id');
    }

    private function asResident(User $user): void
    {
        $this->mock(ZaloMiniAppService::class, function ($mock) use ($user) {
            $mock->shouldReceive('authenticate')->with('test-zalo-token', null, true)->andReturn(new IdentityLinkResult($user, new ExternalIdentity, false));
        });
        $this->withToken('test-zalo-token');
    }

    public function test_user_can_be_member_of_multiple_apartments_and_revocation_is_scoped(): void
    {
        $this->getJson(self::ADMIN.'/users')->assertUnauthorized();
        $this->admin();
        $u = User::factory()->create();
        $a = $this->apartment('A6-1501');
        $b = $this->apartment('A6-1502', 3);
        $ma = $this->member($a, $u, 'owner');
        $this->member($b, $u);
        $this->getJson(self::ADMIN.'/users/'.$u->id)->assertOk()->assertJsonCount(2, 'data.apartments');
        $this->deleteJson(self::ADMIN."/apartments/$a/members/$ma")->assertOk();
        $this->getJson(self::ADMIN.'/users/'.$u->id)->assertOk()->assertJsonPath('data.tags', ['resident']);
    }

    public function test_capacity_and_card_lifecycle(): void
    {
        $this->admin();
        $a = $this->apartment('A6-1501');
        $owner = User::factory()->create();
        $m = $this->member($a, $owner, 'owner');
        foreach (User::factory()->count(6)->create() as $u) {
            $this->member($a, $u);
        }
        $extra = User::factory()->create();
        $this->postJson(self::ADMIN."/apartments/$a/members", ['user_id' => $extra->id, 'role' => 'resident'])->assertConflict();
        $card = $this->postJson(self::ADMIN."/apartments/$a/cards", ['membership_id' => $m, 'type' => 'car', 'plate' => '51A-12345'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card", ['status' => 'active', 'code' => 'CAR-1'])->assertOk();
        $this->deleteJson(self::ADMIN."/apartments/$a/members/$m")->assertOk();
        $this->assertDatabaseHas('minicrm_cards', ['id' => $card, 'status' => 'revoked']);
    }

    public function test_resident_permissions_and_single_use_invite(): void
    {
        $this->admin();
        $a = $this->apartment('A6-1501');
        $b = $this->apartment('A6-1502');
        $owner = User::factory()->create();
        $guest = User::factory()->create();
        $m = $this->member($a, $owner, 'owner');
        $this->member($b, $owner, 'resident');
        $this->asResident($owner);
        $this->postJson(self::API."/apartments/$b/invitations")->assertForbidden();
        $token = $this->postJson(self::API."/apartments/$a/invitations")->assertCreated()->json('data.token');
        $this->asResident($guest);
        $this->getJson(self::API."/apartments/$b")->assertForbidden();
        $this->postJson(self::API.'/invitations/accept', ['token' => $token])->assertCreated();
        $this->postJson(self::API.'/invitations/accept', ['token' => $token])->assertConflict();
        $this->deleteJson(self::API."/apartments/$a/members/$m")->assertForbidden();
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonCount(1, 'data.members');
    }

    public function test_expired_tenant_cannot_manage_and_does_not_count(): void
    {
        $this->admin();
        $a = $this->apartment('A6-1501');
        $u = User::factory()->create();
        $m = $this->member($a, $u, 'tenant_representative', now()->addDay()->toISOString());
        Crm::table('memberships')->where('id', $m)->update(['valid_until' => now()->subDay()]);
        $this->asResident($u);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.tags',['visitor']);
        $this->postJson(self::API."/apartments/$a/invitations")->assertForbidden();
    }

    public function test_activation_gates_keep_demo_data_without_granting_resident_permissions(): void
    {
        $this->freezeSecond();
        $this->admin(false);
        $this->getJson(self::ADMIN.'/me')->assertOk()->assertJsonPath('data.system_active', false);
        $a = $this->apartment('A6-1501', 2, false);
        $b = $this->apartment('A6-1502', 3, false);
        $owner = User::factory()->create();
        $m = $this->member($a, $owner, 'owner');
        $this->member($b, $owner, 'owner');
        $this->assertSame(now()->toDateTimeString(), Crm::table('memberships')->find($m)->starts_at);
        $this->assertNull(Crm::table('memberships')->find($m)->valid_until);
        $this->getJson(self::ADMIN."/apartments/$a")->assertOk()->assertJsonPath('data.members.0.record_active', true)->assertJsonPath('data.members.0.effective', false);
        $card = $this->postJson(self::ADMIN."/apartments/$a/cards", ['membership_id' => $m, 'type' => 'resident'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card", ['status' => 'active', 'code' => 'DEMO-1'])->assertOk()->assertJsonPath('data.effective_status', 'inactive');
        $this->assertSame(now()->toDateTimeString(), Crm::table('cards')->find($card)->issued_at);
        $this->getJson(self::ADMIN.'/cards?status=inactive')->assertOk()->assertJsonPath('total', 1);
        $this->getJson(self::ADMIN.'/cards?status=active')->assertOk()->assertJsonPath('total', 0);
        $this->asResident($owner);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.system_active', false)->assertJsonPath('data.tags', ['visitor'])->assertJsonCount(0, 'data.apartments');
        $this->getJson(self::API."/apartments/$a")->assertForbidden();
        $this->getJson(self::API.'/cards')->assertForbidden();
        $this->postJson(self::API."/apartments/$a/invitations")->assertForbidden();
        $this->postJson(self::API."/cards/$card/report-lost")->assertForbidden();
        $this->getJson(self::API.'/voting-sessions')->assertForbidden();
        $this->patchJson(self::ADMIN.'/settings/activation', ['is_active' => true])->assertOk();
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.system_active', true)->assertJsonCount(0, 'data.apartments');
        $this->postJson(self::API.'/verifications', ['apartment_code' => 'A6-1501', 'role' => 'owner'])->assertForbidden();
        $this->postJson(self::API."/apartments/$a/cards", ['membership_id' => $m, 'type' => 'resident'])->assertForbidden();
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active' => true])->assertOk();
        $this->getJson(self::API.'/me')->assertOk()->assertJsonCount(1, 'data.apartments')->assertJsonPath('data.apartments.0.apartment.id', $a);
        $this->getJson(self::API."/apartments/$a")->assertOk();
        $this->getJson(self::API."/apartments/$b")->assertForbidden();
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.0.effective_status', 'active');
        $invite = $this->postJson(self::API."/apartments/$a/invitations")->assertCreated()->json('data.token');
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active' => false])->assertOk();
        $this->postJson(self::API.'/invitations/accept', ['token' => $invite])->assertForbidden();
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson(self::ADMIN.'/settings/activation', ['is_active' => false])->assertOk();
        $this->assertDatabaseHas('minicrm_memberships', ['id' => $m, 'status' => 'active']);
        $this->assertDatabaseHas('minicrm_cards', ['id' => $card, 'status' => 'active']);
        $this->assertDatabaseHas('minicrm_audit_logs', ['action' => 'apartment.activation', 'entity_id' => $a]);
    }

    public function test_only_super_admin_can_change_activation(): void
    {
        $this->admin(false);
        $a = $this->apartment('A6-1501', 2, false);
        $staff = User::factory()->create();
        $staff->forceFill(['bridge_subject' => (string) \Illuminate\Support\Str::uuid()])->save();
        ExternalIdentity::forceCreate(['user_id' => $staff->id, 'provider' => 'zalo', 'app_scope' => 'miniapp', 'external_subject' => 'crm-staff']);
        $this->putJson(self::ADMIN.'/users/'.$staff->id.'/staff', ['roles' => ['bql', 'bqt']])->assertOk();
        config(['auth.backend_admin.enabled' => false]);
        $this->actingAs($staff, 'web')->withSession(['bridge.live_zalo_user' => $staff->bridge_subject]);
        $this->getJson(self::ADMIN.'/me')->assertOk()->assertJsonPath('data.system_active', false);
        $this->patchJson(self::ADMIN.'/settings/activation', ['is_active' => true])->assertForbidden();
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active' => true])->assertForbidden();
        $this->apartment('A6-1502', 2, false);
    }

    public function test_activation_migration_preserves_legacy_rows(): void
    {
        $migration = require app_path('MiniCrm/Migrations/2026_12_22_000002_add_minicrm_activation.php');
        $migration->down();
        $user = User::factory()->create();
        $old = now()->subMonth()->toDateTimeString();
        $a = Crm::table('apartments')->insertGetId(['code' => 'OLD-1', 'building' => 'A', 'floor' => '1', 'bedrooms' => 2]);
        $m = Crm::table('memberships')->insertGetId(['apartment_id' => $a, 'user_id' => $user->id, 'role' => 'owner', 'created_at' => $old]);
        $c = Crm::table('cards')->insertGetId(['membership_id' => $m, 'type' => 'resident', 'code' => 'OLD-CARD', 'status' => 'active', 'issued_at' => $old]);
        $migration->up();
        $this->assertFalse(Crm::systemActive());
        $this->assertFalse(Crm::apartment($a)->is_active);
        $this->assertDatabaseHas('minicrm_memberships', ['id' => $m, 'status' => 'active', 'starts_at' => $old]);
        $this->assertDatabaseHas('minicrm_cards', ['id' => $c, 'status' => 'active', 'issued_at' => $old]);
        $this->assertSame(0, Crm::operationalMemberships()->count());
    }
}
