<?php
namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\ExternalIdentity;
use App\Models\User;
use App\Services\IdentityLinkResult;
use App\Services\ZaloMiniAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Request;
use Tests\TestCase;

final class HelpdeskTest extends TestCase
{
    use RefreshDatabase;
    private const API='/api/v1/helpdesk';
    private int $posts=0;
    private int $followups=0;
    private string $title='';
    private bool $uncertain=false;
    private bool $reject=false;
    private int $expectedType=1;
    private bool $wrongRequester=false;
    private bool $closed=false;
    private int $ticketStatus=2;
    private ?int $ticketValidation=null;
    private int $closes=0;
    private int $accepts=0;
    private bool $ignoreAccept=false;
    private bool $loseAcceptResponse=false;
    private bool $ignoreClose=false;
    private bool $loseCloseResponse=false;
    private bool $glpiUnavailable=false;
    private array $linkedItems=[];
    private string $expectedAssetKind='apartment';
    private int $expectedAssetId=777;
    private int $parkingParent=777;

    protected function setUp(): void
    {
        parent::setUp();
        config(['helpdesk.enabled'=>true,'helpdesk.requester_mode'=>'resident','bridge.mock_mode'=>false,'helpdesk.entity_id'=>0,
            'helpdesk.categories'=>['incident'=>[7=>'Electrical'],'request'=>[8=>'Service']],
            'services.glpi.base_url'=>'http://glpi_web','services.glpi.user_token'=>'fake-user','services.glpi.app_token'=>'fake-app']);
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $path=parse_url($r->url(),PHP_URL_PATH);
            if(str_ends_with($path,'/initSession')) return $this->glpiUnavailable?Http::response([],503):Http::response(['session_token'=>'fake-session']);
            if(str_ends_with($path,'/killSession')) return Http::response([]);
            if(str_ends_with($path,'/getFullSession')) return Http::response(['session'=>['glpiID'=>31]]);
            if(str_ends_with($path,'/ITILCategory/18')) return Http::response(['id'=>18,'entities_id'=>0,'is_request'=>1,'is_incident'=>0]);
            if(str_ends_with($path,'/ITILCategory/19')) return Http::response(['id'=>19,'entities_id'=>99,'is_request'=>1]);
            if(str_ends_with($path,'/search/User')) return Http::response(['totalcount'=>1,'data'=>[['2'=>31]]]);
            if(str_ends_with($path,'/User/31')) return Http::response(['name'=>'zalo-test-subject','is_active'=>1,'is_deleted'=>0]);
            if(str_ends_with(rawurldecode($path),'/Glpi\\CustomAsset\\CanHoAsset/777'))return Http::response(['id'=>777,'name'=>'AUTO-3','entities_id'=>0,'is_deleted'=>0]);
            if(str_ends_with(rawurldecode($path),'/search/Glpi\\CustomAsset\\OXeOtoAsset'))return Http::response(['totalcount'=>1,'data'=>[['2'=>778]]]);
            if(str_ends_with(rawurldecode($path),'/Glpi\\CustomAsset\\OXeOtoAsset/778'))return Http::response(['id'=>778,'name'=>'P-01','entities_id'=>0,'is_deleted'=>0,'custom_can_ho'=>$this->parkingParent]);
            if(str_ends_with($path,'/Ticket/41/Item_Ticket'))return Http::response($this->linkedItems);
            if(str_ends_with($path,'/Item_Ticket')&&$r->method()==='POST'){
                $this->assertSame(['tickets_id'=>41,'itemtype'=>\App\MiniCrm\Services\GlpiAssetSchema::TYPES[$this->expectedAssetKind],'items_id'=>$this->expectedAssetId],$r['input']);
                $this->linkedItems[]=$r['input']+['id'=>99];
                return Http::response(['id'=>99],201);
            }
            if(str_ends_with($path,'/Ticket') && $r->method()==='POST'){
                $this->posts++;
                $this->title=$r['input']['name'];
                $this->assertSame(31,$r['input']['_users_id_requester']);
                $this->assertSame($this->expectedType,$r['input']['type']);
                if ($this->reject) return Http::response(['ERROR_GLPI_ADD','rejected'],400);
                $this->assertSame(0,$r['input']['entities_id']);
                return $this->uncertain?Http::response([],502):Http::response(['id'=>41],201);
            }
            if(str_ends_with($path,'/search/Ticket')) return Http::response(['totalcount'=>0,'data'=>[]]);
            if(str_ends_with($path,'/Ticket/41') && $r->method()==='PUT') {
                if(($r['input']['status']??null)===2){
                    $this->accepts++;
                    $this->assertSame(['id'=>41,'status'=>2],$r['input']);
                    if(!$this->ignoreAccept)$this->ticketStatus=2;
                    return $this->loseAcceptResponse?Http::response([],502):Http::response([[41=>true]]);
                }
                $this->closes++;
                $this->assertSame(['id'=>41,'status'=>6],$r['input']);
                if (!$this->ignoreClose) $this->ticketStatus=6;
                return $this->loseCloseResponse ? Http::response([],502) : Http::response([[41=>true]]);
            }
            if(str_ends_with($path,'/Ticket/41')) return Http::response(['name'=>$this->title,'entities_id'=>0,'status'=>$this->closed?6:$this->ticketStatus,'global_validation'=>$this->ticketValidation,'content'=>'<p>Leak repaired</p>']);
            if(str_ends_with($path,'/Ticket/41/Ticket_User')) return Http::response([['type'=>1,'tickets_id'=>41,'users_id'=>$this->wrongRequester?99:31]]);
            if(str_ends_with($path,'/Ticket/41/ITILFollowup')) return Http::response([
                ['id'=>3,'itemtype'=>'Ticket','items_id'=>41,'is_private'=>0,'content'=>'Public'],
                ['id'=>4,'itemtype'=>'Ticket','items_id'=>41,'is_private'=>1,'content'=>'SECRET'],
                ['id'=>5,'itemtype'=>'Ticket','items_id'=>41,'content'=>'UNKNOWN'],
            ]);
            if(str_ends_with($path,'/ITILFollowup') && $r->method()==='POST'){
                $this->followups++;
                $this->assertSame(0,$r['input']['is_private']);
                $this->assertSame(41,$r['input']['items_id']);
                return Http::response(['id'=>81],201);
            }
            $this->fail('Unexpected GLPI path: '.$path);
        });
    }

    private function resident(?User $user=null): User
    {
        $user ??= User::factory()->create();
        // Stable identity already linked via the existing Zalo bridge.
        $user->forceFill(['bridge_subject'=>'test-subject']);
        $this->mock(ZaloMiniAppService::class,function($m)use($user){
            $m->shouldReceive('authenticate')->with('test-zalo-token',null,true)->andReturn(new IdentityLinkResult($user,new ExternalIdentity,false));
        });
        $this->withToken('test-zalo-token');
        return $user;
    }

    private function payload(): array
    {
        return ['request_key'=>'b85ca6fa-b113-4a37-a3c0-bb3ffc4a5ea5','kind'=>'incident','category_id'=>7,'urgency'=>3,'title'=>'Leak','description'=>'Water leak'];
    }

    private function linkRole(User $user,string $role,?string $until=null): int
    {
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'SERVICE-'.$user->id.'-'.$role,'building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_memberships')->insert(['apartment_id'=>$apt,'user_id'=>$user->id,'role'=>$role,'status'=>'active','valid_until'=>$until,'created_at'=>now(),'updated_at'=>now()]);
        return $apt;
    }

    public function test_feature_gate_and_authentication(): void
    {
        $this->getJson(self::API.'/catalog')->assertUnauthorized();
        config(['helpdesk.enabled'=>false]);
        $this->resident();
        $this->getJson(self::API.'/catalog')->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_request_feed_counts_and_details_are_scoped_to_apartment_managers_or_creator(): void
    {
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $owner=User::factory()->create();$co=User::factory()->create();$tenant=User::factory()->create();$guest=User::factory()->create();$stranger=User::factory()->create();
        $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'FEED-A','building'=>'A','floor'=>'1','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $other=DB::table('minicrm_apartments')->insertGetId(['code'=>'FEED-B','building'=>'B','floor'=>'1','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        foreach([[$owner,'owner'],[$co,'co_owner'],[$tenant,'tenant_representative'],[$guest,'resident']] as [$user,$role])DB::table('minicrm_memberships')->insert(['apartment_id'=>$apt,'user_id'=>$user->id,'role'=>$role,'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $ids=[];
        foreach([[$owner,$apt],[$guest,$apt],[$stranger,$other]] as [$user,$apartment]){
            $id=(string)\Illuminate\Support\Str::uuid();$ids[]=$id;
            DB::table('helpdesk_tickets')->insert(['id'=>$id,'user_id'=>$user->id,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'payload_hash'=>str_repeat('a',64),'requester_id'=>0,'entity_id'=>0,'kind'=>'incident','category_id'=>7,'urgency'=>3,'title'=>'Test','location'=>'Apartment','apartment_id'=>$apartment,'sla_due_at'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);
        }
        $business=DB::table('minicrm_service_requests')->insertGetId(['reference'=>'verification:feed','kind'=>'verification','apartment_id'=>$apt,'details'=>json_encode(['actor'=>'user:'.$guest->id]),'created_at'=>now(),'updated_at'=>now()]);
        foreach([$owner,$co,$tenant] as $manager){
            $this->resident($manager);
            $this->getJson(self::API.'/request-feed')->assertOk()->assertJsonCount(3,'data')->assertJsonPath('meta.counts.submitted',3)->assertJsonPath('meta.sla.on_track',2);
            $this->getJson(self::API.'/request-feed?apartment_id='.$other)->assertOk()->assertJsonCount(0,'data');
            $this->getJson(self::API.'/business-requests/'.$business)->assertOk();
            $this->getJson(self::API.'/tickets/'.$ids[2])->assertNotFound();
        }
        $this->resident($guest);
        $this->getJson(self::API.'/request-feed')->assertOk()->assertJsonCount(2,'data')->assertJsonPath('meta.can_create',true);
        $this->getJson(self::API.'/tickets/'.$ids[0])->assertNotFound();
        $this->getJson(self::API.'/request-feed?status=done')->assertOk()->assertJsonCount(0,'data')->assertJsonPath('meta.counts.submitted',2);
        $this->resident($stranger);
        $this->getJson(self::API.'/business-requests/'.$business)->assertNotFound();
        $this->postJson(self::API.'/business-requests/'.$business.'/replies',[])->assertNotFound();
    }

    public function test_linked_resident_creates_apartment_ticket_but_cannot_use_another_members_card_or_apartment(): void
    {
        $user=$this->resident();$owner=User::factory()->create();
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'AUTO-3','building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $other=DB::table('minicrm_apartments')->insertGetId(['code'=>'OTHER','building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $member=DB::table('minicrm_memberships')->insertGetId(['apartment_id'=>$apt,'user_id'=>$user->id,'role'=>'resident','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $ownerMember=DB::table('minicrm_memberships')->insertGetId(['apartment_id'=>$apt,'user_id'=>$owner->id,'role'=>'owner','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_glpi_apartment_snapshots')->insert(['apartment_id'=>$apt,'code'=>'AUTO-3','remote_code'=>'AUTO-3','building'=>'A6','glpi_asset_id'=>777,'entity_id'=>0,'fields'=>'{}','checked_at'=>now()]);
        $card=DB::table('minicrm_cards')->insertGetId(['membership_id'=>$member,'type'=>'resident','code'=>'SELF-CARD','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $otherCard=DB::table('minicrm_cards')->insertGetId(['membership_id'=>$ownerMember,'type'=>'resident','code'=>'OTHER-CARD','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonPath('data.can_create_ticket',true)->assertJsonPath('data.apartments.0.role','resident')->assertJsonPath('data.apartments.0.assets.0.id',$card)->assertJsonCount(1,'data.apartments.0.assets')->assertJsonMissing(['code'=>'OTHER-CARD']);
        $this->postJson(self::API.'/tickets',$this->payload()+['apartment_id'=>$other])->assertForbidden();
        $category=\App\Helpdesk\Categories::LOCAL_BASE+DB::table('helpdesk_categories')->where('kind','incident')->where('asset_kind','resident_card')->value('id');
        $this->postJson(self::API.'/tickets',array_replace($this->payload(),['category_id'=>$category,'apartment_id'=>$apt,'asset_kind'=>'resident_card','asset_local_id'=>$otherCard]))->assertForbidden();
        $this->postJson(self::API.'/tickets',$this->payload()+['apartment_id'=>$apt])->assertCreated()->assertJsonPath('data.ticket_number',41)->assertJsonPath('data.resident_roles',['resident']);
        $this->getJson(self::API.'/request-feed')->assertOk()->assertJsonPath('meta.can_create',true)->assertJsonCount(1,'data');
        $this->resident($owner);
        $this->getJson(self::API.'/request-feed')->assertOk()->assertJsonCount(1,'data');
        $this->assertSame(1,$this->posts);
    }

    public function test_business_detail_and_reply_use_verified_glpi_ticket_and_public_followups_only(): void
    {
        config(['minicrm.glpi_approver_id'=>31,'minicrm.glpi_entity_id'=>0]);
        $user=$this->resident();
        $id=DB::table('minicrm_service_requests')->insertGetId(['reference'=>'card:feed','kind'=>'card_request','details'=>json_encode(['actor'=>'user:'.$user->id]),'ticket_id'=>41,'sync_status'=>'synced','created_at'=>now(),'updated_at'=>now()]);
        $this->title='[MiniCRM card:feed] card_request';
        $path=self::API.'/business-requests/'.$id;
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_reply',true)->assertJsonCount(1,'data.timeline')->assertJsonPath('data.timeline.0.body','Public')->assertJsonMissing(['body'=>'SECRET']);
        $payload=['request_key'=>(string)\Illuminate\Support\Str::uuid(),'body'=>'Please update'];
        $this->postJson($path.'/replies',$payload)->assertStatus(202)->assertJsonPath('data.sync_state','synced');
        $this->postJson($path.'/replies',$payload)->assertOk()->assertJsonPath('data.sync_state','synced');
        $this->assertSame(1,$this->followups);
        $this->title='Different ticket';
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_reply',false)->assertJsonCount(0,'data.timeline');
        $this->postJson($path.'/replies',array_replace($payload,['request_key'=>(string)\Illuminate\Support\Str::uuid()]))->assertConflict();
    }

    public function test_asset_catalog_has_four_types_for_both_ticket_kinds(): void
    {
        config(['helpdesk.categories'=>['incident'=>[],'request'=>[]]]);
        $this->linkRole($this->resident(),'owner');
        $types=$this->getJson(self::API.'/catalog')->assertOk()->json('data.types');
        foreach($types as $type){
            $this->assertSame(['apartment','parking','resident_card','car_card'],array_column($type['categories'],'asset_kind'));
            $this->assertSame(['Căn hộ','Ô xe ô tô','Thẻ cư dân','Thẻ xe ô tô'],array_column($type['categories'],'label'));
            foreach($type['categories'] as $item)$this->assertNotSame($item['label'],$item['service_label']);
        }
        $this->assertDatabaseCount('helpdesk_categories',8);
        Http::assertNothingSent();
    }

    public function test_service_catalog_requires_an_active_manager_role_for_selected_apartment(): void
    {
        $user=$this->resident();
        $payload=array_replace($this->payload(),['kind'=>'request','category_id'=>8]);
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonPath('data.can_request_services',false)->assertJsonCount(1,'data.types');
        $this->postJson(self::API.'/tickets',$payload)->assertForbidden()->assertJsonPath('message','helpdesk_service_forbidden');
        $residentApt=$this->linkRole($user,'resident');
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonPath('data.can_create_ticket',true)->assertJsonPath('data.can_request_services',false)->assertJsonPath('data.apartments.0.can_request_services',false);
        $this->postJson(self::API.'/tickets',$payload+['apartment_id'=>$residentApt,'role'=>'owner'])->assertForbidden()->assertJsonPath('message','helpdesk_service_forbidden');
        $this->linkRole($user,'tenant_representative',now()->subDay()->toDateTimeString());
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonPath('data.can_request_services',false);
        $managerApt=$this->linkRole($user,'co_owner');
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonPath('data.can_request_services',true)->assertJsonCount(2,'data.types');
        $this->postJson(self::API.'/tickets',$payload+['apartment_id'=>$residentApt])->assertForbidden()->assertJsonPath('message','helpdesk_service_forbidden');
        DB::table('minicrm_settings')->where('id',1)->update(['helpdesk_demo_enabled'=>true]);
        $this->postJson(self::API.'/tickets',$payload+['apartment_id'=>$managerApt])->assertCreated();
        $this->assertDatabaseCount('helpdesk_tickets',1);
        Http::assertNothingSent();
    }

    public function test_service_items_scope_apartments_and_validate_form_fields(): void
    {
        $user=$this->resident();
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonCount(0,'data.services');
        $resident=$this->linkRole($user,'resident');
        $manager=$this->linkRole($user,'co_owner');
        $catalog=$this->getJson(self::API.'/catalog')->assertOk()->json('data.services');
        $byKey=collect($catalog)->keyBy('key');
        $this->assertEqualsCanonicalizing([$resident,$manager],$byKey['incident:7']['apartment_ids']);
        $this->assertSame([$manager],$byKey['request:8']['apartment_ids']);
        $this->assertEqualsCanonicalizing([$resident,$manager],$byKey['card:resident']['apartment_ids']);
        $this->assertSame('card',$byKey['card:lost']['workflow']);
        $parking=collect($catalog)->first(fn($s)=>$s['kind']==='request'&&$s['asset_kind']==='parking');
        $this->assertSame('license_plate',$parking['form']['extra_fields'][0]['key']);
        DB::table('minicrm_settings')->where('id',1)->update(['helpdesk_demo_enabled'=>true]);
        $payload=array_replace($this->payload(),['kind'=>'request','category_id'=>$parking['category_id'],'apartment_id'=>$manager]);
        $this->postJson(self::API.'/tickets',$payload+['service_fields'=>['area'=>'invalid']])->assertUnprocessable();
        $this->postJson(self::API.'/tickets',$payload+['service_fields'=>['license_plate'=>str_repeat('x',201)]])->assertUnprocessable();
        $this->postJson(self::API.'/tickets',$payload+['service_fields'=>['license_plate'=>'QA-123']])->assertCreated();
        $this->assertStringContainsString('QA-123',DB::table('helpdesk_tickets')->first()->description);
        $this->postJson(self::API.'/tickets',$payload+['service_fields'=>['license_plate'=>'QA-123']])->assertOk();
        $this->assertDatabaseCount('helpdesk_tickets',1);
        Http::assertNothingSent();
    }
    public function test_each_authorized_manager_can_access_and_create_service_requests(): void
    {
        foreach (['owner','co_owner','tenant_representative'] as $role) {
            // Separate throttling windows for distinct simulated users.
            $this->travel(61)->seconds();
            $this->linkRole($this->resident(),$role);
            DB::table('minicrm_settings')->where('id',1)->update(['helpdesk_demo_enabled'=>true]);
            $this->getJson(self::API.'/catalog')->assertOk()->assertJsonPath('data.can_request_services',true)->assertJsonPath('data.apartments.0.can_request_services',true)->assertJsonPath('data.types.1.id','request');
            $this->postJson(self::API.'/tickets',array_replace($this->payload(),['kind'=>'request','category_id'=>8]))->assertCreated();
        }
        $this->assertDatabaseCount('helpdesk_tickets',3);
        Http::assertNothingSent();
    }

    public function test_admin_manages_glpi_categories_and_mini_app_reads_active_catalog(): void
    {
        $path='/api/v1/minicrm/admin/helpdesk/categories';
        $this->getJson($path)->assertUnauthorized();
        config(['auth.backend_admin.enabled'=>true]);
        $admin=BackendAdmin::forceCreate(['id'=>1,'email'=>'helpdesk@example.test','password'=>'test-password']);
        $this->actingAs($admin,'backend_admin');
        $this->getJson($path)->assertOk()->assertJsonCount(10,'data');
        $this->glpiUnavailable=true;
        $incident=$this->postJson($path,['kind'=>'incident','label'=>'Điện nước'])->assertCreated()->assertJsonPath('data.glpi_id',null)->json('data.id');
        $request=$this->postJson($path,['kind'=>'request','label'=>'Hỗ trợ'])->assertCreated()->assertJsonPath('data.glpi_id',null)->json('data.id');
        Http::assertNothingSent();
        $this->glpiUnavailable=false;
        $this->patchJson($path.'/request/'.$request,['label'=>'Hỗ trợ','is_active'=>true,'glpi_id'=>19])->assertUnprocessable();
        $this->patchJson($path.'/request/'.$request,['label'=>'Hỗ trợ','is_active'=>true,'glpi_id'=>18])->assertOk()->assertJsonPath('data.id',$request)->assertJsonPath('data.glpi_id',18);
        $this->postJson($path,['kind'=>'incident','label'=>'Điện nước'])->assertConflict();
        $this->patchJson($path.'/incident/7',['label'=>'Electrical','is_active'=>false])->assertOk();
        $this->patchJson($path.'/incident/'.$incident,['label'=>'Sửa điện nước','is_active'=>true])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonCount(12,'data');
        $this->travel(61)->seconds(); // independent resident request window after staff setup
        $this->linkRole($this->resident(),'owner');
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonCount(5,'data.types.0.categories')->assertJsonPath('data.types.0.categories.4.id',$incident)->assertJsonPath('data.types.1.categories.5.id',$request);
        $this->postJson(self::API.'/tickets',$this->payload())->assertUnprocessable()->assertJsonPath('message','helpdesk_category_invalid');
        $this->postJson(self::API.'/tickets',array_replace($this->payload(),['category_id'=>$incident]))->assertCreated()->assertJsonPath('data.category_label','Sửa điện nước');
        Http::assertSent(fn (Request $r)=>str_ends_with($r->url(),'/Ticket') && $r->method()==='POST' && $r['input']['itilcategories_id']===0 && str_contains($r['input']['content'],'Danh mục: Sửa điện nước'));
    }

    public function test_ticket_is_saved_locally_when_glpi_unavailable_and_retry_reuses_it(): void
    {
        $user=$this->resident();
        $this->glpiUnavailable=true;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertAccepted()->assertJsonPath('data.sync_state','queued')->json('data.id');
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'user_id'=>$user->id,'requester_id'=>0,'category_label'=>'Electrical','sync_state'=>'queued']);
        $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonPath('data.description','Water leak');
        $this->assertSame(0,$this->posts);
        $this->glpiUnavailable=false;
        $this->postJson(self::API.'/tickets/'.$id.'/retry')->assertCreated()->assertJsonPath('data.id',$id)->assertJsonPath('data.ticket_number',41);
        $this->assertSame(1,$this->posts);
        $this->assertDatabaseCount('helpdesk_tickets',1);
    }

    public function test_staff_can_retry_original_queued_ticket_and_see_sync_error(): void
    {
        $user=$this->resident();
        $user->forceFill(['bridge_subject'=>'test-subject'])->save();
        $this->glpiUnavailable=true;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertAccepted()->json('data.id');
        $path='/api/v1/minicrm/admin/helpdesk/tickets/'.$id.'/retry';
        $this->postJson($path)->assertUnauthorized();
        config(['auth.backend_admin.enabled'=>true]);
        $admin=BackendAdmin::forceCreate(['id'=>1,'email'=>'retry@example.test','password'=>'test-password']);
        $this->actingAs($admin,'backend_admin');
        $error=$this->getJson('/api/v1/minicrm/admin/tickets?kind=helpdesk')->assertOk()->json('data.0.sync_error');
        $this->assertStringContainsString('503',$error);
        $this->postJson($path)->assertAccepted()->assertJsonPath('data.sync_state','queued');
        $this->assertSame(0,$this->posts);
        $this->glpiUnavailable=false;
        $this->postJson($path,['user_id'=>999,'title'=>'Override'])->assertCreated()->assertJsonPath('data.ticket_number',41)->assertJsonPath('data.title','Leak');
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'user_id'=>$user->id,'requester_id'=>31,'sync_state'=>'synced','sync_error'=>null]);
        $this->postJson($path)->assertConflict();
        $this->assertSame(1,$this->posts);
        $this->assertDatabaseCount('helpdesk_tickets',1);
    }

    public function test_staff_refresh_reads_glpi_status_without_creating_or_updating_ticket(): void
    {
        $this->resident();
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertCreated()->json('data.id');
        $path='/api/v1/minicrm/admin/helpdesk/tickets/'.$id.'/refresh';
        $this->postJson($path)->assertUnauthorized();
        config(['auth.backend_admin.enabled'=>true]);
        $admin=BackendAdmin::forceCreate(['id'=>1,'email'=>'refresh@example.test','password'=>'test-password']);
        $this->actingAs($admin,'backend_admin');
        $this->ticketStatus=10;$this->ticketValidation=2;
        $this->postJson($path)->assertOk()->assertJsonPath('data.status',10);
        $this->getJson('/api/v1/minicrm/admin/tickets?kind=helpdesk')->assertOk()->assertJsonPath('data.0.status','pending')->assertJsonPath('data.0.workflow_stage','submitted');
        $this->ticketStatus=5;$this->ticketValidation=3;
        $this->postJson($path,['status'=>6])->assertOk()->assertJsonPath('data.status',5)->assertJsonPath('data.live',true)->assertJsonPath('data.progress','done');
        $this->getJson('/api/v1/minicrm/admin/tickets?kind=helpdesk')->assertOk()->assertJsonPath('data.0.status','approved')->assertJsonPath('data.0.workflow_stage','done');
        $this->ticketValidation=4;
        $this->postJson($path)->assertOk()->assertJsonPath('data.progress','rejected');
        $this->getJson('/api/v1/minicrm/admin/tickets?kind=helpdesk')->assertOk()->assertJsonPath('data.0.status','rejected')->assertJsonPath('data.0.workflow_stage','rejected');
        $this->glpiUnavailable=true;
        $this->postJson($path)->assertAccepted()->assertJsonPath('data.live',false)->assertJsonPath('data.progress','rejected');
        $this->assertSame(1,$this->posts);
        $this->assertSame(0,$this->closes);
    }

    public function test_staff_accepts_new_ticket_only_after_glpi_confirms_and_never_duplicates(): void
    {
        $this->resident();$this->ticketStatus=1;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertCreated()->json('data.id');
        $path='/api/v1/minicrm/admin/helpdesk/tickets/'.$id.'/accept';
        $this->postJson($path)->assertUnauthorized();
        config(['auth.backend_admin.enabled'=>true]);
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'accept@example.test','password'=>'test-password']),'backend_admin');
        $this->ticketValidation=2;
        $this->postJson($path)->assertConflict();
        $this->assertSame(0,$this->accepts);
        $this->ticketValidation=null;$this->wrongRequester=true;
        $this->postJson($path)->assertAccepted()->assertJsonPath('data.accepted',false);
        $this->assertSame(0,$this->accepts);
        $this->wrongRequester=false;$this->ignoreAccept=true;
        $this->postJson($path)->assertAccepted()->assertJsonPath('data.accepted',false)->assertJsonPath('data.status',1);
        $this->ignoreAccept=false;$this->loseAcceptResponse=true;
        $this->postJson($path)->assertOk()->assertJsonPath('data.accepted',true)->assertJsonPath('data.progress','processing');
        $this->postJson($path)->assertOk()->assertJsonPath('data.accepted',true);
        $this->assertSame(2,$this->accepts);
        $this->assertSame(1,$this->posts);
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'remote_status'=>2,'sync_error'=>null]);
        $this->getJson('/api/v1/minicrm/admin/tickets?kind=helpdesk')->assertOk()->assertJsonPath('data.0.workflow_stage','processing');
        $this->ticketStatus=6;
        $this->postJson($path)->assertConflict();
        $this->assertSame(2,$this->accepts);
    }

    public function test_shared_service_requester_keeps_resident_ownership_and_checks_remote_marker(): void
    {
        $owner=$this->resident();
        $this->glpiUnavailable=true;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertAccepted()->json('data.id');
        config(['helpdesk.requester_mode'=>'service']);
        $this->glpiUnavailable=false;
        $this->postJson(self::API.'/tickets/'.$id.'/retry')->assertCreated()->assertJsonPath('data.ticket_number',41);
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'user_id'=>$owner->id,'requester_id'=>31,'requester_mode'=>'service','sync_state'=>'synced']);
        Http::assertSent(fn(Request $r)=>str_ends_with($r->url(),'/Ticket')&&$r->method()==='POST'&&str_contains($r['input']['content'],'MiniCRM #'.$owner->id));
        Http::assertNotSent(fn(Request $r)=>str_contains($r->url(),'/search/User'));
        config(['helpdesk.requester_mode'=>'resident']); // Already-synced tickets retain their mode.
        $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonPath('data.live',true);
        $this->resident();
        $this->getJson(self::API.'/tickets/'.$id)->assertNotFound();
        $this->postJson(self::API.'/tickets/'.$id.'/close')->assertNotFound();
        $this->resident($owner);
        $this->title='Other ticket from same GLPI service account';
        $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonPath('data.live',false)->assertJsonPath('data.description',null)->assertJsonCount(0,'data.timeline');
        $this->postJson(self::API.'/tickets/'.$id.'/close')->assertConflict();
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'sync_state'=>'blocked']);
        $this->assertSame(1,$this->posts);
        $this->assertSame(0,$this->closes);
    }

    public function test_explicitly_rejected_resident_request_can_retry_with_shared_account(): void
    {
        $resident=$this->resident();
        $this->reject=true;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertAccepted()->json('data.id');
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'requester_mode'=>'resident','sync_state'=>'queued','glpi_id'=>null]);
        // Simulate an older pinned resident requester different from the OAuth user.
        DB::table('helpdesk_tickets')->where('id',$id)->update(['requester_id'=>99]);
        config(['helpdesk.requester_mode'=>'service']);
        $this->reject=false;
        $this->postJson(self::API.'/tickets/'.$id.'/retry')->assertCreated()->assertJsonPath('data.ticket_number',41);
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'user_id'=>$resident->id,'requester_id'=>31,'requester_mode'=>'service','sync_state'=>'synced']);
        $this->assertSame(2,$this->posts);
    }

    public function test_demo_ticket_full_lifecycle_never_contacts_glpi(): void
    {
        config(['auth.backend_admin.enabled'=>true]);
        $admin=BackendAdmin::forceCreate(['id'=>1,'email'=>'demo@example.test','password'=>'test-password']);
        $this->actingAs($admin,'backend_admin');
        $base='/api/v1/minicrm/admin/helpdesk/demo';
        $this->getJson($base)->assertOk()->assertJsonPath('data.enabled',false);
        $this->patchJson($base,['enabled'=>true])->assertOk()->assertJsonPath('data.enabled',true);
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $user=$this->resident();
        $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'1503','building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_memberships')->insert(['apartment_id'=>$apt,'user_id'=>$user->id,'status'=>'active','role'=>'owner','created_at'=>now(),'updated_at'=>now()]);
        $this->travel(61)->seconds();
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonPath('data.demo_enabled',true);
        $body=$this->payload()+['apartment_id'=>$apt];
        $data=$this->postJson(self::API.'/tickets',$body)->assertCreated()->assertJsonPath('data.is_demo',true)->assertJsonPath('data.ticket_number',null)->assertJsonPath('data.status',1)->json('data');
        $id=$data['id'];
        $this->assertStringStartsWith('DEMO-',$data['demo_number']);
        $this->postJson(self::API.'/tickets',$body)->assertOk()->assertJsonPath('data.id',$id);
        $this->postJson(self::API.'/tickets/'.$id.'/replies',['request_key'=>'cba98765-1234-4567-8abc-123456789abc','body'=>'Demo resident'])->assertCreated()->assertJsonPath('data.sync_state','demo');
        $this->postJson(self::API.'/tickets/'.$id.'/close')->assertConflict();
        $this->getJson('/api/v1/minicrm/admin/tickets?kind=demo')->assertOk()->assertJsonPath('data.0.demo_number',$data['demo_number']);
        $this->getJson('/api/v1/minicrm/admin/tickets?kind=demo&search='.$data['demo_number'])->assertOk()->assertJsonCount(1,'data');
        $this->getJson('/api/v1/minicrm/admin/tickets?kind=helpdesk')->assertOk()->assertJsonCount(0,'data');
        $this->getJson($base.'/tickets/'.$id)->assertOk()->assertJsonPath('data.timeline.0.body','Demo resident');
        $this->patchJson($base.'/tickets/'.$id,['status'=>3])->assertOk();
        $this->patchJson($base.'/tickets/'.$id,['status'=>2])->assertOk();
        $this->postJson($base.'/tickets/'.$id.'/replies',['body'=>'BQL đang xử lý'])->assertOk();
        $this->patchJson($base.'/tickets/'.$id,['status'=>5,'body'=>'Đã sửa xong'])->assertOk();
        $this->travel(61)->seconds();
        $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonPath('data.can_close',true)->assertJsonCount(3,'data.timeline');
        $this->postJson(self::API.'/tickets/'.$id.'/close')->assertOk()->assertJsonPath('data.status',6);
        $this->getJson(self::API.'/tickets?status=closed')->assertOk()->assertJsonCount(1,'data');
        $this->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.open_count',0);
        $this->patchJson($base,['enabled'=>false])->assertOk();
        $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonPath('data.is_demo',true);
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'sync_state'=>'demo','requester_id'=>0,'glpi_id'=>null,'demo_status'=>6]);
        Http::assertNothingSent();
    }

    public function test_create_read_reply_isolation_and_idempotency(): void
    {
        $user=$this->resident();
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonPath('data.types.0.categories.0.id',7);
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertCreated()->assertJsonPath('data.ticket_number',41)->json('data.id');
        $this->postJson(self::API.'/tickets',$this->payload())->assertOk()->assertJsonPath('data.id',$id);
        $this->postJson(self::API.'/tickets',array_replace($this->payload(),['title'=>'Changed']))->assertConflict();
        $this->assertSame(1,$this->posts);
        $this->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.open_count',1);
        $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonCount(1,'data.timeline')->assertJsonPath('data.timeline.0.body','Public');
        $reply=['request_key'=>'12a3c8d0-ced1-41df-b845-5f6c6abe8d3f','body'=>'Thanks'];
        $this->postJson(self::API.'/tickets/'.$id.'/replies',$reply)->assertCreated();
        $this->postJson(self::API.'/tickets/'.$id.'/replies',$reply)->assertOk();
        $this->assertSame(1,$this->followups);
        $this->closed=true;
        $this->postJson(self::API.'/tickets/'.$id.'/replies',array_replace($reply,['request_key'=>'55de8d8c-ed88-4abd-80eb-9ea191090073']))->assertConflict();
        $this->resident();
        $this->getJson(self::API.'/tickets/'.$id)->assertNotFound();
        $this->getJson(self::API.'/tickets')->assertOk()->assertJsonCount(0,'data');
        $this->postJson(self::API.'/tickets/'.$id.'/replies',$reply)->assertNotFound();
    }

    public function test_no_duplicate_after_ambiguous_post_and_category_apartment_guard(): void
    {
        $this->resident();
        $this->postJson(self::API.'/tickets',array_replace($this->payload(),['category_id'=>999]))->assertUnprocessable();
        $this->postJson(self::API.'/tickets',$this->payload()+['apartment_id'=>999])->assertForbidden();
        $this->uncertain=true;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertAccepted()->assertJsonPath('data.sync_state','uncertain')->json('data.id');
        $this->postJson(self::API.'/tickets',$this->payload())->assertOk()->assertJsonPath('data.id',$id);
        $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonPath('data.live',false);
        $this->assertSame(1,$this->posts);
    }

    public function test_ticket_role_is_derived_from_selected_apartment_not_client_input(): void
    {
        $user=$this->resident();
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $apartments=[];
        foreach (['owner','co_owner','tenant_representative','resident'] as $i=>$role) {
            $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'AUTO-'.($i+1),'building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
            $apartments[]=$apt;
            DB::table('minicrm_memberships')->insert(['apartment_id'=>$apt,'user_id'=>$user->id,'status'=>'active','role'=>$role,'valid_until'=>$role==='resident'?now()->subDay():null,'created_at'=>now(),'updated_at'=>now()]);
        }
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonCount(3,'data.apartments')->assertJsonPath('data.resident_roles',['owner','co_owner','tenant_representative'])->assertJsonPath('data.apartments.2.role','tenant_representative');
        $this->postJson(self::API.'/tickets',$this->payload()+['apartment_id'=>$apartments[2]])->assertAccepted()->assertJsonPath('data.sync_state','queued');
        $this->assertSame(0,$this->posts);
        DB::table('minicrm_glpi_apartment_snapshots')->insert(['apartment_id'=>$apartments[2],'code'=>'AUTO-3','remote_code'=>'AUTO-3','building'=>'A6','glpi_asset_id'=>777,'entity_id'=>0,'fields'=>'{}','checked_at'=>now()]);
        $this->postJson(self::API.'/tickets',$this->payload()+['apartment_id'=>$apartments[2],'role'=>'owner','resident_roles'=>['owner']])->assertCreated()->assertJsonPath('data.resident_roles',['tenant_representative']);
        Http::assertSent(fn (Request $r)=>$r->method()==='POST' && str_ends_with($r->url(),'/Ticket') && str_contains($r['input']['content'],'Phân loại cư dân: Khách thuê đại diện'));
        $this->assertCount(1,$this->linkedItems);
        $this->assertDatabaseHas('helpdesk_tickets',['user_id'=>$user->id,'glpi_apartment_asset_id'=>777,'sync_state'=>'synced']);
        $this->assertDatabaseHas('helpdesk_tickets',['user_id'=>$user->id,'resident_roles'=>'["tenant_representative"]']);
        $this->postJson(self::API.'/tickets',array_replace($this->payload(),['request_key'=>'e1dac586-4a86-45b2-8588-f756de698e73','apartment_id'=>$apartments[3]]))->assertForbidden();
    }

    public function test_parking_ticket_links_only_verified_parking_asset(): void
    {
        $user=$this->resident();
        config(['minicrm.glpi_asset_types.parking'=>\App\MiniCrm\Services\GlpiAssetSchema::TYPES['parking']]);
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'AUTO-3','building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_memberships')->insert(['apartment_id'=>$apt,'user_id'=>$user->id,'status'=>'active','role'=>'owner','created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_glpi_apartment_snapshots')->insert(['apartment_id'=>$apt,'code'=>'AUTO-3','remote_code'=>'AUTO-3','building'=>'A6','glpi_asset_id'=>777,'entity_id'=>0,'fields'=>'{}','checked_at'=>now()]);
        $space=DB::table('minicrm_parking_spaces')->insertGetId(['apartment_id'=>$apt,'code'=>'P-01','created_at'=>now(),'updated_at'=>now()]);
        $category=\App\Helpdesk\Categories::LOCAL_BASE+DB::table('helpdesk_categories')->where('kind','incident')->where('asset_kind','parking')->value('id');
        $payload=array_replace($this->payload(),['category_id'=>$category,'apartment_id'=>$apt,'asset_kind'=>'parking','asset_local_id'=>$space]);
        $this->postJson(self::API.'/tickets',array_replace($payload,['asset_kind'=>'resident_card']))->assertUnprocessable()->assertJsonPath('message','helpdesk_category_asset_mismatch');
        $this->postJson(self::API.'/tickets',array_replace($payload,['apartment_id'=>null,'asset_kind'=>null,'asset_local_id'=>null]))->assertUnprocessable()->assertJsonPath('message','helpdesk_asset_requires_apartment');
        $this->getJson(self::API.'/catalog')->assertOk()->assertJsonPath('data.apartments.0.assets.0.code','P-01');
        $this->postJson(self::API.'/tickets',array_replace($payload,['asset_local_id'=>$space+999]))->assertForbidden();
        $this->parkingParent=999;
        $this->postJson(self::API.'/tickets',$payload)->assertAccepted()->assertJsonPath('data.sync_state','queued');
        $this->assertSame(0,$this->posts);
        $this->parkingParent=777;$this->expectedAssetKind='parking';$this->expectedAssetId=778;
        $this->postJson(self::API.'/tickets',$payload)->assertCreated()->assertJsonPath('data.sync_state','synced');
        $this->assertCount(1,$this->linkedItems);
        $this->assertDatabaseHas('helpdesk_tickets',['user_id'=>$user->id,'asset_kind'=>'parking','asset_local_id'=>$space,'asset_code'=>'P-01','glpi_target_asset_id'=>778,'glpi_apartment_asset_id'=>null,'sync_state'=>'synced']);
        $this->postJson(self::API.'/tickets',$payload)->assertOk();
        $this->assertSame(1,$this->posts);
    }

    public function test_service_request_and_definite_rejection_can_retry_same_record(): void
    {
        $this->linkRole($this->resident(),'owner');
        $this->expectedType=2;
        $this->reject=true;
        $payload=array_replace($this->payload(),['kind'=>'request','category_id'=>8]);
        $id=$this->postJson(self::API.'/tickets',$payload)->assertAccepted()->assertJsonPath('data.sync_state','queued')->json('data.id');
        $this->reject=false;
        $this->postJson(self::API.'/tickets/'.$id.'/retry')->assertCreated()->assertJsonPath('data.id',$id);
        $this->postJson(self::API.'/tickets/'.$id.'/retry')->assertConflict();
        $this->assertDatabaseCount('helpdesk_tickets',1);
        $this->assertSame(2,$this->posts);
    }

    public function test_remote_requester_mismatch_blocks_remote_data_and_reply(): void
    {
        $this->resident();
        $this->wrongRequester=true;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertAccepted()->assertJsonPath('data.sync_state','blocked')->json('data.id');
        $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonPath('data.description',null)->assertJsonPath('data.can_reply',false)->assertJsonCount(0,'data.timeline');
        $this->postJson(self::API.'/tickets/'.$id.'/replies',['request_key'=>'12a3c8d0-ced1-41df-b845-5f6c6abe8d3f','body'=>'Thanks'])->assertConflict();
        $this->assertSame(0,$this->followups);
    }

    public function test_ticket_progress_distinguishes_received_processing_done_and_refused(): void
    {
        $this->resident();
        $this->ticketStatus=1;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertCreated()->assertJsonPath('data.progress','submitted')->json('data.id');
        foreach ([3=>'received',2=>'processing',4=>'processing',5=>'done',6=>'done'] as $status=>$stage) {
            $this->ticketStatus=$status;
            $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonPath('data.progress',$stage);
            $this->getJson(self::API.'/tickets?status='.$stage)->assertOk()->assertJsonCount(1,'data');
        }
        $this->ticketStatus=2;
        $this->ticketValidation=4;
        $this->getJson(self::API.'/tickets/'.$id)->assertOk()->assertJsonPath('data.progress','rejected')->assertJsonPath('data.can_reply',false);
        $this->getJson(self::API.'/tickets?status=rejected')->assertOk()->assertJsonCount(1,'data');
        $this->getJson(self::API.'/tickets?status=done')->assertOk()->assertJsonCount(0,'data');
        $this->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.open_count',0);
    }

    public function test_processing_or_solved_ticket_can_be_confirmed_and_closed_once(): void
    {
        $this->resident();
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertCreated()->json('data.id');
        $path=self::API.'/tickets/'.$id;
        $this->ticketStatus=1;
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_close',false);
        $this->postJson($path.'/close')->assertConflict();
        $this->ticketStatus=5;
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_close',true);
        $this->getJson(self::API.'/tickets?status=solved')->assertOk()->assertJsonCount(1,'data');
        $this->getJson(self::API.'/tickets?status=closed')->assertOk()->assertJsonCount(0,'data');
        $this->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.open_count',1);
        $this->postJson($path.'/close')->assertOk()->assertJsonPath('data.status',6);
        $this->postJson($path.'/close')->assertOk()->assertJsonPath('data.status',6);
        $this->assertSame(1,$this->closes);
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_close',false)->assertJsonPath('data.can_reply',false);
        $this->getJson(self::API.'/tickets?status=closed')->assertOk()->assertJsonCount(1,'data');
        $this->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.open_count',0);
    }

    public function test_processing_ticket_has_completion_action_in_feed_and_closes_in_glpi(): void
    {
        $owner=$this->resident();$this->ticketStatus=2;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertCreated()->json('data.id');
        $path=self::API.'/tickets/'.$id;
        $this->getJson(self::API.'/request-feed?status=processing')->assertOk()->assertJsonPath('data.0.can_close',true);
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_close',true);
        $this->ticketValidation=2;
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_close',false);
        $this->postJson($path.'/close')->assertConflict();
        $this->assertSame(0,$this->closes);
        $this->ticketValidation=null;
        $this->postJson($path.'/close')->assertOk()->assertJsonPath('data.status',6)->assertJsonPath('data.progress','done');
        $this->postJson($path.'/close')->assertOk()->assertJsonPath('data.status',6);
        $this->getJson(self::API.'/request-feed?status=processing')->assertOk()->assertJsonCount(0,'data');
        $this->getJson(self::API.'/request-feed?status=done')->assertOk()->assertJsonPath('data.0.can_close',false);
        $this->assertSame(1,$this->closes);
        $this->assertSame(1,$this->posts);
    }

    public function test_close_rechecks_remote_access_status_and_confirmation(): void
    {
        $owner=$this->resident();
        $this->ticketStatus=5;
        $id=$this->postJson(self::API.'/tickets',$this->payload())->assertCreated()->json('data.id');
        $path=self::API.'/tickets/'.$id;
        $this->resident();
        $this->postJson($path.'/close')->assertNotFound();
        $this->resident($owner);
        $this->wrongRequester=true;
        $this->postJson($path.'/close')->assertConflict();
        $this->wrongRequester=false;
        $this->ticketValidation=4;
        $this->getJson($path)->assertOk()->assertJsonPath('data.can_close',false);
        $this->postJson($path.'/close')->assertConflict();
        $this->ticketValidation=null;
        $this->assertSame(0,$this->closes);
        $this->ignoreClose=true;
        $this->postJson($path.'/close')->assertConflict()->assertJsonPath('message','helpdesk_close_unconfirmed');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status',5);
        $this->ignoreClose=false;
        $this->loseCloseResponse=true;
        $this->postJson($path.'/close')->assertOk()->assertJsonPath('data.status',6);
        $this->assertSame(2,$this->closes);
    }
}
