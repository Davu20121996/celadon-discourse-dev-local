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

    private const ADMIN = '/api/v1/minicrm/admin';

    private const API = '/api/v1/minicrm';

    private function admin(): void
    {
        config(['auth.backend_admin.enabled' => true, 'bridge.mock_mode' => false]);
        $admin = BackendAdmin::forceCreate(['id' => 1, 'email' => 'crm@example.test', 'password' => 'test-password']);
        $this->actingAs($admin, 'backend_admin');
    }

    private function apartment(string $code, int $bedrooms = 2): int
    {
        return $this->postJson(self::ADMIN.'/apartments', ['code' => $code, 'building' => 'A6', 'floor' => '15', 'bedrooms' => $bedrooms])->assertCreated()->json('data.id');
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
}
