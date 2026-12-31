<?php

namespace Tests\Feature;

use App\MiniCrm\Services\Crm;
use App\Models\BackendAdmin;
use App\Models\ExternalIdentity;
use App\Models\User;
use App\Services\IdentityLinkResult;
use App\Services\ZaloMiniAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MiniCrmTest extends TestCase
{
    use RefreshDatabase;

    public function test_verification_representative_expiry_requires_future_time_in_vietnamese(): void
    {
        $this->admin();
        $a = $this->apartment('EXPIRY-1');
        $u = User::factory()->create();
        $this->prelinkedFixture($a,$u);
        $this->asResident($u);
        $data = ['apartment_code'=>'EXPIRY-1','role'=>'tenant_representative'];
        $this->postJson(self::API.'/verifications',$data+['valid_until'=>now()->subMinute()->toISOString()])
            ->assertUnprocessable()->assertJsonPath('errors.valid_until.0','Hạn đại diện phải sau thời điểm hiện tại. Vui lòng chọn lại ngày và giờ.');
        $this->postJson(self::API.'/verifications',$data+['valid_until'=>now()->addDay()->toISOString()])->assertCreated();
    }

    public function test_tenant_request_uses_server_creation_time_and_note_only_approval(): void
    {
        $this->admin();
        $a = $this->apartment('A6dev-1501');
        $guest = User::factory()->create();
        $this->prelinkedFixture($a,$guest);
        $this->asResident($guest);
        $data = ['apartment_code'=>'A6-1501','role'=>'tenant_representative'];
        $this->postJson(self::API.'/verifications',$data)->assertForbidden()->assertJsonPath('message','apartment_verification_not_allowed');
        $data['apartment_code'] = ' a6DEV-1501 ';
        $id = $this->postJson(self::API.'/verifications',$data)->assertCreated()->assertJsonPath('data.valid_until',null)->json('data.id');
        $v = Crm::table('verifications')->find($id);
        $this->assertNotNull($v->created_at);
        $path = self::ADMIN."/verifications/$id";
        $decision = ['status'=>'approved','decision_note'=>'Checked contract'];
        $this->patchJson($path,['status'=>'approved'])->assertUnprocessable();
        $this->patchJson($path,$decision)->assertOk();
        $this->assertDatabaseHas('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$guest->id,'role'=>'tenant_representative','valid_until'=>null,'relationship'=>null]);
    }

    public function test_group_verification_and_voting_eligibility(): void
    {
        $this->admin();
        $a = $this->apartment('A6-1501');
        $u = User::factory()->create();
        $this->prelinkedFixture($a,$u);
        $this->asResident($u);
        $v = $this->postJson(self::API.'/verifications', ['apartment_code' => 'A6-1501', 'role' => 'owner'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/verifications/$v", ['status' => 'approved', 'decision_note' => 'Checked offline'])->assertOk();
        $m = Crm::table('memberships')->where('user_id', $u->id)->first()->id;
        $g = $this->postJson(self::ADMIN.'/groups', ['slug' => 'tower-a6', 'name' => 'Tower A6'])->assertCreated()->json('data.id');
        $this->putJson(self::ADMIN."/groups/$g/users/".$u->id)->assertOk();
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.tags', ['owner'])->assertJsonCount(1, 'data.groups');
        $session = $this->postJson(self::ADMIN.'/voting-sessions', ['title' => 'Meeting'])->assertCreated()->json('data.id');
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonPath('data.0.id', $session);
        $card = $this->postJson(self::API."/apartments/$a/cards", ['membership_id' => $m, 'type' => 'resident'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card", ['status' => 'active', 'code' => 'CD-001'])->assertOk();
        $this->getJson(self::ADMIN.'/cards?apartment_id='.$a)->assertOk()->assertJsonPath('data.0.apartment_code', 'A6-1501');
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.0.effective_status', 'active');
        Crm::table('cards')->where('id', $card)->update(['valid_until' => now()->subDay()]);
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.0.effective_status', 'expired');
    }

    public function test_apartment_audit_history_is_scoped_and_includes_resident_card_loss(): void
    {
        $this->admin();
        $a = $this->apartment('AUDIT-A');
        $b = $this->apartment('AUDIT-B');
        $owner = User::factory()->create(['name'=>'Audit Owner']);
        $other = User::factory()->create();
        $m = $this->member($a,$owner,'owner');
        $this->member($b,$other,'owner');
        $card = $this->postJson(self::ADMIN."/apartments/$a/cards", ['membership_id'=>$m,'type'=>'resident'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card", ['status'=>'active','code'=>'AUDIT-1'])->assertOk();
        $this->asResident($owner);
        $this->postJson(self::API."/cards/$card/report-lost")->assertOk();
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'card_lost:'.$card,'kind'=>'card_lost','apartment_id'=>$a,'workflow_stage'=>'submitted']);
        $this->postJson(self::API."/cards/$card/report-lost")->assertConflict();
        $this->assertSame(1,Crm::table('service_requests')->where('reference','card_lost:'.$card)->count());
        $this->getJson(self::ADMIN.'/tickets?kind=card_lost')->assertOk()->assertJsonPath('data.0.reference','card_lost:'.$card);
        $logs = $this->getJson(self::ADMIN."/audit-logs?apartment_id=$a&per_page=20")->assertOk()->assertJsonPath('data.0.action','card.lost')->json('data');
        $context = json_decode($logs[0]['context'],true);
        $this->assertSame($a,$context['apartment_id']);
        $this->assertSame('Audit Owner',$context['member_name']);
        $this->assertSame(['status'=>'active'],$context['before']);
        $this->assertSame(['status'=>'lost'],$context['after']);
        foreach ($logs as $log) {
            $context = json_decode($log['context'],true);
            $this->assertTrue(($context['apartment_id'] ?? null) === $a || ($log['entity']==='apartment' && $log['entity_id']===$a));
        }
        $otherLogs = $this->getJson(self::ADMIN."/audit-logs?apartment_id=$b")->assertOk()->json('data');
        $this->assertNotContains('card.lost',array_column($otherLogs,'action'));
    }

    public function test_issued_cards_are_visible_to_all_apartment_managers_but_residents_only_see_their_own(): void
    {
        $this->admin();
        $a = $this->apartment('CARD-SCOPE-A');
        $b = $this->apartment('CARD-SCOPE-B');
        $users = [];
        $cards = [];
        $memberships = [];
        foreach (Crm::ROLES as $role) {
            $users[$role] = User::factory()->create(['name'=>'Holder '.$role]);
            $membership = $this->member($a,$users[$role],$role,$role==='tenant_representative' ? now()->addMonth()->toISOString() : null);
            $memberships[$role]=$membership;
            $cards[$role] = $this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$membership,'type'=>'resident'])->assertCreated()->json('data.id');
            $this->patchJson(self::ADMIN.'/cards/'.$cards[$role],['status'=>'active','code'=>'SCOPE-'.$role])->assertOk();
        }
        $space=$this->parking($a,'SCOPE-PARKING');
        $carCards=[];
        foreach (['owner','resident'] as $role) {
            $carCards[$role]=$this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$memberships[$role],'type'=>'car','plate'=>'CAR-'.$role,'parking_space_id'=>$space])->assertCreated()->json('data.id');
        }
        $outside = $this->member($b,$users['resident']);
        $other = $this->postJson(self::ADMIN."/apartments/$b/cards",['membership_id'=>$outside,'type'=>'resident'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN.'/cards/'.$other,['status'=>'active','code'=>'OUTSIDE-SCOPE'])->assertOk();
        $this->getJson(self::ADMIN."/apartments/$a")->assertOk()->assertJsonCount(6,'data.cards');

        foreach ($users as $role=>$user) {
            $this->asResident($user);
            $manager = in_array($role,Crm::MANAGERS,true);
            $apartment = $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonCount($manager ? 6 : 2,'data.cards');
            $list = $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('total',$manager ? 6 : 3);
            $rows = collect($apartment->json('data.cards'))->keyBy('id');
            $this->assertTrue($rows[$cards[$role]]['is_own_card']);
            $this->assertTrue($rows[$cards[$role]]['can_manage_card']);
            $this->assertNotNull($rows[$cards[$role]]['issued_at']);
            $this->assertFalse($rows->has($other));
            $this->assertTrue($rows->has($carCards['resident']));
            $this->assertSame($manager,$rows->has($carCards['owner']));
            if (!$manager) $this->assertTrue($rows[$carCards['resident']]['is_own_card']);
            if ($manager) {
                foreach ($cards as $holder=>$id) {
                    $this->assertSame($holder===$role,$rows[$id]['can_manage_card']);
                    $this->assertSame('active',$rows[$id]['effective_status']);
                }
                $this->assertNotContains($other,array_column($list->json('data'),'id'));
            }
            if ($role==='tenant_representative') {
                $this->assertNull($rows[$cards['owner']]['user_name']);
                $this->assertNull($rows[$cards['co_owner']]['membership_id']);
                $this->assertSame('owner',$rows[$cards['owner']]['holder_role']);
            }
        }
    }

    public function test_replacement_card_is_linked_to_lost_card_and_only_marked_issued_after_admin_issues_it(): void
    {
        $this->admin();
        $a=$this->apartment('REPLACE-A');$b=$this->apartment('REPLACE-B');
        $owner=User::factory()->create();$other=User::factory()->create();
        $m=$this->member($a,$owner,'owner');$otherMembership=$this->member($b,$other,'owner');
        $this->asResident($owner);
        $path=self::API."/apartments/$a/cards";
        $old=$this->postJson($path,['membership_id'=>$m,'type'=>'resident'])->assertCreated()->assertJsonPath('data.replaces_card_id',null)->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$old",['status'=>'active','code'=>'LOST-1'])->assertOk();
        $replacement=['membership_id'=>$m,'type'=>'resident','replaces_card_id'=>$old];
        $this->postJson($path,$replacement)->assertConflict()->assertJsonPath('message','card_replacement_invalid');
        $this->postJson(self::API."/cards/$old/report-lost")->assertOk();
        $this->postJson(self::ADMIN."/apartments/$b/cards",['membership_id'=>$otherMembership,'type'=>'resident','replaces_card_id'=>$old])->assertNotFound();
        $rejected=$this->postJson($path,$replacement)->assertCreated()->assertJsonPath('data.replaces_card_id',$old)->assertJsonPath('data.issued_at',null)->json('data.id');
        $this->postJson($path,$replacement)->assertConflict()->assertJsonPath('message','card_replacement_exists');
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.1.replacement_state','pending')->assertJsonPath('data.1.status','lost');
        $this->patchJson(self::ADMIN."/cards/$rejected",['status'=>'rejected'])->assertOk();
        $new=$this->postJson($path,$replacement)->assertCreated()->assertJsonPath('data.replaces_card_id',$old)->assertJsonPath('data.status','pending')->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$new",['status'=>'active','code'=>'REISSUED-1'])->assertOk()->assertJsonPath('data.replaces_card_id',$old)->assertJsonPath('data.status','active');
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.0.replaces_card_id',$old)->assertJsonPath('data.2.replacement_state','issued')->assertJsonPath('data.2.status','lost');
        $this->assertDatabaseHas('minicrm_cards',['id'=>$old,'status'=>'lost','code'=>'LOST-1']);
        $this->postJson($path,$replacement)->assertConflict()->assertJsonPath('message','card_replacement_exists');
        $this->patchJson(self::ADMIN."/cards/$old",['status'=>'active','code'=>'LOST-1'])->assertConflict()->assertJsonPath('message','replace_lost_card');
        $this->postJson($path,['membership_id'=>$m,'type'=>'resident'])->assertCreated()->assertJsonPath('data.replaces_card_id',null)->assertJsonPath('data.replacement_state',null);
    }

    public function test_postgres_audit_filters_cast_text_context_and_bind_json_ids_as_strings(): void
    {
        $previous = \Illuminate\Support\Facades\DB::getDefaultConnection();
        $connection = \Illuminate\Support\Facades\DB::connection('pgsql');
        // Laravel's pretend logger quotes bindings through PDO; provide a
        // local SQLite PDO for quoting only and never open a PG connection.
        $pdo = \Illuminate\Support\Facades\DB::connection($previous)->getPdo();
        $connection->setPdo($pdo)->setReadPdo($pdo);
        $request = \Illuminate\Http\Request::create('/api/v1/minicrm/admin/audit-logs', 'GET', [
            'apartment_id'=>12, 'user_id'=>34, 'actor'=>'Audit Owner',
        ]);
        $request->attributes->set('crm_roles', ['super_admin']);
        try {
            \Illuminate\Support\Facades\DB::setDefaultConnection('pgsql');
            // Compile the real paginator query without connecting to a database.
            $queries = $connection->pretend(fn () => app(\App\MiniCrm\Http\AdminController::class)->audit($request));
        } finally {
            \Illuminate\Support\Facades\DB::setDefaultConnection($previous);
            \Illuminate\Support\Facades\DB::purge('pgsql');
        }
        $this->assertNotEmpty($queries);
        $sql = $queries[0]['query'];
        $this->assertStringContainsString("::jsonb ->> 'apartment_id') = '12'", $sql);
        $this->assertStringContainsString("::jsonb ->> 'user_id') = '34'", $sql);
        $this->assertStringContainsString("::jsonb ->> 'actor_name') LIKE '%Audit Owner%'", $sql);
        $this->assertContains('12', $queries[0]['bindings']);
        $this->assertContains('34', $queries[0]['bindings']);
        $this->assertContains('%Audit Owner%', $queries[0]['bindings']);
    }

    public function test_voting_automatic_membership_and_manual_close(): void
    {
        $this->freezeSecond();
        $this->admin();
        $a = $this->apartment('A6-1501');
        $b = $this->apartment('A6-1502');
        $u = User::factory()->create();
        $other = User::factory()->create();
        $m = $this->member($a, $u, 'resident');
        $this->member($b, $u, 'owner');
        $this->member($b, $other, 'tenant_representative', now()->addHour()->toISOString());
        $session = $this->postJson(self::ADMIN.'/voting-sessions', ['title' => 'Auto'])->assertCreated()->assertJsonPath('data.closes_at', null)->json('data.id');
        $this->getJson(self::ADMIN.'/voting-sessions')->assertJsonPath('data.0.eligible_user_count', 2);
        $this->getJson(self::ADMIN."/voting-sessions/$session/eligibilities")->assertOk()->assertJsonCount(2, 'data')->assertJsonFragment(['user_id' => $u->id, 'apartment_count' => 2]);
        $this->putJson(self::ADMIN."/voting-sessions/$session/eligibilities", ['membership_id' => $m, 'eligible' => true])->assertConflict();
        $this->asResident($u);
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $session);
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active' => false])->assertOk();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson(self::ADMIN."/apartments/$b/activation", ['is_active' => false])->assertOk();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson(self::ADMIN."/apartments/$b/activation", ['is_active' => true])->assertOk();
        $this->asResident($other);
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(1, 'data');
        $this->travel(2)->hours();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(0, 'data');
        $this->asResident($u);
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson(self::ADMIN."/voting-sessions/$session/close")->assertOk();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson(self::ADMIN.'/settings/activation', ['is_active' => false])->assertOk();
        $this->getJson(self::API.'/voting-sessions')->assertForbidden();
        $this->assertDatabaseCount('minicrm_voting_eligibilities', 0);
        $this->travelBack();
    }

    public function test_edit_membership_is_scoped_and_updates_voting_automatically(): void
    {
        $this->admin();
        $a = $this->apartment('A-1'); $b = $this->apartment('A-2');
        $u = User::factory()->create();
        $m = $this->member($a, $u, 'tenant_representative', now()->addHour()->toISOString());
        $this->postJson(self::ADMIN.'/voting-sessions', ['title' => 'Auto'])->assertCreated();
        $this->patchJson(self::ADMIN."/apartments/$b/members/$m", ['role' => 'resident', 'valid_until' => null])->assertNotFound();
        $this->patchJson(self::ADMIN."/apartments/$a/members/$m", ['role' => 'tenant_representative', 'valid_until' => null])->assertUnprocessable();
        $this->patchJson(self::ADMIN."/apartments/$a/members/$m", ['role' => 'resident', 'valid_until' => null])->assertOk()->assertJsonPath('data.id', $m)->assertJsonPath('data.valid_until', null);
        $this->asResident($u);
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson(self::ADMIN."/apartments/$a/members/$m")->assertOk();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(0, 'data');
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
        $create = fn ($title) => $this->postJson(self::ADMIN.'/voting-sessions', ['title' => $title])->assertCreated()->json('data.id');
        $remove = $create('Demo');
        $keep = $create('Keep');
        foreach ([[$remove, $m], [$remove, $m2], [$keep, $m]] as [$session, $member]) {
            Crm::table('voting_eligibilities')->insert(['session_id' => $session, 'membership_id' => $member, 'created_at' => now(), 'updated_at' => now()]);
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
        $this->getJson(self::ADMIN.'/tickets')->assertForbidden();
        $this->getJson(self::ADMIN.'/tickets/cards/1')->assertForbidden();
        $this->deleteJson(self::ADMIN."/voting-sessions/$session")->assertOk()->assertJsonPath('data.deleted_eligibilities', 0);
        $this->assertDatabaseMissing('minicrm_voting_sessions', ['id' => $session]);
    }

    private const ADMIN = '/api/v1/minicrm/admin';

    private const API = '/api/v1/minicrm';

    public function test_checkout_preserves_history_and_ballots_only_removes_scoped_records(): void
    {
        $this->admin();
        $u = User::factory()->create(['name'=>'Checkout Resident']);
        $a = $this->apartment('CHECK-OUT'); $b = $this->apartment('KEEP-APT');
        $ma = $this->member($a,$u,'owner'); $mb = $this->member($b,$u,'owner');
        $this->patchJson(self::ADMIN."/apartments/$a/members/$ma",['role'=>'owner','relationship'=>'self','valid_until'=>null])->assertOk();
        $card = $this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$ma,'type'=>'car','plate'=>'51A-12345','brand'=>'Toyota','model'=>'Vios','color'=>'White','parking_space_id'=>$this->parking($a,'P01')])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card",['status'=>'active','code'=>'OUT-CARD'])->assertOk();
        $keep = $this->postJson(self::ADMIN."/apartments/$b/cards",['membership_id'=>$mb,'type'=>'resident'])->assertCreated()->json('data.id');
        $v = $this->postJson(self::ADMIN.'/voting-sessions',['title'=>'Account vote','type'=>'agreement'])->assertCreated()->json('data');
        $av = $this->postJson(self::ADMIN.'/voting-sessions',['title'=>'Apartment vote','type'=>'agreement','vote_unit'=>'apartment'])->assertCreated()->json('data');
        $this->asResident($u);
        $this->postJson(self::API."/apartments/$a/invitations")->assertCreated();
        $this->postJson(self::API."/apartments/$b/invitations")->assertCreated();
        $this->postJson(self::API.'/verifications',['apartment_code'=>'CHECK-OUT','role'=>'owner'])->assertCreated();
        $this->postJson(self::API.'/verifications',['apartment_code'=>'KEEP-APT','role'=>'owner'])->assertCreated();
        $this->postJson(self::API."/voting-sessions/{$v['id']}/ballots",['option_id'=>$v['options'][0]['id']])->assertCreated();
        $this->postJson(self::API."/voting-sessions/{$av['id']}/ballots",['option_id'=>$av['options'][0]['id'],'apartment_id'=>$a])->assertCreated();
        $this->deleteJson(self::ADMIN."/apartments/$a/members/$ma",['reason'=>'Moved out'])->assertConflict();
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active'=>false])->assertOk();
        $this->deleteJson(self::ADMIN."/apartments/$a/members/$ma",['reason'=>'Moved out'])->assertOk();
        $this->deleteJson(self::ADMIN."/apartments/$a/members/$ma")->assertConflict();
        $this->assertDatabaseMissing('minicrm_cards',['id'=>$card]); $this->assertDatabaseHas('minicrm_cards',['id'=>$keep]);
        $this->assertDatabaseMissing('minicrm_invitations',['apartment_id'=>$a,'inviter_id'=>$u->id]); $this->assertDatabaseHas('minicrm_invitations',['apartment_id'=>$b,'inviter_id'=>$u->id]);
        $this->assertDatabaseMissing('minicrm_verifications',['apartment_id'=>$a,'user_id'=>$u->id]); $this->assertDatabaseHas('minicrm_verifications',['apartment_id'=>$b,'user_id'=>$u->id]);
        $this->assertSame(2,Crm::table('voting_ballots')->count()); $this->assertSame(2,Crm::table('voting_participations')->count());
        $this->getJson(self::API."/apartments/$a")->assertForbidden(); $this->getJson(self::API."/apartments/$b")->assertOk();
        $this->getJson(self::ADMIN."/apartments/$a")->assertOk()->assertJsonCount(0,'data.members')->assertJsonPath('data.member_count',0);
        $this->getJson(self::ADMIN."/apartments/$a/checkout-history?search=51A-12345")->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.member_name','Checkout Resident')->assertJsonPath('data.0.reason','Moved out')->assertJsonPath('data.0.cards.0.model','Vios')->assertJsonPath('data.0.cards.0.parking_position','P01');
        $this->getJson(self::ADMIN."/apartments/$b/checkout-history")->assertOk()->assertJsonPath('total',0);
        $this->getJson(self::ADMIN."/users/{$u->id}/checkout-history")->assertOk()->assertJsonPath('data.0.apartment_code','CHECK-OUT');
        // A return starts a new stay, not a modification of the archived snapshot.
        $this->member($a,$u,'owner');
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active'=>true])->assertOk();
        $this->getJson(self::ADMIN."/apartments/$a")->assertOk()->assertJsonCount(0,'data.cards')->assertJsonCount(1,'data.members');
        $this->getJson(self::ADMIN."/apartments/$a/checkout-history")->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.cards.0.code','OUT-CARD');
        $this->postJson(self::API."/voting-sessions/{$av['id']}/ballots",['option_id'=>$av['options'][1]['id'],'apartment_id'=>$a])->assertConflict();
    }

    public function test_checkout_migration_archives_legacy_revoked_records(): void
    {
        $this->admin();
        $u = User::factory()->create(['name'=>'Legacy Resident']);
        $a = $this->apartment('LEGACY-OUT');
        $m = $this->member($a,$u,'resident');
        $card = $this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$m,'type'=>'resident','motorcycle_integrated'=>true,'motorcycle_type'=>'Scooter','plate'=>'59A-12345'])->assertCreated()->json('data.id');
        $child = $this->postJson(self::ADMIN."/apartments/$a/household-members",['name'=>'Legacy child','relationship'=>'child'])->assertCreated()->json('data.id');
        $migration = require app_path('MiniCrm/Migrations/2026_12_22_000006_add_checkout_history.php');
        $migration->down();
        Crm::table('memberships')->where('id',$m)->update(['status'=>'revoked','updated_at'=>now()->subDay()]);
        Crm::table('cards')->where('id',$card)->update(['status'=>'revoked']);
        Crm::table('household_members')->where('id',$child)->update(['status'=>'revoked']);
        $migration->up();
        $this->getJson(self::ADMIN."/apartments/$a/checkout-history?search=59A-12345")->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.legacy',true)->assertJsonPath('data.0.cards.0.plate','59A-12345');
        $this->getJson(self::ADMIN."/apartments/$a/checkout-history")->assertOk()->assertJsonPath('total',2);
        $this->getJson(self::ADMIN."/apartments/$a")->assertOk()->assertJsonCount(0,'data.members')->assertJsonCount(0,'data.household_members')->assertJsonCount(0,'data.cards');
        $this->assertDatabaseHas('minicrm_cards',['id'=>$card]);
    }

    public function test_zalo_visitor_can_vote_by_account_but_not_apartment(): void
    {
        $this->admin();
        $visitor = User::factory()->create();
        ExternalIdentity::create(['user_id'=>$visitor->id,'provider'=>'zalo','app_scope'=>config('bridge.zalo.miniapp_app_scope'),'external_subject'=>'crm-visitor-vote']);
        $a = $this->apartment('PUBLIC-1',2,false);
        $v = $this->postJson(self::ADMIN.'/voting-sessions',['title'=>'Public','type'=>'agreement'])->assertCreated()->json('data');
        $apt = $this->postJson(self::ADMIN.'/voting-sessions',['title'=>'Apartment','type'=>'agreement','vote_unit'=>'apartment'])->assertCreated()->json('data');
        $this->getJson(self::ADMIN."/voting-sessions/{$v['id']}/eligibilities")->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.apartment_count',0);
        $this->asResident($visitor);
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$v['id'])->assertJsonPath('data.0.units.0.has_voted',false);
        $this->postJson(self::API."/voting-sessions/{$apt['id']}/ballots",['option_id'=>$apt['options'][0]['id'],'apartment_id'=>$a])->assertForbidden();
        $this->postJson(self::API."/voting-sessions/{$v['id']}/ballots",['option_id'=>$v['options'][0]['id']])->assertCreated();
        $this->postJson(self::API."/voting-sessions/{$v['id']}/ballots",['option_id'=>$v['options'][1]['id']])->assertConflict();
        $this->assertTrue(Crm::protectsUser($visitor->id));
        $this->getJson(self::ADMIN."/voting-sessions/{$v['id']}/results")->assertOk()->assertJsonPath('data.stats.eligible_count',1)->assertJsonPath('data.stats.voted_count',1);
        $this->patchJson(self::ADMIN.'/settings/activation',['is_active'=>false])->assertOk();
        $this->getJson(self::API.'/voting-sessions')->assertForbidden();
    }

    public function test_household_records_count_capacity_without_creating_users(): void
    {
        $this->admin();
        $owner = User::factory()->create(); $guest = User::factory()->create();
        $a = $this->apartment('HOUSE-1'); $b = $this->apartment('HOUSE-2');
        $ownerId = $this->postJson(self::ADMIN."/apartments/$a/members",['user_id'=>$owner->id,'role'=>'owner','relationship'=>'self'])->assertOk()->assertJsonPath('data.relationship','self')->json('data.id');
        $before = User::count();
        $this->postJson(self::ADMIN."/apartments/$a/household-members",['name'=>'Child','relationship'=>'invalid'])->assertUnprocessable();
        $child = $this->postJson(self::ADMIN."/apartments/$a/household-members",['name'=>'Child','relationship'=>'child'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/apartments/$b/household-members/$child",['name'=>'Wrong','relationship'=>'parent'])->assertNotFound();
        $this->patchJson(self::ADMIN."/apartments/$a/household-members/$child",['name'=>'Child Updated','relationship'=>'child'])->assertOk();
        $this->asResident($owner);
        $token = $this->postJson(self::API."/apartments/$a/invitations")->assertCreated()->json('data.token');
        foreach (range(1,5) as $i) $this->postJson(self::ADMIN."/apartments/$a/household-members",['name'=>'Relative '.$i,'relationship'=>'parent'])->assertCreated();
        $this->assertSame($before,User::count());
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.member_count',7)->assertJsonCount(6,'data.household_members')->assertJsonCount(1,'data.members');
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.apartments.0.member_count',7);
        $this->postJson(self::API."/apartments/$a/invitations")->assertConflict();
        $this->postJson(self::ADMIN."/apartments/$a/household-members",['name'=>'Overflow','relationship'=>'other'])->assertConflict();
        $this->asResident($guest);
        $this->getJson(self::API."/apartments/$a")->assertForbidden();
        $this->postJson(self::API.'/invitations/accept',['token'=>$token])->assertConflict();
        $this->deleteJson(self::ADMIN."/apartments/$a/household-members/$child")->assertOk();
        $this->postJson(self::API.'/invitations/accept',['token'=>$token])->assertCreated();
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.member_count',7)->assertJsonCount(5,'data.household_members')->assertJsonCount(2,'data.members');
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$ownerId,'relationship'=>'self']);
    }

    public function test_phone_only_offer_requires_recipient_and_releases_slot_on_reject(): void
    {
        $this->admin();
        $a = $this->apartment('INV-NEW');
        $owner = User::factory()->create();
        $guest = User::factory()->create();
        $stranger = User::factory()->create();
        $this->member($a,$owner,'owner');
        ExternalIdentity::forceCreate(['user_id'=>$guest->id,'provider'=>'zalo','app_scope'=>config('bridge.zalo.miniapp_app_scope'),'external_subject'=>'phone-offer-guest','phone_encrypted'=>'0912345678','phone_verified_at'=>now(),'phone_lookup_hash'=>hash_hmac('sha256','0912345678',(string) config('app.key'))]);
        $this->asResident($owner);
        $path = self::API."/apartments/$a/phone-invitations";
        $id = $this->postJson($path,['phone'=>'84912345678','message'=>'Welcome'])->assertCreated()->assertJsonPath('data.status','pending')->json('data.id');
        $this->getJson(self::API."/apartments/$a")->assertJsonPath('data.member_count',2)->assertJsonPath('data.household_members.0.invitation_status','waiting_confirmation');
        $this->postJson($path,['phone'=>'0912345678'])->assertConflict();
        $this->asResident($stranger);
        $this->getJson(self::API.'/invitations/incoming')->assertJsonCount(0,'data');
        $this->postJson(self::API."/phone-offers/$id/decision",['decision'=>'accept'])->assertNotFound();
        $this->asResident($guest);
        $this->getJson(self::API.'/invitations/incoming')->assertJsonPath('data.0.offer_id',$id)->assertJsonPath('data.0.message','Welcome');
        $this->postJson(self::API."/phone-offers/$id/decision",['decision'=>'reject'])->assertOk();
        $this->asResident($owner);
        $this->getJson(self::API."/apartments/$a")->assertJsonPath('data.member_count',1);
        $id = $this->postJson($path,['phone'=>'0912345678'])->assertCreated()->json('data.id');
        $this->asResident($guest);
        $this->postJson(self::API."/phone-offers/$id/decision",['decision'=>'accept'])->assertCreated()->assertJsonPath('data.role','resident');
        $this->postJson(self::API."/phone-offers/$id/decision",['decision'=>'accept'])->assertNotFound();
        $this->assertDatabaseHas('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$guest->id,'role'=>'resident']);
    }

    public function test_miniapp_service_request_visibility_for_three_manager_roles(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();
        $a = $this->apartment('GLPI-VISIBILITY');
        $b = $this->apartment('GLPI-OTHER');
        $owner = User::factory()->create();
        $co = User::factory()->create();
        $tenant = User::factory()->create();
        $resident = User::factory()->create();
        $other = User::factory()->create();
        $this->member($a,$owner,'owner');
        $this->member($a,$co,'co_owner');
        $this->member($a,$tenant,'tenant_representative',now()->addDays(10)->toDateTimeString());
        $this->member($a,$resident,'resident');
        $this->member($b,$other,'owner');
        config(['minicrm.glpi_enabled'=>true]);
        foreach ([[$owner,'0912345671'],[$co,'0912345672'],[$tenant,'0912345673']] as [$actor,$phone]) {
            $this->asResident($actor);
            $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.apartments.0.can_manage_members',true);
            $this->postJson(self::API."/apartments/$a/phone-invitations",['phone'=>$phone])->assertCreated();
        }
        $path = self::API."/apartments/$a/service-requests";
        foreach ([$owner,$co] as $actor) {
            $this->asResident($actor);
            $this->getJson($path)->assertOk()->assertJsonCount(0,'data');
            $this->getJson(self::API."/apartments/$b/service-requests")->assertForbidden();
        }
        $this->asResident($tenant);
        $this->getJson($path)->assertOk()->assertJsonCount(0,'data');
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.household_members.0.glpi_request',null)->assertJsonPath('data.household_members.2.glpi_request',null);
        foreach ([$resident,$other] as $actor) {
            $this->asResident($actor);
            $this->getJson($path)->assertForbidden();
        }
    }

    public function test_invite_and_accept_remain_local_with_glpi_enabled(): void
    {
        config(['services.glpi.base_url'=>'https://glpi.example.test','services.glpi.user_token'=>'test-user-token']);
        $this->admin();
        $a = $this->apartment('INV-GLPI');
        $owner = User::factory()->create();
        $guest = User::factory()->create();
        $this->member($a,$owner,'owner');
        config(['minicrm.glpi_enabled'=>true]);
        ExternalIdentity::forceCreate(['user_id'=>$guest->id,'provider'=>'zalo','app_scope'=>config('bridge.zalo.miniapp_app_scope'),'external_subject'=>'phone-glpi-guest','phone_encrypted'=>'84912345678','phone_verified_at'=>now(),'phone_lookup_hash'=>hash_hmac('sha256','84912345678',(string) config('app.key'))]);
        $this->asResident($owner);
        $id = $this->postJson(self::API."/apartments/$a/phone-invitations",['phone'=>'0912345678'])->assertCreated()->json('data.id');
        $this->assertDatabaseMissing('minicrm_service_requests',['reference'=>'household:'.$id]);
        $this->assertDatabaseHas('minicrm_audit_logs',['action'=>'household.saved','entity_id'=>$id]);
        // A legacy queued invitation must also remain local; do not replay it on deploy.
        Crm::table('service_requests')->insert([
            'reference'=>'household:'.$id,'kind'=>'member_invitation','apartment_id'=>$a,
            'details'=>'{}','status'=>'pending','sync_status'=>'queued','created_at'=>now(),'updated_at'=>now(),
        ]);
        Crm::table('service_requests')->insert([
            'reference'=>'change:legacy-add','kind'=>'member_change','apartment_id'=>$a,
            'details'=>'{"action":"membership.assigned"}','status'=>'approved','sync_status'=>'queued','created_at'=>now(),'updated_at'=>now(),
        ]);
        \Illuminate\Support\Facades\Http::fake();
        $this->assertSame(0,\App\MiniCrm\Services\ServiceRequests::sync());
        $this->asResident($guest);
        $this->getJson(self::API.'/invitations/incoming')->assertOk()->assertJsonPath('data.0.glpi_pending',false);
        $membership = $this->postJson(self::API."/phone-offers/$id/decision",['decision'=>'accept'])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$membership,'user_id'=>$guest->id,'role'=>'resident']);
        $this->assertDatabaseHas('minicrm_audit_logs',['action'=>'invitation.accepted','entity_id'=>$membership]);
        $this->assertSame(0,\App\MiniCrm\Services\ServiceRequests::sync());
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_glpi_uncertain_ticket_is_reconciled_without_reposting_and_rejections_can_retry(): void
    {
        $this->admin();
        $a = $this->apartment('GLPI-RECOVER');
        $u = User::factory()->create();
        $this->prelinkedFixture($a,$u);
        $this->asResident($u);
        config(['minicrm.glpi_enabled'=>true,'minicrm.glpi_approver_id'=>11,'minicrm.glpi_entity_id'=>0,
            'services.glpi.base_url'=>'https://glpi.example.test','services.glpi.user_token'=>'test-new-token','services.glpi.app_token'=>'test-app-token']);
        $title = '';
        $mode = 'reject';
        $creates = 0;
        $apiUser = 10;
        \Illuminate\Support\Facades\Http::fake(function ($req) use (&$mode,&$creates,&$title,&$apiUser) {
            $path = parse_url($req->url(),PHP_URL_PATH);
            if (str_ends_with($path,'/initSession')) {
                $this->assertTrue($req->hasHeader('Authorization','user_token test-new-token'));
                $this->assertTrue($req->hasHeader('App-Token','test-app-token'));
            }
            if (str_ends_with($path,'/Ticket') && $req->method() === 'POST') {
                $this->assertSame(11,$req['input']['_users_id_requester']);
                $creates++;
                return $mode === 'reject'
                    ? \Illuminate\Support\Facades\Http::response(['ERROR_RIGHT_MISSING','private error detail'],403)
                    : \Illuminate\Support\Facades\Http::response([],500);
            }
            return match (basename($path)) {
                'initSession'=>\Illuminate\Support\Facades\Http::response(['session_token'=>'test-session']),
                'killSession'=>\Illuminate\Support\Facades\Http::response([]),
                'getFullSession'=>\Illuminate\Support\Facades\Http::response(['session'=>['glpiID'=>$apiUser]]),
                'Ticket'=>\Illuminate\Support\Facades\Http::response($mode === 'found' ? ['totalcount'=>1,'data'=>[['1'=>$title,'2'=>107]]] : ['totalcount'=>0,'data'=>[]]),
                'TicketValidation'=>\Illuminate\Support\Facades\Http::response(['id'=>207],201),
                '107'=>\Illuminate\Support\Facades\Http::response(['id'=>107,'name'=>$title,'entities_id'=>0]),
                default=>\Illuminate\Support\Facades\Http::response([],404),
            };
        });
        $id = $this->postJson(self::API.'/verifications',['apartment_code'=>'GLPI-RECOVER','role'=>'owner'])->assertCreated()->assertJsonPath('data.glpi_ticket_id',null)->json('data.id');
        $reference = 'verification:'.$id;
        $title = '[MiniCRM '.$reference.'] verification';
        $this->patchJson(self::ADMIN."/verifications/$id",['status'=>'approved','decision_note'=>'Pending GLPI'])->assertConflict()->assertJsonPath('message','glpi_approval_pending');
        $path = self::ADMIN."/verifications/$id/glpi-ticket";
        $this->postJson($path)->assertConflict();
        $row = Crm::table('service_requests')->where('reference',$reference);
        $this->assertSame('queued',$row->first()->sync_status);
        $this->assertStringContainsString('expected MiniCRM approver ID 11',$row->first()->sync_error);
        $this->assertStringNotContainsString('test-new-token',$row->first()->sync_error);
        $this->assertSame(0,$creates);
        $apiUser = 11;
        $this->postJson($path)->assertConflict();
        $this->assertSame('failed_create_ticket',$row->first()->sync_status);
        $this->assertStringContainsString('403',$row->first()->sync_error);
        $this->assertStringNotContainsString('private error detail',$row->first()->sync_error);
        $mode = 'uncertain';
        $this->postJson($path)->assertConflict();
        $this->assertSame('uncertain_create_ticket',$row->first()->sync_status);
        $this->postJson($path)->assertConflict();
        $this->assertSame(2,$creates);
        $mode = 'found';
        $this->postJson($path)->assertOk()->assertJsonPath('data.ticket_id',107)->assertJsonPath('data.approval_id',207);
        $this->assertSame(2,$creates);
        $this->assertNull($row->first()->sync_error);
    }

    public function test_glpi_verification_can_create_and_approve_directly_from_admin(): void
    {
        $this->admin();
        $a = $this->apartment('GLPI-VERIFY');
        $guest = User::factory()->create();
        $this->prelinkedFixture($a,$guest);
        config(['minicrm.glpi_enabled'=>true,'minicrm.glpi_approver_id'=>0,'services.glpi.base_url'=>'https://glpi.example.test','services.glpi.user_token'=>'test-user-token']);
        $this->asResident($guest);
        $decision = ['status'=>'approved','decision_note'=>'Checked by BQL'];
        $status = 2;
        $apiUser = 7;
        $creates = 0;
        $updates = 0;
        \Illuminate\Support\Facades\Http::fake(function ($req) use (&$status,&$apiUser,&$creates,&$updates) {
            $endpoint = basename($req->url());
            if ($endpoint === 'Ticket' && $req->method() === 'POST') $creates++;
            if ($endpoint === 'TicketValidation' && $req->method() === 'POST') {
                $this->assertSame(7,$req['input']['items_id_target']);
            }
            if ($endpoint === '207' && $req->method() === 'PUT') {
                $updates++;
                $status = $req['input']['status'];
                $this->assertStringContainsString('admin:', $req['input']['comment_validation']);
                $this->assertStringContainsString('Checked by BQL', $req['input']['comment_validation']);
                return \Illuminate\Support\Facades\Http::response([['207'=>true]]);
            }
            return match ($endpoint) {
                'initSession'=>\Illuminate\Support\Facades\Http::response(['session_token'=>'test-session']),
                'killSession'=>\Illuminate\Support\Facades\Http::response([]),
                'getFullSession'=>\Illuminate\Support\Facades\Http::response(['session'=>['glpiID'=>$apiUser]]),
                'Ticket'=>\Illuminate\Support\Facades\Http::response(['id'=>107],201),
                'TicketValidation'=>\Illuminate\Support\Facades\Http::response(['id'=>207],201),
                '207'=>\Illuminate\Support\Facades\Http::response(['tickets_id'=>107,'itemtype_target'=>'User','items_id_target'=>7,'status'=>$status]),
                '107'=>\Illuminate\Support\Facades\Http::response([['107'=>true]]),
                default=>\Illuminate\Support\Facades\Http::response([],404),
            };
        });
        $id = $this->postJson(self::API.'/verifications',['apartment_code'=>'GLPI-VERIFY','role'=>'owner'])->assertCreated()
            ->assertJsonPath('data.glpi_ticket_id',107)->assertJsonPath('data.glpi_approval_id',207)->json('data.id');
        $this->assertSame(1,$creates);
        $ticketPath = self::ADMIN."/verifications/$id/glpi-ticket";
        $this->postJson($ticketPath)->assertOk()->assertJsonPath('data.ticket_id',107)->assertJsonPath('data.approval_id',207);
        $this->postJson($ticketPath)->assertOk();
        $this->assertSame(1,$creates);
        $apiUser = 8;
        $this->patchJson(self::ADMIN."/verifications/$id",$decision)->assertConflict()->assertJsonPath('message','glpi_decision_failed');
        $this->assertDatabaseMissing('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$guest->id,'role'=>'owner']);
        $this->assertSame(0,$updates);
        $apiUser = 7;
        $this->patchJson(self::ADMIN."/verifications/$id",$decision)->assertOk();
        $this->assertSame(1,$updates);
        $this->assertSame(3,$status);
        $this->assertDatabaseHas('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$guest->id,'role'=>'owner']);
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'verification:'.$id,'ticket_id'=>107,'approval_id'=>207,'status'=>'approved']);
    }

    public function test_card_requests_create_glpi_ticket_approval_and_admin_decision_without_duplicate_audit(): void
    {
        $this->admin();
        $a=$this->apartment('CARD-GLPI'); $demo=$this->apartment('CARD-DEMO',2,false);
        $owner=User::factory()->create();
        $m=$this->member($a,$owner,'owner'); $dm=$this->member($demo,$owner,'owner');
        $this->asResident($owner);
        config(['minicrm.glpi_enabled'=>true,'minicrm.glpi_approver_id'=>11,'services.glpi.base_url'=>'https://glpi.example.test','services.glpi.user_token'=>'test-token']);
        $tickets=0; $approvals=0; $decisions=[]; $states=[]; $failDecision=true;
        \Illuminate\Support\Facades\Http::fake(function ($req) use (&$tickets,&$approvals,&$decisions,&$states,&$failDecision) {
            $endpoint=basename($req->url());
            if ($endpoint==='Ticket' && $req->method()==='POST') {
                $this->assertSame(2,$req['input']['type']); $this->assertStringContainsString('card_request',$req['input']['name']);
                return \Illuminate\Support\Facades\Http::response(['id'=>100+(++$tickets)],201);
            }
            if ($endpoint==='TicketValidation' && $req->method()==='POST') {
                $id=200+(++$approvals); $states[$id]=['tickets_id'=>$req['input']['tickets_id'],'itemtype_target'=>'User','items_id_target'=>11,'status'=>2];
                return \Illuminate\Support\Facades\Http::response(['id'=>$id],201);
            }
            if (isset($states[(int)$endpoint])) {
                if ($req->method()==='PUT') {
                    if ($failDecision) return \Illuminate\Support\Facades\Http::response([],403);
                    $states[(int)$endpoint]['status']=$req['input']['status']; $decisions[]=$req['input']['status'];
                    return \Illuminate\Support\Facades\Http::response([[$endpoint=>true]]);
                }
                return \Illuminate\Support\Facades\Http::response($states[(int)$endpoint]);
            }
            return match ($endpoint) {
                'initSession'=>\Illuminate\Support\Facades\Http::response(['session_token'=>'test-session']),
                'killSession'=>\Illuminate\Support\Facades\Http::response([]),
                'getFullSession'=>\Illuminate\Support\Facades\Http::response(['session'=>['glpiID'=>11]]),
                default=>\Illuminate\Support\Facades\Http::response([[$endpoint=>true]]),
            };
        });
        $ids=[];
        foreach (['resident','motorcycle','car'] as $type) {
            $data=['membership_id'=>$m,'type'=>$type==='motorcycle'?'resident':$type]+($type==='resident'?[]:['plate'=>'51A-12345'])+($type==='motorcycle'?['motorcycle_type'=>'Scooter','motorcycle_integrated'=>true]:[])+($type==='car'?['parking_space_id'=>$this->parking($a,'P02')]:[]);
            $path=$type==='car'?self::ADMIN."/apartments/$a/cards":self::API."/apartments/$a/cards";
            $ids[]=$this->postJson($path,$data)->assertCreated()->assertJsonPath('data.status','pending')->assertJsonPath('data.glpi_ticket_id',100+count($ids)+1)->assertJsonPath('data.glpi_approval_id',200+count($ids)+1)->json('data.id');
        }
        $this->assertSame(3,$tickets); $this->assertSame(3,$approvals);
        $this->assertDatabaseMissing('minicrm_audit_logs',['entity'=>'card','entity_id'=>$ids[0],'action'=>'card.requested']);
        $this->getJson(self::API."/apartments/$a/service-requests")->assertOk()->assertJsonCount(3,'data');
        $path=self::ADMIN.'/cards/'.$ids[0];
        $this->postJson($path.'/glpi-ticket')->assertOk();
        $this->assertSame(3,$tickets);
        $this->patchJson($path,['status'=>'active','code'=>'CARD-01'])->assertConflict()->assertJsonPath('message','glpi_decision_failed');
        $this->assertDatabaseHas('minicrm_cards',['id'=>$ids[0],'status'=>'pending']);
        $failDecision=false;
        $this->patchJson($path,['status'=>'active','code'=>'CARD-01','decision_note'=>'Checked by BQL'])->assertOk()->assertJsonPath('data.status','active');
        $this->patchJson(self::ADMIN.'/cards/'.$ids[1],['status'=>'rejected'])->assertOk();
        $this->assertSame([3,4],$decisions);
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'card:'.$ids[0],'status'=>'approved']);
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'card:'.$ids[1],'status'=>'rejected']);
        $this->assertDatabaseMissing('minicrm_audit_logs',['entity'=>'card','entity_id'=>$ids[0],'action'=>'card.active']);
        $demoCard=$this->postJson(self::ADMIN."/apartments/$demo/cards",['membership_id'=>$dm,'type'=>'resident'])->assertCreated()->assertJsonPath('data.glpi_ticket_id',null)->json('data.id');
        $this->patchJson(self::ADMIN.'/cards/'.$demoCard,['status'=>'active','code'=>'DEMO-01'])->assertOk()->assertJsonPath('data.effective_status','inactive');
        $this->assertDatabaseMissing('minicrm_service_requests',['reference'=>'card:'.$demoCard]);
        $this->assertSame(3,$tickets);
        $guest=User::factory()->create();
        $guestMember=$this->member($a,$guest);
        $pending=$this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$guestMember,'type'=>'resident'])->assertCreated()->json('data.id');
        $this->deleteJson(self::ADMIN."/apartments/$a/members/$guestMember")->assertOk();
        $this->assertDatabaseMissing('minicrm_cards',['id'=>$pending]);
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'card:'.$pending,'status'=>'rejected']);
        $this->assertSame(1,\App\MiniCrm\Services\ServiceRequests::sync('card:'.$pending));
        $this->assertSame([3,4,4],$decisions);
        $this->assertSame(4,$tickets);
    }

    public function test_lost_card_creates_separate_glpi_incident_and_feed_respects_roles(): void
    {
        $this->admin();
        $a=$this->apartment('LOSS-TICKET');
        $owner=User::factory()->create();$resident=User::factory()->create();$other=User::factory()->create();
        $this->member($a,$owner,'owner');$m=$this->member($a,$resident);$this->member($a,$other);
        $card=$this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$m,'type'=>'resident'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card",['status'=>'active','code'=>'LOSS-01'])->assertOk();
        $this->asResident($resident);
        config(['minicrm.glpi_enabled'=>true,'minicrm.glpi_approver_id'=>11,'services.glpi.base_url'=>'https://glpi.example.test','services.glpi.user_token'=>'test-token']);
        $created=0;
        \Illuminate\Support\Facades\Http::fake(function($req) use (&$created){
            $endpoint=basename($req->url());
            if($endpoint==='Ticket'&&$req->method()==='POST'){
                $created++;
                $this->assertSame(1,$req['input']['type']);
                $this->assertStringContainsString('card_lost:',$req['input']['name']);
                $this->assertStringContainsString('LOSS-01',$req['input']['content']);
                return \Illuminate\Support\Facades\Http::response(['id'=>501],201);
            }
            return match($endpoint){
                'initSession'=>\Illuminate\Support\Facades\Http::response(['session_token'=>'test-session']),
                'killSession'=>\Illuminate\Support\Facades\Http::response([]),
                'getFullSession'=>\Illuminate\Support\Facades\Http::response(['session'=>['glpiID'=>11]]),
                default=>\Illuminate\Support\Facades\Http::response([[$endpoint=>true]]),
            };
        });
        $this->postJson(self::API."/cards/$card/report-lost")->assertOk();
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'card_lost:'.$card,'ticket_id'=>501,'sync_status'=>'synced']);
        $this->assertSame(1,$created);
        $this->postJson(self::API."/cards/$card/report-lost")->assertConflict();
        $this->assertSame(1,$created);
        foreach ([$resident,$owner,$other] as $viewer) {
            $this->asResident($viewer);
            $rows=\App\Helpdesk\RequestFeed::business($viewer->id)->get();
            $this->assertSame($viewer->id===$other->id?0:1,$rows->count());
        }
    }

    public function test_glpi_approval_is_independent_of_blocked_owner_change_and_link_retry(): void
    {
        $this->admin();
        $a=$this->apartment('GLPI-OWNER');
        $owner=User::factory()->create();
        $replacement=User::factory()->create();
        $m=$this->member($a,$owner,'owner');
        $this->member($a,$replacement);
        $this->asResident($owner);
        config(['minicrm.glpi_enabled'=>true,'minicrm.glpi_approver_id'=>11,'services.glpi.base_url'=>'https://glpi.example.test','services.glpi.user_token'=>'test-token']);
        $status=2; $decisions=0; $creates=0; $ticketStatuses=[];
        \Illuminate\Support\Facades\Http::fake(function ($req) use (&$status,&$decisions,&$creates,&$ticketStatuses) {
            $endpoint=basename($req->url());
            if ($endpoint==='Ticket' && $req->method()==='POST') $creates++;
            if ($endpoint==='207' && $req->method()==='PUT') {
                $decisions++; $status=$req['input']['status'];
                return \Illuminate\Support\Facades\Http::response([['207'=>true]]);
            }
            if ($endpoint==='107' && $req->method()==='PUT') $ticketStatuses[]=$req['input']['status'] ?? null;
            return match ($endpoint) {
                'initSession'=>\Illuminate\Support\Facades\Http::response(['session_token'=>'test-session']),
                'killSession'=>\Illuminate\Support\Facades\Http::response([]),
                'getFullSession'=>\Illuminate\Support\Facades\Http::response(['session'=>['glpiID'=>11]]),
                'Ticket'=>\Illuminate\Support\Facades\Http::response(['id'=>107],201),
                'TicketValidation'=>\Illuminate\Support\Facades\Http::response(['id'=>207],201),
                '207'=>\Illuminate\Support\Facades\Http::response(['tickets_id'=>107,'itemtype_target'=>'User','items_id_target'=>11,'status'=>$status]),
                '107'=>\Illuminate\Support\Facades\Http::response([['107'=>true]]),
                default=>\Illuminate\Support\Facades\Http::response([],404),
            };
        });
        $request=['apartment_code'=>'GLPI-OWNER','role'=>'tenant_representative'];
        $id=$this->postJson(self::API.'/verifications',$request)->assertCreated()->json('data.id');
        $path=self::ADMIN."/verifications/$id";
        $this->patchJson($path,['status'=>'approved','decision_note'=>'Approved by BQL'])->assertOk()
            ->assertJsonPath('data.status','approved')->assertJsonPath('data.link_status','blocked')->assertJsonPath('data.link_error','apartment_owner_required');
        $this->assertSame(3,$status);
        $this->assertSame(1,$decisions);
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$m,'role'=>'owner']);
        $this->postJson(self::API.'/verifications',$request)->assertConflict()->assertJsonPath('message','verification_link_blocked');
        $this->getJson(self::API.'/verification-apartments')->assertOk()->assertJsonPath('data.0.verification_state','link_blocked');
        $this->assertSame(1,Crm::table('verifications')->where('apartment_id',$a)->count());
        $this->postJson($path.'/link')->assertOk()->assertJsonPath('data.link_status','blocked');
        $this->assertSame(1,\App\MiniCrm\Services\ServiceRequests::sync('verification:'.$id));
        $this->assertSame(2,end($ticketStatuses));
        $this->patchJson(self::ADMIN."/apartments/$a/members/$m",['role'=>'tenant_representative','valid_until'=>now()->addMonth()->toISOString(),'replacement_owner_user_id'=>$replacement->id,'replacement_owner_is_residing'=>true])->assertOk();
        $this->postJson($path.'/link')->assertOk()->assertJsonPath('data.link_status','linked');
        $this->postJson($path.'/link')->assertOk()->assertJsonPath('data.link_status','linked');
        $this->assertSame(1,\App\MiniCrm\Services\ServiceRequests::sync('verification:'.$id));
        $this->assertSame(5,end($ticketStatuses));
        $this->assertSame(1,$decisions);
        $this->assertSame(1,$creates);
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$m,'role'=>'tenant_representative']);
        $this->assertSame(1,Crm::owners($a)->count());
    }

    public function test_manual_phone_request_accepts_new_phone_only_offer_after_owner_approval(): void
    {
        $this->admin();
        $a = $this->apartment('PHONE-MANUAL');
        $owner = User::factory()->create();
        $guest = User::factory()->create();
        $this->member($a,$owner,'owner');
        $this->asResident($owner);
        $offer = $this->postJson(self::API."/apartments/$a/phone-invitations",['phone'=>'0912345678'])
            ->assertCreated()->assertJsonPath('data.status','pending')->json('data.id');
        $this->asResident($guest);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonCount(0,'data.apartments');
        $this->getJson(self::API.'/invitations/incoming')->assertOk()->assertJsonCount(0,'data');
        $id = $this->postJson(self::API.'/invitations/phone-request',['phone'=>'84912345678'])
            ->assertStatus(202)->assertJsonPath('data.status','pending')->json('data.id');
        $this->assertDatabaseMissing('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$guest->id]);
        $this->getJson(self::API.'/invitations/my-phone-requests')->assertJsonPath('data.0.status','pending');
        $this->asResident($owner);
        $this->getJson(self::API."/apartments/$a/phone-requests")->assertJsonPath('data.0.household_member_id',$offer);
        $this->postJson(self::API."/apartments/$a/phone-requests/$id",['decision'=>'approve'])->assertCreated();
        $this->asResident($guest);
        $this->getJson(self::API.'/me')->assertJsonPath('data.apartments.0.apartment.id',$a);
        $this->getJson(self::API.'/invitations/my-phone-requests')->assertJsonPath('data.0.status','accepted');
    }

    public function test_phone_entered_as_offline_name_creates_an_approvable_invitation(): void
    {
        $this->admin();
        $a=$this->apartment('PHONE-AS-NAME');
        $owner=User::factory()->create();$guest=User::factory()->create();
        $this->member($a,$owner,'owner');$this->asResident($owner);
        $path=self::API."/apartments/$a";
        $offer=$this->postJson("$path/household-members",['name'=>'0912345678','relationship'=>'parent'])
            ->assertCreated()->assertJsonPath('data.status','pending')->json('data.id');
        $this->assertDatabaseHas('minicrm_household_members',['id'=>$offer,'relationship'=>'parent','phone_lookup_hash'=>hash_hmac('sha256','84912345678',(string)config('app.key'))]);
        $this->assertDatabaseMissing('minicrm_household_members',['id'=>$offer,'name'=>'0912345678']);
        $this->asResident($guest);
        $id=$this->postJson(self::API.'/invitations/phone-request',['phone'=>'84912345678'])->assertStatus(202)->json('data.id');
        $this->assertDatabaseMissing('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$guest->id]);
        $this->asResident($owner);
        $this->postJson("$path/phone-requests/$id",['decision'=>'approve'])->assertCreated();
        $this->assertDatabaseHas('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$guest->id,'role'=>'resident']);
    }

    public function test_existing_offline_slot_can_be_converted_by_manager_or_admin_without_duplication(): void
    {
        $this->admin();$a=$this->apartment('PHONE-RECOVERY');
        $owner=User::factory()->create();$guest=User::factory()->create();$other=User::factory()->create();
        $this->member($a,$owner,'owner');$this->asResident($owner);
        $path=self::API."/apartments/$a";
        $legacy=Crm::table('household_members')->insertGetId(['apartment_id'=>$a,'name'=>'0912345678','relationship'=>'parent','added_by'=>$owner->id,'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $named=$this->postJson("$path/household-members",['name'=>'Guest','relationship'=>'child'])->assertCreated()->json('data.id');
        $this->postJson("$path/phone-invitations",['phone'=>'0912345678'])->assertCreated()->assertJsonPath('data.id',$legacy);
        $this->assertDatabaseHas('minicrm_household_members',['id'=>$legacy,'invitation_expires_at'=>null,'phone_lookup_hash'=>hash_hmac('sha256','84912345678',(string)config('app.key'))]);
        $this->assertDatabaseMissing('minicrm_household_members',['id'=>$legacy,'name'=>'0912345678']);
        $this->actingAs(BackendAdmin::findOrFail(1),'backend_admin');
        $this->patchJson(self::ADMIN."/apartments/$a/household-members/$named",['name'=>'Guest','relationship'=>'child','phone'=>'0901234567','phone_confirmation'=>'0901234567'])->assertOk()->assertJsonPath('data.id',$named);
        $this->asResident($owner);
        $existing=$this->postJson("$path/household-members",['name'=>'Another guest','relationship'=>'other'])->assertCreated()->json('data.id');
        $this->postJson("$path/phone-invitations",['phone'=>'0987654321','household_member_id'=>$existing])->assertCreated()->assertJsonPath('data.id',$existing);
        $this->postJson("$path/phone-invitations",['phone'=>'0987654321','household_member_id'=>$existing])->assertConflict();
        $this->assertDatabaseCount('minicrm_household_members',3);
        $this->asResident($guest);
        $this->postJson(self::API.'/invitations/phone-request',['phone'=>'0912345678'])->assertStatus(202);
        $this->asResident($other);
        $this->postJson(self::API.'/invitations/phone-request',['phone'=>'0901234567'])->assertStatus(202);
        $this->assertDatabaseMissing('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$other->id]);
    }

    public function test_verified_phone_offer_for_privileged_role_still_requires_owner_approval(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();
        $a = $this->apartment('VERIFIED-ROLE-INVITE');
        $owner = User::factory()->create();
        $guest = User::factory()->create();
        $this->member($a,$owner,'owner');
        ExternalIdentity::forceCreate(['user_id'=>$guest->id,'provider'=>'zalo','app_scope'=>config('bridge.zalo.miniapp_app_scope'),'external_subject'=>'verified-role-invite','phone_encrypted'=>'0912345678','phone_verified_at'=>now(),'phone_lookup_hash'=>hash_hmac('sha256','0912345678',(string)config('app.key'))]);
        $this->asResident($owner);
        $slot = $this->postJson(self::API."/apartments/$a/phone-invitations",['phone'=>'0912345678','role'=>'co_owner'])->assertCreated()->json('data.id');
        $this->asResident($guest);
        $this->getJson(self::API.'/invitations/incoming')->assertJsonPath('data.0.invited_role','co_owner');
        $id = $this->postJson(self::API."/phone-offers/$slot/decision",['decision'=>'accept'])->assertStatus(202)->json('data.id');
        $this->getJson(self::API.'/invitations/incoming')->assertJsonCount(0,'data');
        $this->assertDatabaseMissing('minicrm_memberships',['user_id'=>$guest->id]);
        $this->asResident($owner);
        $this->postJson(self::API."/apartments/$a/phone-requests/$id",['decision'=>'approve'])->assertCreated()->assertJsonPath('data.role','co_owner');
    }

    public function test_owner_can_invite_co_owner_and_authorized_tenant_by_phone(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();
        $a = $this->apartment('ROLE-INVITE');
        $owner = User::factory()->create();
        $co = User::factory()->create();
        $tenant = User::factory()->create();
        $this->member($a,$owner,'owner');
        $path = self::API."/apartments/$a";
        $this->asResident($owner);
        $this->postJson("$path/phone-invitations",['phone'=>'0911111111','role'=>'tenant_representative'])->assertUnprocessable();
        $until = now()->addMonth()->utc()->toDateTimeString();
        $this->postJson("$path/phone-invitations",['phone'=>'0911111111','role'=>'tenant_representative','valid_until'=>now()->subDay()->toISOString()])->assertUnprocessable();
        $this->postJson("$path/phone-invitations",['phone'=>'0911111111','role'=>'co_owner'])->assertCreated();
        $this->postJson("$path/phone-invitations",['phone'=>'0922222222','role'=>'tenant_representative','valid_until'=>$until])->assertCreated();
        $this->getJson($path)->assertJsonPath('data.household_members.0.invited_role','co_owner');
        foreach ([[$co,'0911111111','co_owner'],[$tenant,'0922222222','tenant_representative']] as [$user,$phone,$role]) {
            $this->asResident($user);
            $this->postJson(self::API.'/invitations/phone-request',['phone'=>$phone,'role'=>$role])->assertUnprocessable();
            $id = $this->postJson(self::API.'/invitations/phone-request',['phone'=>$phone])->assertStatus(202)->json('data.id');
            $this->assertDatabaseMissing('minicrm_memberships',['user_id'=>$user->id]);
            $this->postJson(self::API."/invitations/$id/accept")->assertNotFound();
            $this->asResident($owner);
            $this->getJson("$path/phone-requests")->assertJsonPath('data.0.invited_role',$role);
            $this->postJson("$path/phone-requests/$id",['decision'=>'approve'])->assertCreated()->assertJsonPath('data.role',$role);
            $this->assertDatabaseHas('minicrm_memberships',['user_id'=>$user->id,'role'=>$role,'valid_until'=>$role==='tenant_representative'?$until:null]);
        }
        foreach ([$co,$tenant] as $user) {
            $this->asResident($user);
            $this->postJson("$path/phone-invitations",['phone'=>'0933333333','role'=>'co_owner'])->assertForbidden();
        }
    }

    public function test_resident_roster_separates_linked_members_from_legacy_and_current_phone_invites(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();
        $a = $this->apartment('ROSTER-COUNT');
        $owner = User::factory()->create();
        $this->member($a,$owner,'owner');
        $this->member($a,User::factory()->create(),'resident');
        $this->member($a,User::factory()->create(),'resident');
        $this->asResident($owner);
        $path = self::API."/apartments/$a";
        $this->postJson("$path/phone-invitations",['phone'=>'0911111111','name'=>'Legacy','relationship'=>'child'])->assertCreated();
        $this->postJson("$path/phone-invitations",['phone'=>'0911111112'])->assertCreated();
        $this->postJson("$path/phone-invitations",['phone'=>'0911111113'])->assertCreated();
        $id = $this->postJson("$path/phone-invitations",['phone'=>'0911111114'])->assertCreated()->json('data.id');
        Crm::table('household_members')->where('id',$id)->update(['invitation_expires_at'=>now()->subMinute()]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.member_count',7)
            ->assertJsonPath('data.linked_member_count',3)->assertJsonPath('data.offline_member_count',0)
            ->assertJsonPath('data.pending_invitation_count',3)->assertJsonPath('data.expired_invitation_count',1)
            ->assertJsonPath('data.household_members.0.phone_offer',false)
            ->assertJsonPath('data.household_members.0.is_phone_invitation',true)
            ->assertJsonCount(4,'data.household_members');
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.apartments.0.member_count',7)
            ->assertJsonPath('data.apartments.0.linked_member_count',3)
            ->assertJsonPath('data.apartments.0.pending_invitation_count',3)
            ->assertJsonPath('data.apartments.0.expired_invitation_count',1);
        $this->deleteJson("$path/household-members/$id")->assertOk();
        $this->getJson($path)->assertJsonPath('data.member_count',6)->assertJsonPath('data.expired_invitation_count',0);
    }

    public function test_unique_management_role_slots_include_pending_offers(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();
        $a = $this->apartment('UNIQUE-ROLES');
        $b = $this->apartment('UNIQUE-OTHER');
        $owner = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->member($a,$owner,'owner');
        $this->asResident($owner);
        $path = self::API."/apartments/$a";
        $adminPath = self::ADMIN."/apartments/$a";
        $until = now()->addMonth()->toISOString();
        $this->postJson("$path/phone-invitations",['phone'=>'0911111111','role'=>'co_owner'])->assertCreated();
        $this->postJson("$path/phone-invitations",['phone'=>'0911111112','role'=>'co_owner'])->assertConflict()->assertJsonPath('message','co_owner_slot_full');
        $this->postJson("$adminPath/members",['user_id'=>$first->id,'role'=>'co_owner'])->assertConflict();
        $this->getJson($path)->assertJsonPath('data.role_slots.co_owner',0)->assertJsonPath('data.role_slots.tenant_representative',1);
        $this->postJson("$adminPath/members",['user_id'=>$first->id,'role'=>'tenant_representative','valid_until'=>$until])->assertOk();
        $this->postJson("$path/phone-invitations",['phone'=>'0911111113','role'=>'tenant_representative','valid_until'=>$until])->assertConflict()->assertJsonPath('message','tenant_representative_slot_full');
        $this->postJson("$adminPath/members",['user_id'=>$second->id,'role'=>'tenant_representative','valid_until'=>$until])->assertConflict();
        $this->postJson("$adminPath/members",['user_id'=>$second->id,'role'=>'resident'])->assertOk();
        $this->postJson(self::ADMIN."/apartments/$b/members",['user_id'=>$second->id,'role'=>'co_owner'])->assertOk();

        Crm::table('household_members')->where('apartment_id',$a)->where('invited_role','co_owner')->update(['invitation_expires_at'=>now()->subMinute()]);
        $this->postJson("$adminPath/members",['user_id'=>$second->id,'role'=>'co_owner'])->assertOk();
        $this->postJson("$adminPath/members",['user_id'=>$second->id,'role'=>'co_owner'])->assertOk();
        Crm::table('memberships')->where('apartment_id',$a)->where('user_id',$first->id)->update(['valid_until'=>now()->subMinute()]);
        $this->getJson($adminPath)->assertJsonPath('data.role_slots.tenant_representative',1);
        $this->postJson("$path/phone-invitations",['phone'=>'0911111114','role'=>'tenant_representative','valid_until'=>$until])->assertCreated();
    }

    public function test_phone_request_requires_owner_approval_and_is_bound_to_one_profile(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();
        $a = $this->apartment('PHONE-1');
        $b = $this->apartment('PHONE-2');
        config(['minicrm.glpi_enabled'=>true]);
        \Illuminate\Support\Facades\Http::fake();
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $coOwner = User::factory()->create();
        $guest = User::factory()->create();
        $stranger = User::factory()->create();
        $this->member($a,$owner,'owner');
        $this->member($a,$coOwner,'co_owner');
        $this->member($b,$otherOwner,'owner');
        $this->asResident($owner);
        $path = self::API."/apartments/$a/phone-invitations";
        $data = ['phone'=>'0912345678','name'=>'Guest','relationship'=>'child'];
        foreach (['owner','visitor'] as $role) {
            $this->postJson($path,$data+['role'=>$role])->assertUnprocessable()->assertJsonPath('message','member_role_not_allowed');
        }
        $row = $this->postJson($path,$data+['role'=>'resident'])->assertCreated()->assertJsonPath('data.status','offline')->assertJsonMissingPath('data.token')->json('data.id');
        $this->getJson(self::API."/apartments/$a")->assertJsonPath('data.household_members.0.invitation_status','waiting_phone');
        $this->asResident($otherOwner);
        $this->postJson(self::API."/apartments/$b/phone-invitations",$data)->assertConflict();
        $otherRow = $this->postJson(self::API."/apartments/$b/phone-invitations",array_replace($data,['phone'=>'0900000000']))->assertCreated()->json('data.id');
        $request = self::API.'/invitations/phone-request';
        $legacy = self::API.'/invitations/phone-claim';
        $input = ['phone'=>'84912345678'];
        $this->asResident($guest);
        $this->postJson($request,['phone'=>'0912345679'])->assertConflict();
        $this->postJson($legacy,$input+['household_member_id'=>$otherRow])->assertConflict();
        $id = $this->postJson($request,$input)->assertStatus(202)->assertJsonPath('data.status','pending')->assertJsonMissingPath('data.apartment_id')->json('data.id');
        $this->postJson($request,$input)->assertStatus(202)->assertJsonPath('data.id',$id);
        $this->postJson($legacy,$input+['household_member_id'=>$row])->assertStatus(202)->assertJsonPath('data.id',$id);
        $this->assertDatabaseMissing('minicrm_memberships',['user_id'=>$guest->id]);
        $this->getJson(self::API.'/invitations/incoming')->assertJsonCount(0,'data');
        $this->postJson(self::API."/invitations/$id/accept")->assertNotFound();
        $this->getJson(self::API.'/invitations/my-phone-requests')->assertJsonPath('data.0.status','pending');
        $this->asResident($stranger);
        $this->postJson($request,$input)->assertConflict()->assertJsonPath('message','phone_request_unavailable');
        $this->getJson(self::API.'/invitations/my-phone-requests')->assertJsonCount(0,'data');
        $decide = self::API."/apartments/$a/phone-requests/$id";
        $this->asResident($otherOwner);
        $this->postJson(self::API."/apartments/$b/phone-requests/$id",['decision'=>'approve'])->assertNotFound();
        $this->asResident($coOwner);
        $this->postJson($decide,['decision'=>'approve'])->assertForbidden();
        $this->getJson(self::API."/apartments/$a/phone-requests")->assertForbidden();
        $this->asResident($owner);
        $this->getJson(self::API."/apartments/$a/phone-requests")->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$id)->assertJsonPath('data.0.household_member_id',$row);
        $this->getJson(self::API."/apartments/$a")->assertJsonPath('data.household_members.0.invitation_status','waiting_approval');
        $this->postJson($decide,['decision'=>'approve'])->assertCreated()->assertJsonPath('data.role','resident')->assertJsonPath('data.user_id',$guest->id)->assertJsonPath('data.added_by',$owner->id);
        $this->postJson($decide,['decision'=>'approve'])->assertConflict();
        $this->assertDatabaseHas('minicrm_household_members',['id'=>$row,'status'=>'linked','phone_lookup_hash'=>null]);
        $this->asResident($guest);
        $this->getJson(self::API.'/invitations/my-phone-requests')->assertJsonPath('data.0.status','accepted');
        $this->assertDatabaseMissing('minicrm_memberships',['apartment_id'=>$b,'user_id'=>$guest->id]);
        $this->asResident($stranger);
        $this->postJson($request,$input)->assertConflict();
        $this->assertDatabaseMissing('minicrm_memberships',['user_id'=>$stranger->id]);
        $this->assertDatabaseHas('minicrm_audit_logs',['action'=>'phone_request.created','entity_id'=>$id]);
        $this->assertDatabaseHas('minicrm_audit_logs',['action'=>'phone_request.approved','entity_id'=>$id]);
        $this->assertDatabaseHas('minicrm_audit_logs',['action'=>'phone_request.denied','entity_id'=>$id]);
        $this->assertDatabaseMissing('minicrm_service_requests',['reference'=>'household:'.$row]);
        $this->assertSame(0,\App\MiniCrm\Services\ServiceRequests::sync());
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_rejected_phone_request_can_be_retried_by_correct_account(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();
        $a = $this->apartment('PHONE-RETRY');
        $owner = User::factory()->create();
        $wrong = User::factory()->create();
        $correct = User::factory()->create();
        $this->member($a,$owner,'owner');
        $this->asResident($owner);
        $this->postJson(self::API."/apartments/$a/phone-invitations",['phone'=>'0912345678','name'=>'Guest','relationship'=>'child'])->assertCreated();
        $this->asResident($wrong);
        $id = $this->postJson(self::API.'/invitations/phone-request',['phone'=>'0912345678'])->assertStatus(202)->json('data.id');
        $this->asResident($owner);
        $this->postJson(self::API."/apartments/$a/phone-requests/$id",['decision'=>'reject'])->assertOk();
        $this->getJson(self::API."/apartments/$a")->assertJsonPath('data.household_members.0.invitation_status','revoked');
        $this->asResident($correct);
        $newId = $this->postJson(self::API.'/invitations/phone-request',['phone'=>'0912345678'])->assertStatus(202)->json('data.id');
        $this->assertNotSame($id,$newId);
        $this->assertDatabaseMissing('minicrm_memberships',['user_id'=>$correct->id]);
    }

    public function test_phone_request_cannot_disambiguate_using_public_apartment_codes(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();
        $a=$this->apartment('PHONE-LEFT');$b=$this->apartment('PHONE-RIGHT');
        $owner=User::factory()->create();$guest=User::factory()->create();
        $this->member($a,$owner,'owner');$this->member($b,$owner,'owner');
        $this->asResident($owner);
        $first=$this->postJson(self::API."/apartments/$a/phone-invitations",['phone'=>'0912345678'])->assertCreated()->json('data.id');
        $second=$this->postJson(self::API."/apartments/$b/phone-invitations",['phone'=>'0912345678'])->assertCreated()->json('data.id');
        // A legacy local-format hash is equivalent to its international-format hash.
        DB::table('minicrm_household_members')->where('id',$second)->update(['phone_lookup_hash'=>hash_hmac('sha256','0912345678',(string)config('app.key'))]);
        $this->asResident($guest);$path=self::API.'/invitations/phone-request';
        $this->postJson($path,['phone'=>'0912345678'])->assertConflict()->assertJsonPath('message','phone_request_unavailable');
        $this->postJson($path,['phone'=>'0912345678','apartment_code'=>'WRONG'])->assertConflict()->assertJsonPath('message','phone_request_unavailable');
        $this->postJson($path,['phone'=>'84912345678','apartment_code'=>'phone-right'])->assertConflict()->assertJsonPath('message','phone_request_unavailable')->assertJsonMissingPath('data.apartment_id');
        $this->assertDatabaseMissing('minicrm_invitations',['target_user_id'=>$guest->id]);
        $this->assertDatabaseMissing('minicrm_memberships',['user_id'=>$guest->id]);
        DB::table('minicrm_household_members')->where('id',$first)->update(['invitation_expires_at'=>now()->subMinute()]);
        $id=$this->postJson($path,['phone'=>'0912345678'])->assertStatus(202)->json('data.id');
        $this->assertDatabaseHas('minicrm_invitations',['id'=>$id,'apartment_id'=>$b,'household_member_id'=>$second,'target_user_id'=>$guest->id,'requires_owner_approval'=>true]);
    }

    public function test_admin_reissues_phone_offer_in_place_without_exposing_hash_or_granting_membership(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();$a=$this->apartment('PHONE-REISSUE');
        $owner=User::factory()->create();$guest=User::factory()->create();$this->member($a,$owner,'owner');
        $this->asResident($owner);
        $household=$this->postJson(self::API."/apartments/$a/phone-invitations",['phone'=>'0912345678'])->assertCreated()->json('data.id');
        $this->asResident($guest);$request=self::API.'/invitations/phone-request';
        $old=$this->postJson($request,['phone'=>'0912345678'])->assertStatus(202)->json('data.id');
        DB::table('minicrm_household_members')->where('id',$household)->update(['phone_lookup_hash'=>str_repeat('a',64)]);
        $this->postJson($request,['phone'=>'0912345678'])->assertConflict();
        $this->actingAs(BackendAdmin::findOrFail(1),'backend_admin');$path=self::ADMIN."/apartments/$a/household-members/$household";
        $data=['name'=>'Invitation','relationship'=>'tenant','phone'=>'0912345678','phone_confirmation'=>'0912345678'];
        $this->patchJson($path,array_replace($data,['phone_confirmation'=>'0900000000']))->assertUnprocessable();
        $this->patchJson($path,$data)->assertOk()->assertJsonPath('data.id',$household)->assertJsonMissingPath('data.phone_lookup_hash')->assertJsonMissingPath('data.phone');
        $this->assertDatabaseCount('minicrm_household_members',1);
        $this->assertNotNull(DB::table('minicrm_invitations')->where('id',$old)->value('revoked_at'));
        $this->asResident($guest);
        $new=$this->postJson($request,['phone'=>'0912345678'])->assertStatus(202)->json('data.id');
        $this->assertNotSame($old,$new);
        $this->assertDatabaseMissing('minicrm_memberships',['user_id'=>$guest->id]);
    }

    public function test_phone_confirmation_and_unregistered_number_creates_offline_profile(): void
    {
        // Isolate validation cases from the shared per-minute invitation limit.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin();
        $a = $this->apartment('PHONE-OFFLINE');
        $owner = User::factory()->create();
        $this->member($a,$owner,'owner');
        $this->asResident($owner);
        $path = self::API."/apartments/$a/phone-invitations";
        $data = ['name'=>'Offline child','relationship'=>'child','phone'=>'0912345678'];
        foreach (['1234567890','09123456789','849123456789','+84912345678','09x2345678','09123456'] as $bad) {
            $this->postJson($path,array_replace($data,['phone'=>$bad,'phone_confirmation'=>$bad]))->assertUnprocessable();
        }
        $this->postJson($path,array_replace($data,['phone_confirmation'=>'0912345679']))->assertUnprocessable()->assertJsonPath('message','phone_confirmation_mismatch');
        $this->assertDatabaseCount('minicrm_household_members',0);
        $id = $this->postJson($path,$data)->assertCreated()->assertJsonPath('data.status','offline')->assertJsonMissingPath('data.phone_lookup_hash')->json('data.id');
        $hash = hash_hmac('sha256','84912345678',(string)config('app.key'));
        $this->assertDatabaseHas('minicrm_household_members',['id'=>$id,'name'=>'Offline child','phone_lookup_hash'=>$hash,'added_by'=>$owner->id]);
        $this->postJson($path,array_replace($data,['phone'=>'84912345678','phone_confirmation'=>'84912345678']))->assertConflict()->assertJsonPath('message','phone_profile_exists');
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.member_count',2)->assertJsonMissingPath('data.household_members.0.phone_lookup_hash');
        $this->getJson(self::ADMIN."/apartments/$a")->assertOk()->assertJsonMissingPath('data.household_members.0.phone_lookup_hash');
        $log = Crm::table('audit_logs')->where('action','household.saved')->where('entity_id',$id)->first();
        $this->assertStringNotContainsString($hash,$log->context);
        $this->assertStringNotContainsString('0912345678',$log->context);
        $this->deleteJson(self::API."/apartments/$a/household-members/$id")->assertOk();
        $this->assertDatabaseHas('minicrm_household_members',['id'=>$id,'status'=>'revoked','phone_lookup_hash'=>null]);
    }

    public function test_three_managers_add_members_tenant_scope_and_classification_audit(): void
    {
        $this->admin();
        $a = $this->apartment('AUDIT-MEMBERS',2,false);
        $owner = User::factory()->create(['name'=>'Primary owner']);
        $co = User::factory()->create(['name'=>'Co owner']);
        $tenant = User::factory()->create(['name'=>'Tenant']);
        $guest = User::factory()->create(['name'=>'Guest']);
        $ownerMembership = $this->member($a,$owner,'owner');
        $this->member($a,$co,'co_owner');
        $tenantId = $this->member($a,$tenant,'tenant_representative',now()->addDay()->toISOString());
        $this->patchJson(self::ADMIN."/apartments/$a/activation",['is_active'=>true])->assertOk();
        $path = self::API."/apartments/$a";
        $this->asResident($tenant);
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_manage_members',true)->assertJsonPath('data.can_manage_cards',true)->assertJsonCount(1,'data.members')->assertJsonPath('data.hidden_role_counts.owner',1)->assertJsonPath('data.hidden_role_counts.co_owner',1)->assertJsonMissing(['name'=>'Primary owner'])->assertJsonMissing(['name'=>'Co owner']);
        $this->postJson("$path/cards",['membership_id'=>$ownerMembership,'type'=>'resident'])->assertForbidden();
        foreach (['owner','co_owner','tenant_representative','visitor'] as $role) {
            $this->postJson("$path/invitations",['role'=>$role])->assertUnprocessable();
            $this->postJson("$path/household-members",['name'=>'Invalid role','relationship'=>'tenant','role'=>$role])->assertUnprocessable();
        }
        $this->assertDatabaseMissing('minicrm_household_members',['name'=>'Invalid role']);
        $ownToken = $this->postJson("$path/invitations",[])->assertCreated()->json('data.token');
        $tenantGuest = User::factory()->create();
        $this->asResident($tenantGuest);
        $this->postJson(self::API.'/invitations/accept',['token'=>$ownToken,'role'=>'co_owner'])->assertUnprocessable();
        $ownMember = $this->postJson(self::API.'/invitations/accept',['token'=>$ownToken])->assertCreated()->assertJsonPath('data.role','resident')->json('data.id');
        $this->asResident($tenant);
        $this->deleteJson("$path/members/$ownMember")->assertOk();
        $local = $this->postJson("$path/household-members",['name'=>'Child of tenant','relationship'=>'child'])->assertCreated()->json('data.id');
        $this->deleteJson("$path/household-members/$local")->assertOk();
        $this->getJson("$path/invitations")->assertOk();
        $this->asResident($co);
        $child = $this->postJson("$path/household-members",['name'=>'Child','relationship'=>'child'])->assertCreated()->json('data.id');
        $token = $this->postJson("$path/invitations",['household_member_id'=>$child])->assertCreated()->json('data.token');
        $this->asResident($tenant);
        $this->postJson("$path/invitations",['household_member_id'=>$child])->assertForbidden();
        $this->deleteJson("$path/household-members/$child")->assertForbidden();
        $this->asResident($guest);
        $membership = $this->postJson(self::API.'/invitations/accept',['token'=>$token])->assertCreated()->json('data.id');
        $this->asResident($tenant);
        $this->deleteJson("$path/members/$membership")->assertForbidden();
        $this->patchJson(self::ADMIN."/apartments/$a/members/$tenantId",['role'=>'resident','valid_until'=>null])->assertOk();
        $log = Crm::table('audit_logs')->where('action','membership.updated')->where('entity_id',$tenantId)->first();
        $c = json_decode($log->context,true);
        $this->assertSame('admin:1',$log->actor);
        $this->assertSame('crm@example.test',$c['actor_name']);
        $this->assertSame('tenant_representative',$c['before']['role']);
        $this->assertSame('resident',$c['after']['role']);
        $this->assertSame($tenant->id,$c['user_id']);
        $this->assertSame('AUDIT-MEMBERS',$c['apartment_code']);
        $inviteLog = Crm::table('audit_logs')->where('action','invitation.accepted')->where('entity_id',$membership)->first();
        $c = json_decode($inviteLog->context,true);
        $this->assertSame('user:'.$guest->id,$inviteLog->actor);
        $this->assertSame($co->id,$c['inviter_id']);
        $this->assertSame('Co owner',$c['inviter_name']);
        $this->assertSame('co_owner',$c['inviter_role']);
        $this->assertNull($c['before']);
        $this->assertSame('resident',$c['after']['role']);
        $this->getJson(self::ADMIN.'/audit-logs?category=classification&user_id='.$tenant->id.'&apartment_id='.$a.'&actor=crm@example.test')->assertOk()->assertJsonPath('data.0.action','membership.updated');
        $this->asResident($owner);
        $this->deleteJson("$path/members/$membership")->assertOk();
        $c = json_decode(Crm::table('audit_logs')->where('action','membership.checked_out')->where('entity_id',$membership)->value('context'),true);
        $this->assertSame('owner',$c['actor_apartment_role']);
        $this->assertSame('revoked',$c['after']['status']);
    }

    public function test_cards_for_household_member_are_searchable_and_follow_zalo_link_or_checkout(): void
    {
        $this->admin();
        $a = $this->apartment('CARD-HOUSEHOLD',2,false);
        $b = $this->apartment('CARD-OTHER',2,false);
        $owner = User::factory()->create(); $resident = User::factory()->create(); $childUser = User::factory()->create();
        $ownerId = $this->member($a,$owner,'owner'); $this->member($b,$owner,'owner'); $residentId = $this->member($a,$resident);
        $this->patchJson(self::ADMIN."/apartments/$a/activation",['is_active'=>true])->assertOk();
        $this->patchJson(self::ADMIN."/apartments/$b/activation",['is_active'=>true])->assertOk();
        $child = $this->postJson(self::ADMIN."/apartments/$a/household-members",['name'=>'Child Card','relationship'=>'child'])->assertCreated()->json('data.id');
        $other = $this->postJson(self::ADMIN."/apartments/$a/household-members",['name'=>'Other Card','relationship'=>'parent'])->assertCreated()->json('data.id');
        $this->asResident($owner);
        $path = self::API."/apartments/$a";
        $this->postJson("$path/cards",['type'=>'resident'])->assertUnprocessable();
        $this->postJson("$path/cards",['type'=>'resident','membership_id'=>$ownerId,'household_member_id'=>$child])->assertUnprocessable();
        $this->postJson(self::API."/apartments/$b/cards",['type'=>'resident','household_member_id'=>$child])->assertNotFound();
        $card = $this->postJson("$path/cards",['type'=>'resident','motorcycle_integrated'=>true,'motorcycle_type'=>'Scooter','plate'=>'51A-12345','household_member_id'=>$child])->assertCreated()->json('data.id');
        $otherCard = $this->postJson(self::ADMIN."/apartments/$a/cards",['type'=>'resident','household_member_id'=>$other])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card",['status'=>'active','code'=>'CHILD-VEHICLE'])->assertOk()->assertJsonPath('data.user_name','Child Card')->assertJsonPath('data.effective_status','active');
        $this->getJson(self::ADMIN.'/cards?search=Child%20Card&status=active')->assertOk()->assertJsonPath('data.0.id',$card)->assertJsonPath('total',1);
        $this->getJson(self::ADMIN.'/cards?search=51A-12345')->assertOk()->assertJsonPath('total',1);
        $this->getJson("$path")->assertOk()->assertJsonCount(2,'data.cards');
        $this->asResident($resident);
        $this->postJson("$path/cards",['type'=>'resident','household_member_id'=>$child])->assertForbidden();
        $this->getJson("$path")->assertOk()->assertJsonCount(0,'data.cards');
        $this->postJson(self::API."/cards/$card/report-lost")->assertForbidden();
        $this->asResident($owner);
        $token = $this->postJson("$path/invitations",['household_member_id'=>$child])->assertCreated()->json('data.token');
        $this->asResident($childUser);
        $linked = $this->postJson(self::API.'/invitations/accept',['token'=>$token])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('minicrm_cards',['id'=>$card,'membership_id'=>$linked,'household_member_id'=>null,'code'=>'CHILD-VEHICLE']);
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.0.id',$card);
        $this->asResident($owner);
        $this->deleteJson("$path/household-members/$other")->assertOk();
        $this->assertDatabaseMissing('minicrm_cards',['id'=>$otherCard]);
        $this->getJson(self::ADMIN."/apartments/$a/checkout-history?search=Other%20Card")->assertOk()->assertJsonPath('data.0.cards.0.id',$otherCard);
    }

    public function test_manager_adds_and_links_household_member_at_full_capacity(): void
    {
        $this->admin();
        $a = $this->apartment('LINK-HOUSE', 2, false);
        $b = $this->apartment('OTHER-HOUSE', 2, false);
        $owner = User::factory()->create(); $guest = User::factory()->create(); $outsider = User::factory()->create();
        $this->member($a, $owner, 'owner'); $this->member($b, $outsider, 'owner');
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active'=>true])->assertOk();
        $this->patchJson(self::ADMIN."/apartments/$b/activation", ['is_active'=>true])->assertOk();
        $path = self::API."/apartments/$a";
        $this->asResident($guest);
        $this->postJson("$path/household-members", ['name'=>'Child','relationship'=>'child'])->assertForbidden();
        $this->asResident($owner);
        $this->postJson("$path/household-members", ['name'=>'Child','relationship'=>'owner'])->assertUnprocessable();
        $child = $this->postJson("$path/household-members", ['name'=>'Child','relationship'=>'child'])->assertCreated()->json('data.id');
        $first = $this->postJson("$path/invitations", ['household_member_id'=>$child])->assertCreated()->json('data.token');
        $this->getJson($path)->assertJsonPath('data.household_members.0.invitation_status','code_pending');
        foreach (range(1,5) as $i) $this->postJson("$path/household-members", ['name'=>'Relative '.$i,'relationship'=>'parent'])->assertCreated();
        $this->postJson("$path/household-members", ['name'=>'Overflow','relationship'=>'child'])->assertConflict();
        $this->postJson("$path/invitations", [])->assertConflict();
        $second = $this->postJson("$path/invitations", ['household_member_id'=>$child])->assertCreated()->json('data.token');
        $this->getJson("$path/invitations")->assertOk()->assertJsonPath('data.0.household_name','Child')->assertJsonMissingPath('data.0.token_hash');
        $this->postJson(self::API.'/invitations/accept', ['token'=>$second])->assertConflict();
        $this->asResident($outsider);
        $this->postJson(self::API."/apartments/$b/invitations", ['household_member_id'=>$child])->assertNotFound();
        $this->postJson("$path/invitations", ['household_member_id'=>$child])->assertForbidden();
        $this->asResident($guest);
        $this->postJson(self::API.'/invitations/accept', ['token'=>$first])->assertConflict();
        $membership = $this->postJson(self::API.'/invitations/accept', ['token'=>$second])->assertCreated()->assertJsonPath('data.role','resident')->assertJsonPath('data.relationship','child')->json('data.id');
        $this->getJson($path)->assertOk()->assertJsonPath('data.member_count',7)->assertJsonCount(2,'data.members')->assertJsonCount(5,'data.household_members');
        $this->assertDatabaseHas('minicrm_household_members',['id'=>$child,'status'=>'linked','linked_membership_id'=>$membership]);
        $this->assertDatabaseHas('minicrm_audit_logs',['action'=>'household.linked','entity_id'=>$child]);
        $this->postJson(self::API.'/invitations/accept', ['token'=>$second])->assertConflict();
        $this->asResident($owner);
        $this->postJson("$path/invitations", ['household_member_id'=>$child])->assertNotFound();
        $relative = Crm::householdMembers($a)->first()->id;
        $expired = $this->postJson("$path/invitations", ['household_member_id'=>$relative])->assertCreated()->json('data');
        Crm::table('invitations')->where('id', $expired['id'])->update(['expires_at'=>now()->subMinute()]);
        $this->assertSame('expired',collect($this->getJson($path)->json('data.household_members'))->firstWhere('id',$relative)['invitation_status']);
        $this->asResident($outsider);
        $this->postJson(self::API.'/invitations/accept', ['token'=>$expired['token']])->assertConflict();
        $this->asResident($owner);
        $cancelled = $this->postJson("$path/invitations", ['household_member_id'=>$relative])->assertCreated()->json('data.token');
        $this->deleteJson("$path/household-members/$relative")->assertOk();
        $this->assertDatabaseHas('minicrm_checkout_history',['source_kind'=>'household','source_id'=>$relative]);
        $this->asResident($outsider);
        $this->postJson(self::API.'/invitations/accept', ['token'=>$cancelled])->assertConflict();
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active'=>false])->assertOk();
        $this->asResident($owner);
        $this->postJson("$path/household-members", ['name'=>'Inactive','relationship'=>'child'])->assertForbidden();
    }

    public function test_ballot_types_anonymous_submission_and_publication(): void
    {
        $this->admin();
        $a = $this->apartment('A6-vote-1');
        $b = $this->apartment('A6-vote-2');
        $owner = User::factory()->create(); $co = User::factory()->create(); $resident = User::factory()->create();
        $this->member($a, $owner, 'owner'); $this->member($b, $owner, 'owner');
        $this->member($a, $co, 'co_owner'); $this->member($a, $resident);
        $agreement = $this->postJson(self::ADMIN.'/voting-sessions', ['title'=>'Agreement', 'type'=>'agreement'])->assertCreated()->assertJsonCount(2, 'data.options')->json('data');
        $election = $this->postJson(self::ADMIN.'/voting-sessions', ['title'=>'Election', 'type'=>'election', 'vote_unit'=>'apartment', 'options'=>[['label'=>'A'],['label'=>'B'],['label'=>'C']]])->assertCreated()->assertJsonCount(3, 'data.options')->json('data');
        $id = $agreement['id']; $eid = $election['id'];
        $vote = ['option_id'=>$agreement['options'][0]['id']];
        $aptVote = ['option_id'=>$election['options'][0]['id'], 'apartment_id'=>$a];
        $this->asResident($resident);
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonCount(2, 'data')->assertJsonCount(0, 'data.0.units')->assertJsonMissingPath('data.0.results');
        $this->postJson(self::API."/voting-sessions/$eid/ballots", $aptVote)->assertForbidden();
        $this->postJson(self::API."/voting-sessions/$id/ballots", ['option_id'=>$election['options'][0]['id']])->assertUnprocessable();
        $this->postJson(self::API."/voting-sessions/$id/ballots", $vote)->assertCreated();
        $this->postJson(self::API."/voting-sessions/$id/ballots", $vote)->assertConflict();
        $this->asResident($owner);
        $this->postJson(self::API."/voting-sessions/$id/ballots", $vote)->assertCreated();
        $this->postJson(self::API."/voting-sessions/$id/ballots", $vote)->assertConflict();
        $this->postJson(self::API."/voting-sessions/$eid/ballots", $aptVote)->assertCreated();
        $this->postJson(self::API."/voting-sessions/$eid/ballots", ['option_id'=>$election['options'][1]['id'], 'apartment_id'=>$b])->assertCreated();
        $this->asResident($co);
        $this->postJson(self::API."/voting-sessions/$eid/ballots", $aptVote)->assertConflict();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonPath('data.0.units.0.has_voted', true)->assertJsonMissingPath('data.0.results');
        $this->getJson(self::ADMIN."/voting-sessions/$eid/results")->assertOk()->assertJsonPath('data.stats.eligible_count', 2)->assertJsonPath('data.stats.voted_count', 2)->assertJsonMissingPath('data.stats.options');
        $this->patchJson(self::ADMIN."/voting-sessions/$eid/publish")->assertConflict();
        $this->deleteJson(self::ADMIN."/voting-sessions/$eid")->assertConflict();
        $this->patchJson(self::ADMIN."/voting-sessions/$eid/close")->assertOk();
        $this->postJson(self::API."/voting-sessions/$eid/ballots", $aptVote)->assertConflict();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonMissingPath('data.0.results');
        $this->patchJson(self::ADMIN."/voting-sessions/$eid/publish")->assertOk();
        $this->getJson(self::API.'/voting-sessions')->assertOk()->assertJsonPath('data.0.results.options.0.votes', 1)->assertJsonPath('data.0.results.options.1.votes', 1)->assertJsonPath('data.0.results.options.2.votes', 0);
        $this->assertSame(2, Crm::table('voting_ballots')->where('session_id',$eid)->count());
        $this->assertSame(2, Crm::table('voting_participations')->where('session_id',$eid)->count());
        $this->assertArrayNotHasKey('voter_id', (array) Crm::table('voting_ballots')->first());
        $this->assertArrayNotHasKey('option_id', (array) Crm::table('voting_participations')->first());
        $this->patchJson(self::ADMIN.'/settings/activation', ['is_active'=>false])->assertOk();
        $this->postJson(self::API."/voting-sessions/$id/ballots", $vote)->assertForbidden();
    }

    public function test_owner_residency_migration_preserves_records_and_disables_invalid_apartments(): void
    {
        $this->admin();
        $a = $this->apartment('LEGACY-NO-OWNER');
        $b = $this->apartment('LEGACY-OWNER');
        $member = $this->member($a, User::factory()->create());
        $owner = $this->member($b, User::factory()->create(), 'owner');
        $migration = require app_path('MiniCrm/Migrations/2026_12_22_000007_add_owner_residency.php');
        $migration->down();
        $migration->up();
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$a,'is_active'=>false]);
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$b,'is_active'=>true]);
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$member,'is_residing'=>true,'status'=>'active']);
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$owner,'is_residing'=>true,'role'=>'owner']);
        $this->assertDatabaseHas('minicrm_audit_logs',['actor'=>'migration','entity_id'=>$a,'action'=>'apartment.activation']);
    }

    public function test_primary_owner_activation_residency_capacity_and_vote(): void
    {
        $this->admin();
        $a = $this->apartment('OWNER-RESIDENCY', 2, false);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $path = self::ADMIN."/apartments/$a";
        $this->patchJson("$path/activation", ['is_active'=>true])->assertConflict();
        $m = $this->postJson("$path/members", ['user_id'=>$owner->id,'role'=>'owner','is_residing'=>false])->assertOk()->json('data.id');
        $this->postJson("$path/members", ['user_id'=>$other->id,'role'=>'owner'])->assertConflict();
        $this->patchJson("$path/activation", ['is_active'=>true])->assertOk();
        $this->getJson("$path")->assertOk()->assertJsonPath('data.member_count',0)->assertJsonPath('data.owner_count',1);
        $this->asResident($owner);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.apartments.0.member_count',0)->assertJsonPath('data.apartments.0.can_manage_members',true);
        $this->postJson(self::API."/apartments/$a/invitations")->assertCreated();
        $vote = $this->postJson(self::ADMIN.'/voting-sessions',['title'=>'Owner vote','type'=>'agreement','vote_unit'=>'apartment'])->assertCreated()->json('data');
        $this->postJson(self::API."/voting-sessions/{$vote['id']}/ballots", ['option_id'=>$vote['options'][0]['id'],'apartment_id'=>$a])->assertCreated();
        foreach (range(1,7) as $i) $this->postJson("$path/household-members", ['name'=>'Member '.$i,'relationship'=>'child'])->assertCreated();
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.member_count',7)->assertJsonCount(1,'data.members')->assertJsonCount(7,'data.household_members');
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.capacity',7)->assertJsonPath('data.total_member_count',8)->assertJsonPath('data.total_member_capacity',8)->assertJsonPath('data.non_resident_owner_count',1);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.apartments.0.total_member_count',8)->assertJsonPath('data.apartments.0.total_member_capacity',8);
        $this->getJson(self::ADMIN."/apartments/$a")->assertOk()->assertJsonPath('data.total_member_count',8)->assertJsonPath('data.total_member_capacity',8);
        $this->getJson(self::ADMIN.'/apartments?search=OWNER-RESIDENCY')->assertOk()->assertJsonPath('data.0.member_count',7)->assertJsonPath('data.0.total_member_count',8)->assertJsonPath('data.0.total_member_capacity',8);
        $this->postJson("$path/household-members", ['name'=>'Overflow','relationship'=>'child'])->assertConflict();
        $this->patchJson("$path/members/$m", ['role'=>'owner','valid_until'=>null,'is_residing'=>true])->assertConflict();
        $this->patchJson("$path/members/$m", ['role'=>'resident','valid_until'=>null])->assertConflict();
        $this->deleteJson("$path/members/$m")->assertConflict();
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$m,'is_residing'=>false,'role'=>'owner']);
        $this->patchJson("$path/activation", ['is_active'=>false])->assertOk();
        $this->deleteJson("$path/members/$m")->assertOk();
        $this->patchJson("$path/activation", ['is_active'=>true])->assertConflict();
        $this->assertDatabaseCount('minicrm_voting_ballots',1);
    }

    public function test_ownerless_apartments_can_activate_with_explicit_bqt_or_shophouse_flags_without_fake_members(): void
    {
        $this->admin();
        $a=$this->apartment('BQT-MANAGED',2,false);
        $b=$this->apartment('SHOPHOUSE',2,false);
        $path=self::ADMIN."/apartments/$a";
        $shop=self::ADMIN."/apartments/$b";
        $this->patchJson("$path/activation",['is_active'=>true])->assertConflict();
        $this->patchJson("$path/management",['bqt_managed'=>true,'is_shophouse'=>false])->assertOk()->assertJsonPath('data.is_active',false);
        $this->patchJson("$shop/management",['bqt_managed'=>false,'is_shophouse'=>true])->assertOk();
        foreach([$path,$shop] as $url){
            $this->patchJson("$url/activation",['is_active'=>true])->assertOk();
            $this->getJson($url)->assertOk()->assertJsonPath('data.management_ready',true)->assertJsonPath('data.owner_ready',false)->assertJsonPath('data.owner_count',0)->assertJsonPath('data.member_count',0)->assertJsonCount(0,'data.members');
            $this->patchJson("$url/management",['bqt_managed'=>false,'is_shophouse'=>false])->assertConflict()->assertJsonPath('message','apartment_owner_required');
        }
        $this->assertDatabaseCount('minicrm_memberships',0);
        $this->assertDatabaseCount('minicrm_voting_eligibilities',0);
        $u=User::factory()->create();
        $this->asResident($u);
        $this->getJson(self::API."/apartments/$a")->assertForbidden();
        $this->member($a,$u,'owner');
        $this->getJson($path)->assertOk()->assertJsonPath('data.bqt_managed',false)->assertJsonPath('data.owner_ready',true)->assertJsonPath('data.is_active',true);
        $this->patchJson("$path/management",['bqt_managed'=>true,'is_shophouse'=>false])->assertConflict()->assertJsonPath('message','apartment_owner_exists');
        $this->member($b,$u,'owner');
        $this->getJson($shop)->assertOk()->assertJsonPath('data.is_shophouse',true)->assertJsonPath('data.owner_ready',true);
        $this->assertDatabaseHas('minicrm_audit_logs',['action'=>'apartment.management_updated','entity_id'=>$a]);
    }

    public function test_only_super_admin_can_set_apartment_management_exceptions(): void
    {
        $this->admin();
        $a=$this->apartment('BQT-SCOPE',2,false);
        $staff=User::factory()->create();
        $staff->forceFill(['bridge_subject'=>(string)\Illuminate\Support\Str::uuid()])->save();
        ExternalIdentity::forceCreate(['user_id'=>$staff->id,'provider'=>'zalo','app_scope'=>'miniapp','external_subject'=>'management-staff']);
        $this->putJson(self::ADMIN.'/users/'.$staff->id.'/staff',['roles'=>['bql','bqt']])->assertOk();
        config(['auth.backend_admin.enabled'=>false]);
        $this->actingAs($staff,'web')->withSession(['bridge.live_zalo_user'=>$staff->bridge_subject]);
        $this->patchJson(self::ADMIN."/apartments/$a/management",['bqt_managed'=>true,'is_shophouse'=>true])->assertForbidden();
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$a,'bqt_managed'=>false,'is_shophouse'=>false]);
    }

    public function test_owner_can_become_tenant_with_atomic_replacement_in_active_apartment(): void
    {
        $this->admin();
        $a = $this->apartment('TRANSFER-OWNER', 2, false);
        $owner = User::factory()->create(); $replacement = User::factory()->create(); $other = User::factory()->create();
        $path = self::ADMIN."/apartments/$a";
        $m = $this->postJson("$path/members", ['user_id'=>$owner->id,'role'=>'owner','relationship'=>'self','is_residing'=>false])->assertOk()->json('data.id');
        $replacementId = $this->member($a, $replacement, 'co_owner');
        foreach (range(1,6) as $i) $this->postJson("$path/household-members", ['name'=>'Relative '.$i,'relationship'=>'child'])->assertCreated();
        $this->patchJson("$path/activation", ['is_active'=>true])->assertOk();
        $changes = ['role'=>'tenant_representative','relationship'=>'tenant','valid_until'=>now()->addMonth()->toISOString()];
        $this->patchJson("$path/members/$m", $changes)->assertConflict();
        $this->patchJson("$path/members/$m", $changes + ['replacement_owner_user_id'=>$owner->id,'replacement_owner_is_residing'=>false])->assertUnprocessable();
        $this->patchJson("$path/members/$m", $changes + ['replacement_owner_user_id'=>$replacement->id,'replacement_owner_is_residing'=>true])->assertConflict();
        // Both writes rolled back when moving the old non-resident owner into a full apartment.
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$m,'role'=>'owner','is_residing'=>false]);
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$replacementId,'role'=>'co_owner']);
        $this->assertDatabaseMissing('minicrm_audit_logs',['entity_id'=>$a,'action'=>'apartment.owner_transferred']);
        $this->patchJson("$path/members/$m", $changes + ['replacement_owner_user_id'=>$replacement->id,'replacement_owner_is_residing'=>false])->assertOk()->assertJsonPath('data.role','tenant_representative')->assertJsonPath('data.relationship','tenant');
        $this->assertDatabaseHas('minicrm_memberships',['id'=>$replacementId,'role'=>'owner','is_residing'=>false,'relationship'=>'self','valid_until'=>null]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.is_active',true)->assertJsonPath('data.owner_count',1)->assertJsonPath('data.owner_ready',true)->assertJsonPath('data.member_count',7)->assertJsonPath('data.total_member_count',8);
        $this->assertDatabaseHas('minicrm_audit_logs',['entity_id'=>$a,'action'=>'apartment.owner_transferred']);
        // Do not allow transfer parameters when editing an ordinary member.
        $this->patchJson("$path/members/$m", $changes + ['replacement_owner_user_id'=>$other->id,'replacement_owner_is_residing'=>false])->assertUnprocessable();
    }

    public function test_owner_transfer_can_select_account_not_yet_linked_to_apartment(): void
    {
        $this->admin();
        $a = $this->apartment('TRANSFER-NEW', 2, false);
        $owner = User::factory()->create(); $replacement = User::factory()->create();
        $path = self::ADMIN."/apartments/$a";
        $m = $this->member($a, $owner, 'owner');
        $this->patchJson("$path/activation", ['is_active'=>true])->assertOk();
        $changes = ['role'=>'tenant_representative','relationship'=>'tenant','valid_until'=>now()->addMonth()->toISOString(),'replacement_owner_user_id'=>$replacement->id,'replacement_owner_is_residing'=>false];
        $this->patchJson("$path/members/$m", $changes)->assertOk();
        $this->assertDatabaseHas('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$replacement->id,'role'=>'owner','relationship'=>'self','is_residing'=>false]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.is_active',true)->assertJsonPath('data.owner_ready',true)->assertJsonPath('data.member_count',1)->assertJsonPath('data.total_member_count',2);
    }

    public function test_three_bedroom_total_capacity_changes_with_owner_residency(): void
    {
        $this->admin();
        $a = $this->apartment('OWNER-3PN', 3, false);
        $owner = User::factory()->create();
        $path = self::ADMIN."/apartments/$a";
        $m = $this->postJson("$path/members", ['user_id'=>$owner->id,'role'=>'owner'])->assertOk()->json('data.id');
        $this->patchJson("$path/activation", ['is_active'=>true])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('data.member_count',1)->assertJsonPath('data.total_member_count',1)->assertJsonPath('data.total_member_capacity',10);
        $this->patchJson("$path/members/$m", ['role'=>'owner','valid_until'=>null,'is_residing'=>false])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('data.member_count',0)->assertJsonPath('data.total_member_count',1)->assertJsonPath('data.total_member_capacity',11);
        foreach (range(1,10) as $i) $this->postJson("$path/household-members", ['name'=>'Member '.$i,'relationship'=>'child'])->assertCreated();
        $this->getJson($path)->assertOk()->assertJsonPath('data.member_count',10)->assertJsonPath('data.total_member_count',11)->assertJsonPath('data.total_member_capacity',11);
        $this->postJson("$path/household-members", ['name'=>'Overflow','relationship'=>'child'])->assertConflict();
        $this->patchJson("$path/members/$m", ['role'=>'owner','valid_until'=>null,'is_residing'=>true])->assertConflict();
    }

    public function test_face_upload_review_privacy_and_self_unlink(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->admin(); $a=$this->apartment('FACE'); $b=$this->apartment('FACE2');
        $u=User::factory()->create(); $owner=User::factory()->create();
        $this->member($a,$owner,'owner'); $m=$this->member($a,$u); $this->member($b,$u,'owner');
        $card=$this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$m,'type'=>'resident'])->assertCreated()->json('data.id');
        $this->asResident($u);
        $photo=\Illuminate\Http\UploadedFile::fake()->createWithContent('face.png',base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2j0AAAAASUVORK5CYII='));
        $this->post(self::API."/cards/$card/face",['photo'=>$photo,'consent'=>'1'],['Accept'=>'application/json'])->assertOk()->assertJsonPath('data.face_status','pending');
        $face=Crm::table('card_faces')->where('card_id',$card)->first();
        $this->assertNotEmpty($face->image_encrypted);
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.cards.0.has_face_image',true)->assertJsonMissingPath('data.cards.0.image_encrypted');
        $this->getJson(self::ADMIN.'/cards?face_status=pending')->assertOk()->assertJsonPath('data.0.id',$card)->assertJsonPath('data.0.face_status','pending')->assertJsonMissingPath('data.0.image_encrypted');
        $image=$this->get(self::ADMIN."/cards/$card/face/image?revision=".$face->revision)->assertOk()->assertHeader('Content-Type','image/png');
        $this->assertStringContainsString('no-store',$image->headers->get('Cache-Control'));
        $this->patchJson(self::ADMIN."/cards/$card/face",['revision'=>$face->revision,'decision'=>'rejected'])->assertOk()->assertJsonPath('data.face_status','rejected');
        $this->getJson(self::ADMIN.'/cards?face_status=rejected')->assertOk()->assertJsonPath('data.0.id',$card);
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.cards.0.face_status','rejected')->assertJsonMissingPath('data.cards.0.face_revision');
        $makePhoto=fn()=>\Illuminate\Http\UploadedFile::fake()->createWithContent('another.png',base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2j0AAAAASUVORK5CYII='));
        $this->post(self::ADMIN."/cards/$card/face",['photo'=>$makePhoto(),'revision'=>$face->revision],['Accept'=>'application/json'])->assertUnprocessable();
        $this->post(self::ADMIN."/cards/$card/face",['photo'=>$makePhoto(),'consent'=>'1'],['Accept'=>'application/json'])->assertConflict();
        $this->post(self::ADMIN."/cards/$card/face",['photo'=>$makePhoto(),'consent'=>'1','revision'=>$face->revision],['Accept'=>'application/json'])->assertOk()->assertJsonPath('data.face_status','pending');
        $newFace=Crm::table('card_faces')->where('card_id',$card)->first();
        $this->assertNotSame($face->revision,$newFace->revision);
        $this->getJson(self::ADMIN."/cards/$card/face/image?revision=".$face->revision)->assertConflict();
        $this->patchJson(self::ADMIN."/cards/$card/face",['revision'=>$face->revision,'decision'=>'approved'])->assertConflict();
        $this->post(self::ADMIN."/cards/$card/face",['photo'=>$makePhoto(),'consent'=>'1','revision'=>$face->revision],['Accept'=>'application/json'])->assertConflict();
        $this->get(self::ADMIN."/cards/$card/face/image?revision=".$newFace->revision)->assertOk();
        $this->patchJson(self::ADMIN."/cards/$card/face",['revision'=>$newFace->revision,'decision'=>'approved'])->assertOk()->assertJsonPath('data.face_status','approved');
        $this->getJson(self::ADMIN.'/cards?face_status=approved')->assertOk()->assertJsonPath('data.0.id',$card);
        $this->asResident($owner);
        $this->postJson(self::API."/apartments/$a/unlink",['reason'=>'Moved out','confirmed'=>true])->assertConflict();
        $this->asResident($u);
        $this->postJson(self::API."/apartments/$a/unlink",['reason'=>'Moved out','confirmed'=>false])->assertUnprocessable();
        $history=$this->postJson(self::API."/apartments/$a/unlink",['reason'=>'Moved out','confirmed'=>true])->assertOk()->json('data.history_id');
        $this->assertDatabaseMissing('minicrm_card_faces',['card_id'=>$card]);
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'unlink:'.$history,'kind'=>'member_unlink']);
        config(['minicrm.glpi_enabled'=>true,'minicrm.glpi_unlink_category_id'=>0,'minicrm.glpi_approver_id'=>11,'services.glpi.base_url'=>'https://glpi.example.test','services.glpi.user_token'=>'test-token']);
        $creates=0;
        \Illuminate\Support\Facades\Http::fake(function($req)use(&$creates){
            $endpoint=basename($req->url());
            if($endpoint==='Ticket'&&$req->method()==='POST'){
                $creates++;$this->assertSame(2,$req['input']['type']);$this->assertSame(77,$req['input']['itilcategories_id']);
                return \Illuminate\Support\Facades\Http::response(['id'=>501],201);
            }
            $this->assertNotSame('TicketValidation',$endpoint);
            if($req->method()==='PUT')$this->assertArrayNotHasKey('status',$req['input']);
            return match($endpoint){
                'initSession'=>\Illuminate\Support\Facades\Http::response(['session_token'=>'test-session']),
                'getFullSession'=>\Illuminate\Support\Facades\Http::response(['session'=>['glpiID'=>11]]),
                'killSession'=>\Illuminate\Support\Facades\Http::response([]),
                default=>\Illuminate\Support\Facades\Http::response([[$endpoint=>true]]),
            };
        });
        $this->assertSame(0,\App\MiniCrm\Services\ServiceRequests::sync('unlink:'.$history));
        $this->assertSame(0,$creates);
        config(['minicrm.glpi_unlink_category_id'=>77]);
        $this->assertSame(1,\App\MiniCrm\Services\ServiceRequests::sync('unlink:'.$history));
        $this->assertSame(0,\App\MiniCrm\Services\ServiceRequests::sync('unlink:'.$history));
        $this->assertSame(1,$creates);
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'unlink:'.$history,'ticket_id'=>501,'sync_status'=>'synced']);

        $this->getJson(self::API."/apartments/$a")->assertForbidden();
        $this->getJson(self::API."/apartments/$b")->assertOk();
    }

    private function parking(int $a,string $code): int
    {
        return $this->postJson(self::ADMIN.'/parking-spaces',['apartment_id'=>$a,'code'=>$code])->assertOk()->json('data.id');
    }

    public function test_standalone_motorcycle_cards_are_rejected_and_integrated_cards_share_quota(): void
    {
        $this->admin();
        $a=$this->apartment('MOTORCYCLE');
        $u=User::factory()->create(); $m=$this->member($a,$u,'owner');
        $this->asResident($u);
        $path=self::API."/apartments/$a/cards";
        $base=['membership_id'=>$m,'type'=>'motorcycle','plate'=>'59A-11223'];
        $this->postJson($path,$base)->assertUnprocessable();
        $this->postJson($path,$base+['motorcycle_type'=>'Honda Vision'])->assertUnprocessable();
        $bike=$this->postJson($path,array_replace($base,['type'=>'resident','motorcycle_integrated'=>true,'motorcycle_type'=>'Honda Vision']))->assertCreated()
            ->assertJsonPath('data.motorcycle_type','Honda Vision')->assertJsonPath('data.type','resident')->json('data.id');
        $this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$m,'type'=>'resident','motorcycle_integrated'=>true,'motorcycle_type'=>'Honda Air Blade','plate'=>'59A-11224'])->assertCreated()
            ->assertJsonPath('data.motorcycle_type','Honda Air Blade');
        for ($i=0;$i<2;$i++) $this->postJson($path,['membership_id'=>$m,'type'=>'resident'])->assertCreated();
        $this->postJson($path,array_replace($base,['type'=>'resident','motorcycle_integrated'=>true,'motorcycle_type'=>'Honda Vision']))->assertConflict();
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.card_quota.used',4);
        $this->assertDatabaseHas('minicrm_cards',['id'=>$bike,'type'=>'resident','motorcycle_integrated'=>true,'motorcycle_type'=>'Honda Vision','parking_space_id'=>null]);
    }

    public function test_card_quota_and_parking_spaces(): void
    {
        $this->admin();
        $a=$this->apartment('QUOTA');
        $b=$this->apartment('QUOTA3',3);
        $u=User::factory()->create(); $m=$this->member($a,$u); $mb=$this->member($b,$u);
        for($i=0;$i<4;$i++) $this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$m,'type'=>'resident','motorcycle_integrated'=>true,'motorcycle_type'=>'Scooter','plate'=>'51A-'.$i])->assertCreated();
        $this->postJson(self::ADMIN."/apartments/$a/cards",['membership_id'=>$m,'type'=>'resident'])->assertConflict();
        $this->getJson(self::ADMIN."/apartments/$a")->assertOk()->assertJsonPath('data.card_quota.used',4);
        for($i=0;$i<7;$i++) $this->postJson(self::ADMIN."/apartments/$b/cards",['membership_id'=>$mb,'type'=>'resident'])->assertCreated();
        $this->postJson(self::ADMIN."/apartments/$b/cards",['membership_id'=>$mb,'type'=>'resident'])->assertConflict();
        $space=$this->parking($a,'A5-102'); $other=$this->parking($b,'A5-103');
        $payload=['membership_id'=>$m,'type'=>'car','plate'=>'51A-12345'];
        $this->postJson(self::ADMIN."/apartments/$a/cards",$payload+['parking_space_id'=>$other])->assertUnprocessable();
        for($i=0;$i<2;$i++)$this->postJson(self::ADMIN."/apartments/$a/cards",$payload+['parking_space_id'=>$space])->assertCreated();
        $this->postJson(self::ADMIN."/apartments/$a/cards",$payload+['parking_space_id'=>$space])->assertConflict();
    }

    public function test_campaign_admin_page_and_save(): void
    {
        $this->admin();
        $this->get('/admin/campaigns?kind=popup')->assertOk()
            ->assertSee('Xem trước trên Mini App')->assertSee('campaign-popup-scroll', false)
            ->assertSee('campaign-popup-brand', false)->assertSee('campaign-popup-wordmark', false)
            ->assertSeeInOrder(['campaign-popup-brand', 'campaign-popup-scroll', 'campaign-popup-actions'], false)
            ->assertSee('campaign-display.css', false)->assertSee('data-limited-field', false)
            ->assertSee('maxlength="60" name="title"', false)->assertSee('maxlength="240"', false)
            ->assertDontSee('name="badge"', false);
        $this->get('/admin/campaigns?kind=banner')->assertOk()
            ->assertSee('banner-card campaign-preview-banner', false)->assertSee('data-preview-image', false)
            ->assertSee('community-banner.css', false)->assertSee('maxlength="40" name="title"', false)->assertSee('maxlength="70"', false)
            ->assertSee('maxlength="32" name="badge"', false)->assertSee('data-preview-badge', false)
            ->assertDontSee('data-limited-field', false);
        $this->post('/admin/campaigns',['kind'=>'popup','title'=>'Test campaign','target_type'=>'all','frequency'=>'once','max_views'=>1,'sort_order'=>0,'status'=>'draft','starts_at'=>'2027-01-01T08:00'])->assertRedirect();
        $id=DB::table('miniapp_campaigns')->where('title','Test campaign')->value('id');
        $this->assertNotEmpty($id);
        $this->get('/admin/campaigns?kind=popup&edit='.$id)->assertOk()->assertSee('Test campaign');
        $this->assertDatabaseCount('miniapp_campaign_impressions',0);
    }

    public function test_campaign_text_limits_are_enforced_by_kind(): void
    {
        $this->admin();
        foreach (['banner'=>[40,70], 'popup'=>[60,240]] as $kind=>[$titleMax,$bodyMax]) {
            $payload=['kind'=>$kind,'title'=>str_repeat('a',$titleMax),'body'=>str_repeat('b',$bodyMax),
                'target_type'=>'all','frequency'=>'once','max_views'=>1,'sort_order'=>0,'status'=>'draft'];
            $this->postJson('/admin/campaigns',array_replace($payload,['title'=>str_repeat('a',$titleMax+1)]))
                ->assertUnprocessable()->assertJsonValidationErrors('title');
            $this->postJson('/admin/campaigns',array_replace($payload,['body'=>str_repeat('b',$bodyMax+1)]))
                ->assertUnprocessable()->assertJsonValidationErrors('body');
            $this->post('/admin/campaigns',$payload)->assertRedirect();
            $this->assertDatabaseHas('miniapp_campaigns',['kind'=>$kind,'title'=>$payload['title'],'body'=>$payload['body']]);
        }
        $this->assertDatabaseCount('miniapp_campaigns',2);
    }

    public function test_campaign_once_per_account_and_targeting(): void
    {
        $this->admin();
        $u=User::factory()->create(); $other=User::factory()->create();
        $id=DB::table('miniapp_campaigns')->insertGetId(['kind'=>'popup','title'=>'Notice','target_type'=>'user','target_value'=>(string)$u->id,'status'=>'active','frequency'=>'once','sort_order'=>0,'max_views'=>1,'created_at'=>now(),'updated_at'=>now()]);
        $path='/api/v1/miniapp/campaigns/popup/claim';
        $this->asResident($other);
        $this->postJson($path,['session_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk()->assertJsonPath('data.popup',null);
        $this->asResident($u);
        $this->postJson($path,['session_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk()->assertJsonPath('data.popup.id',$id);
        $this->postJson($path,['session_key'=>(string)\Illuminate\Support\Str::uuid()])->assertOk()->assertJsonPath('data.popup',null);
        $this->assertDatabaseCount('miniapp_campaign_impressions',1);
    }

    public function test_campaign_banner_badge_can_be_edited_and_is_in_public_api(): void
    {
        $this->admin();
        $payload=['kind'=>'banner','title'=>'Test banner','target_type'=>'all','frequency'=>'once',
            'max_views'=>1,'sort_order'=>0,'status'=>'active'];
        $this->post('/admin/campaigns',$payload)->assertRedirect();
        $id=DB::table('miniapp_campaigns')->where('title','Test banner')->value('id');
        $this->assertNotEmpty($id);
        $this->assertDatabaseHas('miniapp_campaigns',['id'=>$id,'badge'=>null]);
        $this->get('/admin/campaigns?kind=banner&edit='.$id)->assertOk()->assertSee('Sự kiện cư dân');
        $this->postJson('/admin/campaigns/'.$id,$payload+['badge'=>str_repeat('đ',33)])
            ->assertUnprocessable()->assertJsonValidationErrors('badge');
        $this->post('/admin/campaigns/'.$id,$payload+['badge'=>'Thông báo BQL'])->assertRedirect();
        $this->assertDatabaseHas('miniapp_campaigns',['id'=>$id,'badge'=>'Thông báo BQL']);
        $this->get('/admin/campaigns?kind=banner&edit='.$id)->assertOk()->assertSee('Thông báo BQL');
        $this->post('/admin/campaigns/'.$id,$payload)->assertRedirect();
        $this->assertDatabaseHas('miniapp_campaigns',['id'=>$id,'badge'=>'Thông báo BQL']);
        $this->asResident(User::factory()->create());
        $this->getJson('/api/v1/miniapp/campaigns/banners')->assertOk()->assertJsonPath('data.items.0.badge','Thông báo BQL');
        DB::table('miniapp_campaigns')->where('id',$id)->update(['badge'=>null]);
        $this->getJson('/api/v1/miniapp/campaigns/banners')->assertOk()->assertJsonPath('data.items.0.badge','Sự kiện cư dân');
    }

    public function test_compact_campaign_payloads_load_images_separately_without_leaking_targets(): void
    {
        $this->admin();
        $u=User::factory()->create();$other=User::factory()->create();
        $base='/api/v1/miniapp/campaigns';
        $image=base64_encode('test-image-bytes');
        $row=['title'=>'Fast campaign','target_type'=>'user','target_value'=>(string)$u->id,'status'=>'active','frequency'=>'once','sort_order'=>0,'max_views'=>1,'image_mime'=>'image/png','image_base64'=>$image,'created_at'=>now(),'updated_at'=>now()];
        $banner=DB::table('miniapp_campaigns')->insertGetId($row+['kind'=>'banner']);
        $popup=DB::table('miniapp_campaigns')->insertGetId($row+['kind'=>'popup']);
        $this->asResident($other);
        $this->getJson($base.'/banners/summary')->assertOk()->assertJsonCount(0,'data.items');
        $this->getJson($base.'/images/'.$banner)->assertNotFound();
        $this->asResident($u);
        $this->getJson($base.'/banners/summary')->assertOk()->assertJsonPath('data.items.0.image',null)->assertJsonPath('data.items.0.image_ref',$banner);
        $this->getJson($base.'/banners')->assertOk()->assertJsonPath('data.items.0.image','data:image/png;base64,'.$image);
        $this->getJson($base.'/images/'.$banner)->assertOk()->assertJsonPath('data.image','data:image/png;base64,'.$image);
        $this->getJson($base.'/images/'.$popup)->assertNotFound();
        $this->postJson($base.'/popup/claim',['session_key'=>(string)\Illuminate\Support\Str::uuid(),'compact'=>true])->assertOk()->assertJsonPath('data.popup.image',null)->assertJsonPath('data.popup.image_ref',$popup);
        $this->getJson($base.'/images/'.$popup)->assertOk()->assertJsonPath('data.image','data:image/png;base64,'.$image);
        $this->asResident($other);
        $this->getJson($base.'/images/'.$popup)->assertNotFound();
        $this->assertDatabaseCount('miniapp_campaign_impressions',1);
    }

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
        // Legacy fixtures used by unrelated tests; the real activation endpoint is tested separately.
        if ($activate) Crm::table('apartments')->where('id', $id)->update(['is_active'=>true]);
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

    // Legacy active fixtures without a primary owner are used by approval tests.
    // Pre-link the applicant as a resident to model a BQL-assigned account.
    private function prelinkedFixture(int $apt, User $user): void
    {
        Crm::table('memberships')->insert(['apartment_id'=>$apt,'user_id'=>$user->id,'role'=>'resident','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
    }

    public function test_verification_apartments_are_scoped_and_post_rechecks_access(): void
    {
        $this->admin();
        $a = $this->apartment('SCOPE-A');
        $b = $this->apartment('SCOPE-B');
        $c = $this->apartment('SCOPE-C',2,false);
        $owner = User::factory()->create();
        $applicant = User::factory()->create();
        $other = User::factory()->create();
        $this->member($a,$owner,'owner');
        $this->member($b,$other,'owner');
        $m = $this->member($a,$applicant);
        $this->member($c,$applicant);
        $this->asResident($applicant);
        $this->getJson(self::API.'/verification-apartments')->assertOk()->assertExactJson(['data'=>[['id'=>$a,'code'=>'SCOPE-A','is_active'=>true,'verification_state'=>'available','assigned_role'=>null],['id'=>$c,'code'=>'SCOPE-C','is_active'=>false,'verification_state'=>'available','assigned_role'=>null]]]);
        $this->getJson(self::API.'/verification-apartments?apartment_id='.$a)->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$a);
        $this->getJson(self::API.'/verification-apartments?apartment_id='.$b)->assertOk()->assertExactJson(['data'=>[]]);
        foreach ([$b,999999] as $id) $this->postJson(self::API.'/verifications',['apartment_id'=>$id,'role'=>'owner'])->assertForbidden()->assertJsonPath('message','apartment_verification_not_allowed');
        $this->postJson(self::API.'/verifications',['apartment_code'=>'SCOPE-B','role'=>'owner'])->assertForbidden();
        $this->postJson(self::API.'/verifications',['apartment_id'=>$a,'role'=>'co_owner'])->assertCreated();
        $this->getJson(self::API.'/verification-apartments')->assertOk()->assertJsonPath('data.0.verification_state','pending');
        $this->postJson(self::API.'/verifications',['apartment_id'=>$a,'role'=>'co_owner'])->assertConflict()->assertJsonPath('message','verification_pending');
        Crm::table('memberships')->where('id',$m)->update(['status'=>'revoked']);
        $this->getJson(self::API.'/verification-apartments')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$c);
        $this->postJson(self::API.'/verifications',['apartment_id'=>$a,'role'=>'co_owner'])->assertForbidden();
        $this->asResident(User::factory()->create());
        $this->getJson(self::API.'/verification-apartments')->assertOk()->assertExactJson(['data'=>[]]);
        $this->assertSame(1,Crm::table('verifications')->count());
    }

    public function test_verification_progress_and_admin_activation_do_not_grant_access_early(): void
    {
        $this->admin();
        $a=$this->apartment('PENDING-ACTIVATION',2,false);
        Crm::table('apartments')->where('id',$a)->update(['bedrooms_defaulted'=>true]);
        $u=User::factory()->create();
        $membership=$this->member($a,$u,'owner');
        $this->asResident($u);
        $id=$this->postJson(self::API.'/verifications',['apartment_id'=>$a,'role'=>'owner','note'=>'Verify owner documents'])->assertCreated()->assertJsonPath('data.workflow_stage','submitted')->json('data.id');
        $this->getJson(self::ADMIN.'/tickets?reference=verification:'.$id)->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.workflow_stage','submitted')->assertJsonPath('data.0.note','Verify owner documents')->assertJsonPath('data.0.user_id',$u->id);
        $this->getJson(self::API.'/verifications?apartment_id='.$a)->assertOk()->assertJsonPath('data.0.id',$id);
        $this->getJson(self::API."/apartments/$a")->assertForbidden();
        $path=self::ADMIN."/verifications/$id";
        $this->patchJson($path.'/progress',['stage'=>'processing'])->assertConflict();
        $this->patchJson($path.'/progress',['stage'=>'received'])->assertOk()->assertJsonPath('data.status','pending')->assertJsonPath('data.workflow_stage','received');
        $this->patchJson($path.'/progress',['stage'=>'processing'])->assertOk()->assertJsonPath('data.status','pending')->assertJsonPath('data.workflow_stage','processing');
        $this->getJson(self::API."/apartments/$a")->assertForbidden();
        $this->patchJson($path,['status'=>'approved','decision_note'=>'Owner verified','confirmed_bedrooms'=>3])->assertOk()->assertJsonPath('data.link_status','linked');
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$a,'bedrooms'=>3,'bedrooms_defaulted'=>false,'is_active'=>true]);
        $this->getJson(self::ADMIN.'/tickets?stage=done&kind=verification&apartment_id='.$a)->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.reference','verification:'.$id)->assertJsonPath('data.0.decision_note','Owner verified');
        $this->getJson(self::API."/apartments/$a")->assertOk();
        $this->patchJson($path.'/progress',['stage'=>'received'])->assertConflict();
        $card=$this->postJson(self::API."/apartments/$a/cards",['membership_id'=>$membership,'type'=>'resident'])->assertCreated()->json('data.id');
        $this->getJson(self::ADMIN.'/tickets?kind=card_request&search=PENDING-ACTIVATION')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.reference','card:'.$card);
        $this->getJson(self::ADMIN.'/tickets/cards/'.$card)->assertOk()->assertJsonPath('data.id',$card);
        $cardPath=self::ADMIN."/cards/$card";
        $this->patchJson($cardPath.'/progress',['stage'=>'received'])->assertOk()->assertJsonPath('data.status','pending');
        $this->patchJson($cardPath.'/progress',['stage'=>'processing'])->assertOk()->assertJsonPath('data.workflow_stage','processing')->assertJsonPath('data.status','pending');
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.0.workflow_stage','processing');
        $this->patchJson($cardPath,['status'=>'active','code'=>'TEST-STAGE'])->assertOk()->assertJsonPath('data.status','active');
    }

    public function test_automatic_verification_uses_admin_assigned_role_without_a_role_input(): void
    {
        $this->admin();
        $a=$this->apartment('AUTO-ROLE',2,false);
        $u=User::factory()->create();
        $this->member($a,$u,'owner');
        $other=User::factory()->create();
        $this->member($a,$other,'resident');
        $this->asResident($other);
        $this->postJson(self::API.'/verifications',['apartment_id'=>$a])->assertForbidden()->assertJsonPath('message','verification_role_unassigned');
        $this->asResident($u);
        $this->getJson(self::API.'/verification-apartments?apartment_id='.$a)->assertOk()->assertJsonPath('data.0.assigned_role','owner');
        $this->postJson(self::API.'/verifications',['apartment_id'=>$a])->assertCreated()->assertJsonPath('data.role','owner');
    }

    public function test_inactive_verification_without_primary_owner_remains_blocked(): void
    {
        $this->admin();
        $a=$this->apartment('NO-OWNER-ACTIVATION',2,false);
        $u=User::factory()->create();
        $this->member($a,$u,'resident');
        $this->asResident($u);
        $id=$this->postJson(self::API.'/verifications',['apartment_id'=>$a,'role'=>'co_owner'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/verifications/$id",['status'=>'approved','decision_note'=>'Document verified'])->assertOk()->assertJsonPath('data.link_status','blocked')->assertJsonPath('data.link_error','apartment_owner_required');
        $this->getJson(self::ADMIN.'/tickets?reference=verification:'.$id)->assertOk()->assertJsonPath('data.0.workflow_stage','processing')->assertJsonPath('data.0.link_status','blocked')->assertJsonPath('data.0.link_error','apartment_owner_required');
        $this->assertFalse(Crm::apartment($a)->is_active);
        $this->assertDatabaseHas('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$u->id,'role'=>'resident']);
        $this->getJson(self::API."/apartments/$a")->assertForbidden();
    }

    public function test_approved_verification_can_activate_ownerless_bqt_managed_apartment(): void
    {
        $this->admin();
        $a=$this->apartment('OWNERLESS-VERIFICATION',2,false);
        $path=self::ADMIN."/apartments/$a";
        $u=User::factory()->create();
        $this->member($a,$u,'resident');
        $this->asResident($u);
        $id=$this->postJson(self::API.'/verifications',['apartment_id'=>$a,'role'=>'co_owner'])->assertCreated()->json('data.id');
        $this->patchJson("$path/management",['bqt_managed'=>true,'is_shophouse'=>false])->assertOk();
        $this->patchJson(self::ADMIN."/verifications/$id",['status'=>'approved','decision_note'=>'Document verified'])->assertOk()->assertJsonPath('data.link_status','linked');
        $this->getJson($path)->assertOk()->assertJsonPath('data.is_active',true)->assertJsonPath('data.bqt_managed',true)->assertJsonPath('data.owner_count',0)->assertJsonCount(1,'data.members');
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonPath('data.membership.role','co_owner');
    }

    public function test_service_request_progress_is_distinct_from_business_decision_and_private(): void
    {
        $this->admin();
        $a=$this->apartment('TRACK-REQUEST');
        $u=User::factory()->create();
        $other=User::factory()->create();
        $id=Crm::table('service_requests')->insertGetId(['reference'=>'checkout:test-progress','apartment_id'=>$a,'kind'=>'member_unlink','status'=>'approved','details'=>json_encode(['actor'=>'user:'.$u->id]),'created_at'=>now(),'updated_at'=>now()]);
        $this->asResident($u);
        $this->getJson(self::API.'/my-service-requests')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.workflow_stage','submitted');
        $path=self::ADMIN."/service-requests/$id/progress";
        $this->patchJson($path,['stage'=>'done'])->assertConflict();
        $this->patchJson($path,['stage'=>'received'])->assertOk();
        $this->patchJson($path,['stage'=>'processing'])->assertOk();
        $this->getJson(self::ADMIN.'/tickets?stage=processing&kind=member_unlink')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.reference','checkout:test-progress');
        $this->patchJson($path,['stage'=>'rejected','note'=>'Not eligible'])->assertOk();
        $this->assertDatabaseHas('minicrm_service_requests',['id'=>$id,'status'=>'approved','workflow_stage'=>'rejected']);
        $this->getJson(self::API.'/my-service-requests')->assertJsonPath('data.0.workflow_stage','rejected');
        $this->asResident($other);
        $this->getJson(self::API.'/my-service-requests')->assertOk()->assertJsonCount(0,'data');
    }

    public function test_resident_can_confirm_and_close_completed_verification_ticket(): void
    {
        $this->admin();
        $a=$this->apartment('CLOSE-VERIFY');
        $u=User::factory()->create();
        $other=User::factory()->create();
        $this->prelinkedFixture($a,$u);
        $this->asResident($u);
        $v=$this->postJson(self::API.'/verifications',['apartment_id'=>$a,'role'=>'owner'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN.'/verifications/'.$v,['status'=>'approved','decision_note'=>'Checked'])->assertOk()->assertJsonPath('data.link_status','linked');
        $ref='verification:'.$v;
        $id=Crm::table('service_requests')->insertGetId(['reference'=>$ref,'kind'=>'verification','apartment_id'=>$a,'details'=>json_encode(['actor'=>'user:'.$u->id,'user_id'=>$u->id]),'status'=>'approved','workflow_stage'=>'done','ticket_id'=>701,'sync_status'=>'synced','revision'=>2,'synced_revision'=>1,'created_at'=>now(),'updated_at'=>now()]);
        config(['minicrm.glpi_enabled'=>true,'minicrm.glpi_entity_id'=>0,'services.glpi.base_url'=>'https://glpi.example.test','services.glpi.user_token'=>'test-token']);
        $status=5; $writes=0; $title='[MiniCRM '.$ref.'] verification'; $ignore=false;
        \Illuminate\Support\Facades\Http::fake(function ($req) use (&$status,&$writes,&$title,&$ignore) {
            $path=parse_url($req->url(),PHP_URL_PATH);
            if (str_ends_with($path,'/Ticket/701') && $req->method()==='PUT') {
                $writes++;
                $this->assertSame(6,$req['input']['status']);
                if (!$ignore) $status=6;
                return \Illuminate\Support\Facades\Http::response([]);
            }
            return match(basename($path)) {
                'initSession'=>\Illuminate\Support\Facades\Http::response(['session_token'=>'test-session']),
                'killSession'=>\Illuminate\Support\Facades\Http::response([]),
                '701'=>\Illuminate\Support\Facades\Http::response(['name'=>$title,'entities_id'=>0,'status'=>$status]),
                default=>\Illuminate\Support\Facades\Http::response([],404),
            };
        });
        $path=self::API.'/my-service-requests/'.$id.'/close';
        $this->getJson(self::API.'/verifications?apartment_id='.$a)->assertOk()->assertJsonPath('data.0.ticket_ready_to_close',0);
        $this->postJson($path)->assertConflict();
        Crm::table('service_requests')->where('id',$id)->update(['synced_revision'=>2]);
        $this->getJson(self::API.'/verifications?apartment_id='.$a)->assertOk()->assertJsonPath('data.0.service_request_id',$id)->assertJsonPath('data.0.ticket_ready_to_close',1);
        $this->getJson(self::API.'/my-service-requests')->assertOk()->assertJsonPath('data.0.ticket_ready_to_close',1);
        $this->asResident($other);
        $this->postJson($path)->assertNotFound();
        $this->asResident($u);
        $status=2;
        $this->postJson($path)->assertConflict();
        $status=5;
        $this->assertSame(0,$writes);
        $this->travel(61)->seconds(); // Exercise the remaining outcomes outside the shared route throttle window.
        $ignore=true;
        $this->postJson($path)->assertConflict()->assertJsonPath('message','helpdesk_close_unconfirmed');
        $this->assertNull(Crm::table('service_requests')->where('id',$id)->value('resident_closed_at'));
        $ignore=false;
        $this->postJson($path)->assertOk();
        $this->postJson($path)->assertOk();
        $this->assertSame(2,$writes);
        $this->assertDatabaseHas('minicrm_service_requests',['id'=>$id,'resident_closed_by'=>$u->id,'workflow_stage'=>'done','status'=>'approved']);
        $this->assertDatabaseHas('minicrm_verifications',['id'=>$v,'status'=>'approved','link_status'=>'linked']);
        $this->getJson(self::API.'/verifications?apartment_id='.$a)->assertOk()->assertJsonPath('data.0.ticket_ready_to_close',0);
        $this->travelBack();
    }

    public function test_ticket_queue_shows_glpi_helpdesk_status_and_excludes_internal_invites(): void
    {
        $this->admin();
        $a=$this->apartment('QUEUE-A');
        $u=User::factory()->create(['name'=>'Queue resident']);
        $id=(string)\Illuminate\Support\Str::uuid();
        DB::table('helpdesk_tickets')->insert(['id'=>$id,'user_id'=>$u->id,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'payload_hash'=>str_repeat('0',64),'requester_id'=>1,'entity_id'=>0,'glpi_id'=>123,'kind'=>'incident','category_id'=>1,'urgency'=>2,'title'=>'Water leak','location'=>'QUEUE-A','apartment_id'=>$a,'sync_state'=>'synced','remote_status'=>5,'remote_validation'=>4,'created_at'=>now(),'updated_at'=>now()]);
        Crm::table('service_requests')->insert(['reference'=>'household:queue','apartment_id'=>$a,'kind'=>'member_invitation','details'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        DB::table('helpdesk_tickets')->where('id',$id)->update(['resident_roles'=>'["owner"]']);
        $this->getJson(self::ADMIN.'/tickets?apartment_id='.$a)->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.source','helpdesk')->assertJsonPath('data.0.workflow_stage','rejected')->assertJsonPath('data.0.resident_roles',['owner']);
        $this->getJson(self::ADMIN.'/tickets?stage=rejected&search=%23123')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.reference','helpdesk:'.$id);
        $this->getJson(self::ADMIN.'/tickets?stage=done')->assertOk()->assertJsonCount(0,'data');
        $row=(array)DB::table('helpdesk_tickets')->where('id',$id)->first();
        $row['id']=(string)\Illuminate\Support\Str::uuid();
        $row['request_key']=(string)\Illuminate\Support\Str::uuid();
        $row['glpi_id']=124;
        $row['kind']='request';
        DB::table('helpdesk_tickets')->insert($row);
        Crm::table('service_requests')->insert([
            ['reference'=>'unlink:queue','apartment_id'=>$a,'kind'=>'member_unlink','details'=>'{}','created_at'=>now(),'updated_at'=>now()],
            ['reference'=>'checkout:queue','apartment_id'=>$a,'kind'=>'member_removal','details'=>'{}','created_at'=>now(),'updated_at'=>now()],
        ]);
        $this->getJson(self::ADMIN.'/tickets?kind=helpdesk&per_page=1')->assertOk()->assertJsonPath('total',2)->assertJsonCount(1,'data');
        $this->getJson(self::ADMIN.'/tickets?kind=helpdesk&apartment_id='.$a)->assertOk()->assertJsonPath('total',2)->assertJsonCount(2,'data')->assertJsonPath('data.0.apartment_id',$a);
        $otherApartment=$this->apartment('QUEUE-B');
        $this->getJson(self::ADMIN.'/tickets?kind=helpdesk&apartment_id='.$otherApartment)->assertOk()->assertJsonCount(0,'data');
        $this->getJson(self::ADMIN.'/tickets?kind=request')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.ticket_id',124);
        $this->getJson(self::ADMIN.'/tickets?kind=unlink')->assertOk()->assertJsonCount(2,'data');
        $this->getJson(self::ADMIN.'/tickets?kind=member_unlink')->assertOk()->assertJsonCount(1,'data');
    }

    public function test_owner_with_two_apartments_sees_own_card_closure_and_scoped_requests(): void
    {
        $this->admin();
        $a=$this->apartment('OWNER-1502');
        $b=$this->apartment('OWNER-1503');
        $u=User::factory()->create();
        $other=User::factory()->create();
        $membership=$this->member($a,$u,'owner');
        $this->member($b,$u,'owner');
        $this->member($a,$other,'resident');
        $card=$this->postJson(self::ADMIN.'/apartments/'.$a.'/cards',['membership_id'=>$membership,'type'=>'resident'])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN.'/cards/'.$card,['status'=>'active','code'=>'OWNER-CARD-1502'])->assertOk();
        $record=fn ($reference,$kind,$apartment,$subject,$ticket,$details=[])=>Crm::table('service_requests')->insertGetId([
            'reference'=>$reference,'kind'=>$kind,'apartment_id'=>$apartment,'status'=>'approved','workflow_stage'=>'done','ticket_id'=>$ticket,'sync_status'=>'synced','revision'=>1,'synced_revision'=>1,
            'details'=>json_encode(['actor'=>'admin:1','user_id'=>$subject]+$details),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $request=$record('card:'.$card,'card_request',$a,$u->id,707);
        $change=$record('change:owner','member_change',$b,$u->id,708,['action'=>'membership.updated']);
        $unrelated=$record('change:other','member_change',$a,$other->id,709,['action'=>'membership.updated']);
        $this->asResident($u);
        $this->getJson(self::API.'/cards')->assertOk()->assertJsonPath('data.0.service_request_id',$request)->assertJsonPath('data.0.ticket_ready_to_close',1);
        $this->getJson(self::API.'/apartments/'.$a)->assertOk()->assertJsonPath('data.cards.0.service_request_id',$request);
        $this->getJson(self::API.'/my-service-requests?apartment_id='.$a)->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$request);
        $this->getJson(self::API.'/my-service-requests?apartment_id='.$b)->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$change);
        $this->travel(61)->seconds();
        $this->postJson(self::API.'/my-service-requests/'.$unrelated.'/close')->assertNotFound();
        $this->asResident($other);
        $this->postJson(self::API.'/my-service-requests/'.$request.'/close')->assertNotFound();
        $this->travelBack();
    }

    public function test_verification_scope_includes_only_account_bound_valid_owner_offers(): void
    {
        $this->admin();
        $a=$this->apartment('INVITE-A'); $b=$this->apartment('INVITE-B');
        $owner=User::factory()->create(); $guest=User::factory()->create(); $other=User::factory()->create();
        $this->member($a,$owner,'owner'); $this->member($b,$owner,'owner');
        $this->asResident($owner);
        $offer=$this->postJson(self::API."/apartments/$a/phone-invitations",['phone'=>'0912345678'])->assertCreated()->json('data.id');
        Crm::table('invitations')->insert(['apartment_id'=>$b,'inviter_id'=>$owner->id,'target_user_id'=>$guest->id,'requires_owner_approval'=>true,'token_hash'=>hash('sha256','unverified-claim'),'expires_at'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);
        $this->asResident($guest);
        $this->getJson(self::API.'/verification-apartments')->assertExactJson(['data'=>[]]);
        ExternalIdentity::forceCreate(['user_id'=>$guest->id,'provider'=>'zalo','app_scope'=>config('bridge.zalo.miniapp_app_scope'),'external_subject'=>'verification-offer-guest','phone_encrypted'=>'0912345678','phone_verified_at'=>now(),'phone_lookup_hash'=>hash_hmac('sha256','0912345678',(string)config('app.key'))]);
        $this->getJson(self::API.'/verification-apartments')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$a);
        $this->postJson(self::API.'/verifications',['apartment_id'=>$a,'role'=>'co_owner'])->assertCreated();
        $this->assertDatabaseMissing('minicrm_memberships',['apartment_id'=>$a,'user_id'=>$guest->id]);
        $this->asResident($other);
        $this->getJson(self::API.'/verification-apartments')->assertExactJson(['data'=>[]]);
        $this->asResident($guest);
        Crm::table('household_members')->where('id',$offer)->update(['invitation_expires_at'=>now()->subMinute()]);
        $this->getJson(self::API.'/verification-apartments')->assertExactJson(['data'=>[]]);
        Crm::table('invitations')->where('target_user_id',$guest->id)->update(['requires_owner_approval'=>false]);
        $this->getJson(self::API.'/verification-apartments')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$b);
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
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active'=>false])->assertOk();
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
        $card = $this->postJson(self::ADMIN."/apartments/$a/cards", ['membership_id' => $m, 'type' => 'car', 'plate' => '51A-12345','parking_space_id'=>$this->parking($a,'P03')])->assertCreated()->json('data.id');
        $this->patchJson(self::ADMIN."/cards/$card", ['status' => 'active', 'code' => 'CAR-1'])->assertOk();
        $this->patchJson(self::ADMIN."/apartments/$a/activation", ['is_active'=>false])->assertOk();
        $this->deleteJson(self::ADMIN."/apartments/$a/members/$m")->assertOk();
        $this->assertDatabaseMissing('minicrm_cards', ['id' => $card]);
        $this->getJson(self::ADMIN."/apartments/$a/checkout-history")->assertOk()->assertJsonPath('data.0.cards.0.plate','51A-12345')->assertJsonPath('data.0.cards.0.code','CAR-1');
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
        $ownerCard = $this->postJson(self::API."/apartments/$a/cards", ['membership_id' => $m, 'type' => 'resident'])->assertCreated()->json('data.id');
        $this->postJson(self::API."/apartments/$b/invitations")->assertForbidden();
        $token = $this->postJson(self::API."/apartments/$a/invitations")->assertCreated()->json('data.token');
        $this->asResident($guest);
        $this->getJson(self::API."/apartments/$b")->assertForbidden();
        $guestMember = $this->postJson(self::API.'/invitations/accept', ['token' => $token])->assertCreated()->json('data.id');
        $this->postJson(self::API.'/invitations/accept', ['token' => $token])->assertConflict();
        $this->deleteJson(self::API."/apartments/$a/members/$m")->assertForbidden();
        $this->postJson(self::API."/apartments/$a/invitations")->assertForbidden();
        $this->postJson(self::API."/apartments/$a/cards", ['membership_id' => $m, 'type' => 'resident'])->assertForbidden();
        $guestCard = $this->postJson(self::API."/apartments/$a/cards", ['membership_id' => $guestMember, 'type' => 'resident'])->assertCreated()->json('data.id');
        $this->getJson(self::API."/apartments/$a")->assertOk()
            ->assertJsonPath('data.can_manage_members', false)->assertJsonPath('data.member_count', 2)
            ->assertJsonCount(2, 'data.members')->assertJsonPath('data.members.0.name', $owner->name)
            ->assertJsonPath('data.members.1.name', $guest->name)->assertJsonMissingPath('data.members.0.valid_until')
            ->assertJsonCount(1, 'data.cards')->assertJsonPath('data.cards.0.id', $guestCard);
        $this->asResident($owner);
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonCount(2, 'data.members')
            ->assertJsonCount(2, 'data.cards')->assertJsonFragment(['id' => $ownerCard]);
        $this->deleteJson(self::API."/apartments/$a/members/$guestMember")->assertOk();
        $this->getJson(self::API."/apartments/$a")->assertOk()->assertJsonCount(1, 'data.members')->assertJsonPath('data.member_count', 1);
        $this->asResident($guest);
        $this->getJson(self::API."/apartments/$a")->assertForbidden();
    }

    public function test_admin_can_record_historical_tenant_without_granting_access_or_consuming_capacity(): void
    {
        $this->freezeSecond();
        $this->admin();
        $a = $this->apartment('HISTORICAL-TENANT');
        $this->member($a, User::factory()->create(), 'owner');
        foreach (User::factory()->count(6)->create() as $resident) $this->member($a, $resident);

        $tenant = User::factory()->create();
        $path = self::ADMIN."/apartments/$a/members";
        $data = ['user_id' => $tenant->id, 'role' => 'tenant_representative',
            'starts_at' => now()->subMonths(3)->toISOString(),
            'valid_until' => now()->subMonth()->toISOString()];
        $id = $this->postJson($path, $data)->assertOk()->assertJsonPath('data.effective', false)->json('data.id');
        $this->assertSame(7, Crm::occupancy($a));
        $this->patchJson("$path/$id", ['role' => 'tenant_representative',
            'valid_until' => now()->subDays(2)->toISOString()])->assertOk()->assertJsonPath('data.effective', false);
        $this->patchJson("$path/$id", ['role' => 'tenant_representative',
            'valid_until' => now()->subMonths(4)->toISOString()])->assertUnprocessable()->assertJsonValidationErrors('valid_until');
        $this->patchJson("$path/$id", ['role' => 'tenant_representative',
            'valid_until' => now()->addMonth()->toISOString()])->assertConflict();
        $this->asResident($tenant);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.tags', ['visitor']);
        $this->getJson(self::API."/apartments/$a")->assertForbidden();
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
        $this->postJson(self::API.'/verifications', ['apartment_code' => 'A6-1501', 'role' => 'owner'])->assertCreated();
        $this->getJson(self::API."/apartments/$a")->assertForbidden();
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
        $this->getJson(self::ADMIN."/audit-logs?apartment_id=$a")->assertForbidden();
        $this->getJson(self::ADMIN."/apartments/$a/checkout-history")->assertOk();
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
