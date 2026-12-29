<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\MiniCrm\Services\GlpiAssetSchema;
use App\Services\GlpiClient;
use App\Services\GlpiApiException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class GlpiHighLevelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.backend_admin.enabled'=>true,'services.glpi.base_url'=>'http://glpi_web','services.glpi.api_version'=>'v2','services.glpi.hl_version'=>'3.0','services.glpi.oauth_client_id'=>'client-id','services.glpi.oauth_client_secret'=>'private-secret','services.glpi.oauth_username'=>'api-user','services.glpi.oauth_password'=>'private-password','minicrm.glpi_entity_id'=>4]);
        Http::preventStrayRequests();
    }

    private function token(Request $r): mixed
    {
        $this->assertSame('POST',$r->method());
        $this->assertSame('password',$r['grant_type']);
        $this->assertSame('api',$r['scope']);
        $this->assertSame('private-secret',$r['client_secret']);
        $this->assertSame('private-password',$r['password']);
        return Http::response(['access_token'=>'fake-oauth-token','token_type'=>'Bearer','expires_in'=>3600]);
    }

    public function test_department_reports_verified_group_without_claiming_membership_count(): void
    {
        Http::fake(function(Request $r){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            $this->assertSame('/api.php/v3.0/Administration/Group',$path);
            $this->assertTrue($r->hasHeader('GLPI-Entity','4'));
            return Http::response([['id'=>22,'name'=>'S2-0-28-dev','entity'=>['id'=>4]]]);
        });
        $result=\App\MiniCrm\Services\GlpiSlots::compareDepartment(['code'=>'S2-0-28-dev','members'=>[['effective'=>true,'remote_state'=>'unchecked'],['effective'=>false,'remote_state'=>'inactive']]],GlpiClient::configured());
        $this->assertSame(22,$result['remote_id']);
        $this->assertSame('members_unsupported',$result['remote_state']);
        $this->assertSame('members_unsupported',$result['members'][0]['remote_state']);
        $this->assertSame('inactive',$result['members'][1]['remote_state']);
        $this->assertArrayNotHasKey('remote_member_count',$result);
        Http::assertSentCount(2);
    }

    public function test_department_member_state_is_explicit_even_before_lookup_or_when_group_is_denied(): void
    {
        config(['helpdesk.requester_mode'=>'service']);
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'department-member@example.test','password'=>'password']),'backend_admin');
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $apartment=DB::table('minicrm_apartments')->insertGetId(['code'=>'S2-0-28-dev','building'=>'A8','floor'=>'0','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $user=\App\Models\User::factory()->create(['name'=>'Owner']);
        DB::table('minicrm_memberships')->insert(['apartment_id'=>$apartment,'user_id'=>$user->id,'role'=>'owner','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $department=$this->getJson('/api/v1/minicrm/admin/apartments/'.$apartment.'/glpi-slots')->assertOk()
            ->assertJsonPath('data.department.members.0.effective',true)
            ->assertJsonPath('data.department.members.0.remote_state','members_unsupported')
            ->assertJsonPath('data.department.members.0.remote_user_id',null)
            ->assertJsonPath('data.department.ticket_requester_mode','service')->json('data.department');
        Http::assertNothingSent();
        Http::fake(function(Request $r){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            $this->assertSame('/api.php/v3.0/Administration/Group',$path);
            return Http::response(['status'=>'ERROR_RIGHT_MISSING'],403);
        });
        $result=\App\MiniCrm\Services\GlpiSlots::compareDepartment($department,GlpiClient::configured());
        $this->assertSame('unavailable',$result['remote_state']);
        $this->assertSame('members_unsupported',$result['members'][0]['remote_state']);
        $this->assertNull($result['members'][0]['remote_user_id']);
        $this->assertStringContainsString('HTTP 403',$result['remote_error']);
        Http::assertSentCount(2);
    }

    public function test_bulk_clone_and_single_lookup_use_oauth_and_high_level_asset_schema(): void
    {
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'oauth@example.test','password'=>'password']),'backend_admin');
        Http::fake(function(Request $r){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            $this->assertTrue($r->hasHeader('Authorization','Bearer fake-oauth-token'));
            $this->assertSame('/api.php/v3.0/Assets/Custom/CanHo',$path);
            $this->assertTrue($r->hasHeader('GLPI-Entity','4'));
            parse_str(parse_url($r->url(),PHP_URL_QUERY)??'',$query);
            $rows=[['id'=>775,'name'=>'A6-15-03','entity'=>['id'=>4,'name'=>'Diamond'],'custom_fields'=>['thap'=>['id'=>2,'name'=>'A6'],'so_phong_ngu'=>['id'=>5,'name'=>'2PN'],'dien_tich_thong_thuy'=>78.5]],['id'=>776,'name'=>'A6-15-04','entity'=>['id'=>4],'custom_thap'=>'A6','custom_so_phong_ngu'=>'3PN']];
            if(isset($query['filter']))return Http::response([$rows[0]],200,['Content-Range'=>'0-1/1']);
            $start=(int)$query['start'];return Http::response([$rows[$start]],206,['Content-Range'=>$start.'-'.$start.'/2']);
        });
        $base='/api/v1/minicrm/admin/apartments';
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.created',1)->assertJsonPath('data.defaulted',0)->assertJsonPath('data.next',1);
        $this->postJson($base.'/clone-glpi-all',['offset'=>1])->assertOk()->assertJsonPath('data.created',1)->assertJsonPath('data.defaulted',0)->assertJsonPath('data.next',null);
        $this->getJson($base.'/glpi-preview?reference=775')->assertOk()->assertJsonPath('data.code','A6-15-03')->assertJsonPath('data.bedrooms',2);
        $this->assertDatabaseHas('minicrm_glpi_apartment_snapshots',['glpi_asset_id'=>775,'entity_id'=>4]);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'A6-15-04','bedrooms'=>3,'bedrooms_defaulted'=>false,'is_active'=>false]);
        $apt=DB::table('minicrm_apartments')->where('code','A6-15-04')->first();
        $this->assertSame('3PN',json_decode(DB::table('minicrm_glpi_apartment_snapshots')->where('apartment_id',$apt->id)->value('fields'),true)['so_phong_ngu']);
        $this->putJson($base.'/'.$apt->id,['code'=>$apt->code,'building'=>'A6','floor'=>'15','bedrooms'=>3,'confirm_bedrooms'=>true])->assertOk();
        $this->postJson($base.'/clone-glpi-all',['offset'=>1])->assertOk()->assertJsonPath('data.existing',1)->assertJsonPath('data.defaulted',0);
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$apt->id,'bedrooms'=>3,'bedrooms_defaulted'=>false]);
        Http::assertNotSent(fn(Request $r)=>str_contains($r->url(),'apirest.php'));
    }

    public function test_terminal_content_range_off_by_one_is_accepted_without_skipping_or_mislinking_assets(): void
    {
        $range='0-1/1';$status=200;
        Http::fake(function(Request $r)use(&$range,&$status){
            if(parse_url($r->url(),PHP_URL_PATH)==='/api.php/token')return $this->token($r);
            return Http::response([['id'=>1040,'name'=>'S2-0-28-dev','entity'=>['id'=>4]]],$status,['Content-Range'=>$range]);
        });
        $client=GlpiClient::configured();$type=GlpiAssetSchema::TYPES['apartment'];
        $this->assertSame('matched',$client->assetById($type,1040,4)['state']);
        $this->assertSame('not_found',$client->assetById($type,1041,4)['state']);
        $this->assertSame('not_found',$client->assetById($type,1040,5)['state']);
        $range='1-2/2';
        $this->assertNull($client->apartmentAssetPage($type,1,2)['next']);
        foreach([['0-1/1',206],['0-1/3',200],['1-1/2',200],['0-0/0',200]] as [$range,$status]){
            try{$client->assetById($type,1040,4);$this->fail('Invalid pagination must stop the lookup.');}
            catch(GlpiApiException $e){$this->assertStringContainsString('pagination mismatch at /Assets/Custom/CanHo',$e->getMessage());}
        }
        Http::assertNotSent(fn(Request $r)=>$r->method()==='POST'&&!str_ends_with($r->url(),'/token'));
    }

    public function test_repeated_clone_refreshes_bedrooms_from_verified_dropdown_ids(): void
    {
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'bedroom-sync@example.test','password'=>'password']),'backend_admin');
        $dropdown=11;
        Http::fake(function(Request $r)use(&$dropdown){
            if(parse_url($r->url(),PHP_URL_PATH)==='/api.php/token')return $this->token($r);
            return Http::response([['id'=>775,'name'=>'A6-15-03','entity'=>['id'=>4],'custom_thap'=>'A6','custom_fields'=>['so_phong_ngu'=>['id'=>$dropdown]],'groups'=>[['id'=>1,'name'=>'Chủ sở hữu'],['id'=>2,'name'=>'Cư dân']]]]);
        });
        $base='/api/v1/minicrm/admin/apartments';
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.defaulted',1);
        $row=DB::table('minicrm_apartments')->where('code','A6-15-03')->first();
        $dropdown=13;
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.bedrooms_updated',1)->assertJsonPath('data.defaulted',0);
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$row->id,'bedrooms'=>3,'bedrooms_defaulted'=>false,'is_active'=>false]);
        $dropdown=12;
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.bedrooms_updated',1);
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$row->id,'bedrooms'=>2,'bedrooms_defaulted'=>false]);
        $dropdown=14;
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.bedrooms_updated',0);
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$row->id,'bedrooms'=>2,'bedrooms_defaulted'=>false]);
        $this->getJson($base)->assertOk()->assertJsonPath('data.0.glpi_bedrooms_label','4PN');
        $this->assertDatabaseCount('minicrm_apartments',1);
        $this->assertDatabaseHas('minicrm_groups',['name'=>'Chủ sở hữu']);
        $this->assertDatabaseHas('minicrm_groups',['name'=>'Cư dân']);
        $this->assertDatabaseCount('minicrm_group_users',0);
        $fields=json_decode(DB::table('minicrm_glpi_apartment_snapshots')->where('apartment_id',$row->id)->value('fields'),true);
        $this->assertSame('Chủ sở hữu, Cư dân',$fields['groups']);
    }

    public function test_missing_associated_item_route_stops_ticket_before_any_remote_write(): void
    {
        Http::fake(function(Request $r){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            if($path==='/api.php/v3.0/doc.json')return Http::response(['paths'=>['/Assistance/Ticket'=>['post'=>['summary'=>'Create ticket']]]]);
            $this->fail('Unexpected route '.$path);
        });
        try{GlpiClient::configured()->assertTicketCapabilities(31,775);$this->fail('Expected missing asset capability.');}
        catch(GlpiApiException $e){$this->assertTrue($e->createRejected);$this->assertStringContainsString('associated-item endpoint',$e->getMessage());}
        Http::assertNotSent(fn(Request $r)=>$r->method()==='POST'&&!str_ends_with($r->url(),'/token'));
    }

    public function test_card_request_without_asset_or_validation_endpoint_uses_local_approval_and_confirmed_glpi_status(): void
    {
        config(['minicrm.glpi_enabled'=>true,'minicrm.glpi_approver_id'=>0]);
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'card-api@example.test','password'=>'password']),'backend_admin');
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        DB::table('helpdesk_categories')->where('kind','request')->where('asset_kind','resident_card')->update(['glpi_id'=>23]);
        $title='';$status=1;$posts=0;$lastContent='';$ignoreStatus=false;
        $schema=fn($fields)=>['requestBody'=>['content'=>['application/json'=>['schema'=>['properties'=>array_fill_keys($fields,['type'=>'string'])]]]]];
        Http::fake(function(Request $r)use(&$title,&$status,&$posts,&$lastContent,&$ignoreStatus,$schema){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            if($path==='/api.php/v3.0/Administration/User/Me')return Http::response(['id'=>42]);
            if($path==='/api.php/v3.0/Assets/Custom/CanHo')return Http::response([['id'=>775,'name'=>'A6-15-03','entity'=>['id'=>4],'custom_thap'=>'A6','custom_so_phong_ngu'=>'2PN']]);
            if($path==='/api.php/v3.0/doc.json')return Http::response(['paths'=>['/Assistance/Ticket'=>['post'=>$schema(['name','content','entity','type','category'])],'/Assistance/Ticket/{id}'=>['patch'=>$schema(['content','status'])]]]);
            if($path==='/api.php/v3.0/Assistance/Ticket'&&$r->method()==='POST'){
                $posts++;$title=$r['name'];$this->assertSame(23,$r['category']);$this->assertSame(2,$r['type']);$this->assertStringContainsString('Apartment GLPI Asset ID: 775',$r['content']);$this->assertStringContainsString('not associated via API',$r['content']);return Http::response(['id'=>41],201);
            }
            if($path==='/api.php/v3.0/Assistance/Ticket/41'){
                $this->assertTrue($r->hasHeader('GLPI-Entity','4'));
                if($r->method()==='PATCH'){$lastContent=$r['content'];if(isset($r['status'])&&!$ignoreStatus)$status=$r['status'];return Http::response([],200);}
                return Http::response(['id'=>41,'name'=>$title,'entity'=>['id'=>4],'status'=>$status]);
            }
            $this->fail('Unexpected route '.$path);
        });
        $this->postJson('/api/v1/minicrm/admin/apartments/clone-glpi-all',['offset'=>0])->assertOk();
        $apt=DB::table('minicrm_apartments')->where('code','A6-15-03')->value('id');
        DB::table('minicrm_apartments')->where('id',$apt)->update(['is_active'=>true]);
        $user=\App\Models\User::factory()->create();
        $membership=DB::table('minicrm_memberships')->insertGetId(['apartment_id'=>$apt,'user_id'=>$user->id,'role'=>'owner','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $id=$this->postJson('/api/v1/minicrm/admin/apartments/'.$apt.'/cards',['membership_id'=>$membership,'type'=>'resident'])->assertCreated()->assertJsonPath('data.glpi_ticket_id',41)->assertJsonPath('data.glpi_approval_id',null)->assertJsonPath('data.glpi_approval_mode','local_status')->assertJsonPath('data.glpi_sync_status','synced')->json('data.id');
        $path='/api/v1/minicrm/admin/cards/'.$id;
        $this->postJson($path.'/glpi-ticket')->assertOk()->assertJsonPath('data.approval_mode','local_status');
        $this->getJson('/api/v1/minicrm/admin/tickets?reference=card:'.$id)->assertOk()->assertJsonPath('data.0.glpi_approval_mode','local_status')->assertJsonPath('data.0.glpi_apartment_linked_at',null);
        $ignoreStatus=true;
        $this->patchJson($path,['status'=>'active','code'=>'CARD-HL-01','decision_note'=>'Checked by BQL'])->assertOk()->assertJsonPath('data.status','active')->assertJsonPath('data.glpi_sync_status','retry_update');
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'card:'.$id,'status'=>'approved','sync_status'=>'retry_update','approval_id'=>null,'glpi_apartment_linked_at'=>null]);
        $ignoreStatus=false;
        $this->assertSame(1,\App\MiniCrm\Services\ServiceRequests::sync('card:'.$id));
        $this->assertSame(5,$status);$this->assertSame(1,$posts);$this->assertStringContainsString('Checked by BQL',$lastContent);$this->assertStringNotContainsString('CARD-HL-01',$lastContent);
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'card:'.$id,'sync_status'=>'synced','approval_id'=>null,'glpi_apartment_linked_at'=>null]);
    }

    public function test_checkout_retries_missing_asset_endpoint_using_shared_oauth_and_preserves_reference(): void
    {
        config(['minicrm.glpi_enabled'=>true,'minicrm.glpi_approver_id'=>42]);
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'checkout-api@example.test','password'=>'password']),'backend_admin');
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'S2-0-21','building'=>'S2','floor'=>'0','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('helpdesk_categories')->where('kind','request')->where('asset_kind','apartment')->update(['glpi_id'=>17]);
        $details=json_encode(['actor'=>'user:123','actor_name'=>'Test resident','user_id'=>123,'action'=>'membership.checked_out']);
        $base=['kind'=>'member_removal','apartment_id'=>$apt,'details'=>$details,'status'=>'approved','workflow_stage'=>'submitted','created_at'=>now(),'updated_at'=>now()];
        $id=DB::table('minicrm_service_requests')->insertGetId($base+['reference'=>'checkout:8','sync_status'=>'failed_create_ticket','sync_error'=>'GLPI High-Level API has no Ticket associated-item endpoint. Asset ticket remains queued; GLPI needs a version exposing this route.']);
        DB::table('minicrm_service_requests')->insert($base+['reference'=>'checkout:9','sync_status'=>'uncertain_create_ticket']);
        $posts=0;$title='';$status=1;$content='';
        $schema=fn($fields)=>['requestBody'=>['content'=>['application/json'=>['schema'=>['properties'=>array_fill_keys($fields,['type'=>'string'])]]]]];
        Http::fake(function(Request $r)use(&$posts,&$title,&$status,&$content,$schema){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            if($path==='/api.php/v3.0/Administration/User/Me')return Http::response(['id'=>42]);
            if($path==='/api.php/v3.0/doc.json')return Http::response(['paths'=>['/Assistance/Ticket'=>['post'=>$schema(['name','content','entity','type','category'])],'/Assistance/Ticket/{id}'=>['patch'=>$schema(['content','status'])]]]);
            if($path==='/api.php/v3.0/Assistance/Ticket'&&$r->method()==='POST'){
                $posts++;$title=$r['name'];$content=$r['content'];
                $this->assertStringContainsString('checkout:8',$title);
                $this->assertStringContainsString('S2-0-21',$content);
                $this->assertStringContainsString('Test resident',$content);
                $this->assertStringContainsString('not associated via API',$content);
                $this->assertSame(17,$r['category']);
                return Http::response(['id'=>88],201);
            }
            if($path==='/api.php/v3.0/Assistance/Ticket/88'){
                $this->assertTrue($r->hasHeader('GLPI-Entity','4'));
                if($r->method()==='PATCH'){if(isset($r['status']))$status=$r['status'];return Http::response([],200);}
                return Http::response(['id'=>88,'name'=>$title,'entity'=>['id'=>4],'status'=>$status]);
            }
            $this->fail('Unexpected route '.$path);
        });
        $this->assertSame(1,\App\MiniCrm\Services\ServiceRequests::sync());
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'checkout:8','ticket_id'=>88,'sync_status'=>'synced','glpi_apartment_linked_at'=>null]);
        $this->assertDatabaseHas('minicrm_service_requests',['reference'=>'checkout:9','sync_status'=>'uncertain_create_ticket','ticket_id'=>null]);
        $this->assertSame(0,\App\MiniCrm\Services\ServiceRequests::sync());
        $this->assertSame(1,$posts);
        $path='/api/v1/minicrm/admin/service-requests/'.$id.'/progress';
        $this->patchJson($path,['stage'=>'received'])->assertOk();
        $this->assertSame(1,\App\MiniCrm\Services\ServiceRequests::sync('checkout:8'));
        $this->assertSame(3,$status);$this->assertSame(1,$posts);
    }

    public function test_bulk_clone_keeps_approved_demo_and_skips_other_dev_assets(): void
    {
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'default@example.test','password'=>'password']),'backend_admin');
        Http::fake(function(Request $r){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            return Http::response([
                ['id'=>775,'name'=>'A6-15-03','entity'=>['id'=>4],'custom_thap'=>'4','custom_so_phong_ngu'=>'999'],
                ['id'=>1040,'name'=>'S2-0-28-dev','entity'=>['id'=>4],'custom_thap'=>'4','custom_so_phong_ngu'=>'11'],
                ['id'=>1041,'name'=>'A6dev-1501','entity'=>['id'=>4],'custom_thap'=>'A6','custom_so_phong_ngu'=>'12'],
                ['id'=>1042,'name'=>'S2-0-28-dev','entity'=>['id'=>4],'custom_thap'=>'A8','custom_so_phong_ngu'=>'12'],
            ],206,['Content-Range'=>'0-3/4']);
        });
        $base='/api/v1/minicrm/admin/apartments';
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.created',2)->assertJsonPath('data.defaulted',2)->assertJsonPath('data.skipped_dev',2);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'S2-0-28-dev','building'=>'A8','floor'=>'0','bedrooms'=>2,'bedrooms_defaulted'=>true,'is_active'=>false]);
        $this->assertDatabaseHas('minicrm_glpi_apartment_snapshots',['remote_code'=>'S2-0-28-dev','glpi_asset_id'=>1040]);
        $this->assertDatabaseMissing('minicrm_apartments',['code'=>'A6dev-1501']);
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.created',0)->assertJsonPath('data.existing',2)->assertJsonPath('data.skipped_dev',2);
        $this->assertDatabaseCount('minicrm_apartments',2);
        $apt=DB::table('minicrm_apartments')->where('code','A6-15-03')->first();
        $this->assertEquals(2,$apt->bedrooms);$this->assertTrue((bool)$apt->bedrooms_defaulted);
        $data=['code'=>$apt->code,'building'=>'A6','floor'=>'15','bedrooms'=>2];
        $this->putJson($base.'/'.$apt->id,$data)->assertOk();
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$apt->id,'bedrooms_defaulted'=>true]);
        $this->putJson($base.'/'.$apt->id,$data+['confirm_bedrooms'=>true])->assertOk();
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$apt->id,'bedrooms_defaulted'=>false]);
    }

    public static function ticketCategoryCases(): array
    {
        return ['unmapped general'=>[null,null,'incident',false], 'apartment incident'=>[1,'apartment','incident',false], 'apartment request'=>[1,'apartment','request',false], 'parking request'=>[2,'parking','request',false], 'resident card request'=>[3,'resident_card','request',false], 'car card request'=>[4,'car_card','request',false], 'parking incident without asset'=>[2,'parking','incident',false], 'resident card incident without asset'=>[3,'resident_card','incident',false], 'car card incident without asset'=>[4,'car_card','incident',false], 'existing parking incident'=>[2,'parking','incident',true], 'defaulted tower'=>[1,'apartment','request',false,'defaulted'], 'ambiguous tower'=>[1,'apartment','request',false,'ambiguous']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ticketCategoryCases')]
    public function test_general_helpdesk_ticket_can_send_without_asset_route_but_keeps_location(?int $remoteCategory,?string $assetKind,string $kind,bool $existingAsset,string $locationMode='matched'): void
    {
        config(['helpdesk.enabled'=>true,'helpdesk.requester_mode'=>'resident','helpdesk.entity_id'=>4,'helpdesk.categories'=>['incident'=>[7=>'Electrical']],'bridge.mock_mode'=>false]);
        $user=\App\Models\User::factory()->create();$user->forceFill(['bridge_subject'=>'test-subject']);
        $this->mock(\App\Services\ZaloMiniAppService::class,fn($m)=>$m->shouldReceive('authenticate')->with('test-zalo-token',null,true)->andReturn(new \App\Services\IdentityLinkResult($user,new \App\Models\ExternalIdentity,false)));
        $this->withToken('test-zalo-token');
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'A6-15-03','building'=>'A6','building_defaulted'=>$locationMode==='defaulted','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_memberships')->insert(['apartment_id'=>$apt,'user_id'=>$user->id,'role'=>'owner','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $title='';$content='';$team=[];$posts=0;
        $schema=fn($fields)=>['requestBody'=>['content'=>['application/json'=>['schema'=>['properties'=>array_fill_keys($fields,['type'=>'string'])]]]]];
        Http::fake(function(Request $r)use(&$title,&$content,&$team,&$posts,$schema,$remoteCategory,$kind,$existingAsset,$assetKind,$locationMode){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            if($path==='/api.php/v3.0/Administration/User/Me')return Http::response(['id'=>42]);
            if($path==='/api.php/v3.0/Administration/User'){
                parse_str(parse_url($r->url(),PHP_URL_QUERY)??'',$query);
                $this->assertSame('username=="zalo-test-subject"',$query['filter']);
                return Http::response([['id'=>31,'username'=>'zalo-test-subject','is_active'=>true,'is_deleted'=>false]],206,['Content-Range'=>'0-0/1']);
            }
            if($path==='/api.php/v3.0/doc.json'){
                $ticket=$schema(['name','content','entity','type','urgency','impact','external_id','date']);
                foreach(['category','location','request_type'] as $field)$ticket['requestBody']['content']['application/json']['schema']['properties'][$field]=['type'=>'object','properties'=>['id'=>['type'=>'integer']]];
                return Http::response(['paths'=>['/Assistance/Ticket'=>['post'=>$ticket],'/Assistance/Ticket/{id}/TeamMember'=>['get'=>[],'post'=>$schema(['type','id','role'])],'/Dropdowns/Location'=>['get'=>[]],'/Dropdowns/RequestType'=>['get'=>[]]]]);
            }
            if($path==='/api.php/v3.0/Dropdowns/Location'){
                $this->assertNotSame('defaulted',$locationMode);
                parse_str(parse_url($r->url(),PHP_URL_QUERY)??'',$query);
                $this->assertSame('name=="Tháp A6"',$query['filter']);
                $rows=[['id'=>22,'name'=>'Tháp A6','entity'=>['id'=>4]]];
                if($locationMode==='ambiguous')$rows[]=['id'=>23,'name'=>'Tháp A6','entity'=>['id'=>4]];
                return Http::response($rows);
            }
            if($path==='/api.php/v3.0/Dropdowns/RequestType'){
                parse_str(parse_url($r->url(),PHP_URL_QUERY)??'',$query);
                $this->assertSame('name=="Helpdesk"',$query['filter']);
                return Http::response([['id'=>1,'name'=>'Helpdesk','is_active'=>true,'is_visible_ticket'=>true]]);
            }
            if($path==='/api.php/v3.0/Assistance/Ticket'&&$r->method()==='POST'){
                $posts++;$title=$r['name'];$content=$r['content'];$this->assertStringContainsString('A6-15-03',$r['content']);
                $this->assertSame($kind==='incident'?1:2,$r['type']);
                $this->assertSame(4,$r['impact']);
                if($locationMode==='matched')$this->assertSame(['id'=>22],$r['location']);
                else $this->assertFalse(isset($r['location']));
                $this->assertSame(['id'=>1],$r['request_type']);
                $this->assertStringContainsString($r['external_id'],$title);
                $this->assertNotSame('resident-supplied',$r['external_id']);
                $this->assertSame(now()->toDateString(),\Illuminate\Support\Carbon::parse($r['date'])->toDateString());
                $this->assertFalse(isset($r['priority']));
                $this->assertFalse(isset($r['status']));
                if($remoteCategory){$this->assertSame(['id'=>$remoteCategory],$r['category']);$this->assertStringContainsString('Danh mục ITIL GLPI',$r['content']);}
                else {$this->assertTrue(!isset($r['category']));$this->assertStringContainsString('GLPI chung',$r['content']);}
                if($kind==='request'&&$assetKind!=='apartment'&&!$existingAsset)$this->assertStringContainsString('yêu cầu cấp mới',$r['content']);
                if($assetKind&&$assetKind!=='apartment'&&!$existingAsset)$this->assertStringContainsString('chưa chọn tài sản cụ thể',$r['content']);
                if($existingAsset)$this->assertStringContainsString('P-01',$r['content']);
                return Http::response(['id'=>41],201);
            }
            if($path==='/api.php/v3.0/Assistance/Ticket/41')return Http::response(['id'=>41,'name'=>$title,'content'=>$content,'entity'=>['id'=>4],'status'=>1]);
            if($path==='/api.php/v3.0/Assistance/Ticket/41/Timeline')return Http::response([]);
            if($path==='/api.php/v3.0/Assistance/Ticket/41/TeamMember'){
                if($r->method()==='POST'){$team[]=['id'=>90,'_type'=>'UserTeamMember','role'=>'requester','user'=>['id'=>31,'username'=>'zalo-test-subject']];return Http::response(null,201);}return Http::response($team);
            }
            $this->fail('Unexpected route '.$path);
        });
        if($assetKind){$category=DB::table('helpdesk_categories')->where('kind',$kind)->where('asset_kind',$assetKind)->value('id');DB::table('helpdesk_categories')->where('id',$category)->update(['glpi_id'=>$remoteCategory]);}
        else $category=DB::table('helpdesk_categories')->insertGetId(['kind'=>$kind,'glpi_id'=>null,'is_local'=>true,'label'=>'Electrical','is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $payload=['request_key'=>(string)\Illuminate\Support\Str::uuid(),'kind'=>$kind,'category_id'=>\App\Helpdesk\Categories::LOCAL_BASE+$category,'urgency'=>3,'impact'=>4,'title'=>'Leak','description'=>'Water leak','apartment_id'=>$apt,'priority'=>5,'status'=>6,'external_id'=>'resident-supplied','locations_id'=>999,'requesttypes_id'=>999,'assigned_to'=>13];
        if($existingAsset){
            config(['minicrm.glpi_asset_types.parking'=>GlpiAssetSchema::TYPES['parking']]);
            $space=DB::table('minicrm_parking_spaces')->insertGetId(['apartment_id'=>$apt,'code'=>'P-01','created_at'=>now(),'updated_at'=>now()]);
            $payload+=['asset_kind'=>'parking','asset_local_id'=>$space];
        }
        $ticketId=$this->postJson('/api/v1/helpdesk/tickets',$payload)->assertCreated()->assertJsonPath('data.sync_state','synced')->assertJsonPath('data.ticket_number',41)->assertJsonPath('data.impact',4)->assertJsonPath('data.tower',$locationMode==='defaulted'?null:'Tháp A6')->json('data.id');
        $description=$this->getJson('/api/v1/helpdesk/tickets/'.$ticketId)->assertOk()->json('data.description');
        $this->assertStringContainsString('Water leak',$description);
        $this->assertStringNotContainsString('GLPI',$description);
        $this->postJson('/api/v1/helpdesk/tickets',$payload)->assertOk();$this->assertSame(1,$posts);
        $this->postJson('/api/v1/helpdesk/tickets',array_replace($payload,['impact'=>2]))->assertConflict();
        $this->assertDatabaseHas('helpdesk_tickets',['apartment_id'=>$apt,'glpi_id'=>41,'glpi_apartment_asset_id'=>null,'sync_state'=>'synced']);
        if($assetKind&&$assetKind!=='apartment'&&!$existingAsset){
            $this->assertDatabaseHas('helpdesk_tickets',['apartment_id'=>$apt,'asset_kind'=>null,'asset_local_id'=>null,'glpi_target_asset_id'=>null,'glpi_id'=>41]);
            $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'catalog@example.test','password'=>'password']),'backend_admin');
            $this->getJson('/api/v1/minicrm/admin/tickets?asset_kind='.$assetKind)->assertOk()
                ->assertJsonCount(1,'data')->assertJsonPath('data.0.asset_kind',$assetKind)->assertJsonPath('data.0.asset_code',null);
        }
    }

    public static function oauthMeCases(): array
    {
        return ['resident closes'=>[false,'resident'],'admin solves and closes'=>[true,'solve'],'admin rejects'=>[false,'reject'],'GLPI ignores rejection'=>[true,'unconfirmed']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('oauthMeCases')]
    public function test_helpdesk_uses_current_oauth_account_without_resident_user_lookup(bool $meDenied,string $resolution): void
    {
        config(['helpdesk.enabled'=>true,'helpdesk.requester_mode'=>'service','helpdesk.entity_id'=>4,'bridge.mock_mode'=>false]);
        $user=\App\Models\User::factory()->create();
        $this->mock(\App\Services\ZaloMiniAppService::class,fn($m)=>$m->shouldReceive('authenticate')->with('test-zalo-token',null,true)->andReturn(new \App\Services\IdentityLinkResult($user,new \App\Models\ExternalIdentity,false)));
        $this->withToken('test-zalo-token');
        $category=DB::table('helpdesk_categories')->insertGetId(['kind'=>'incident','glpi_id'=>null,'is_local'=>true,'label'=>'Common','is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $title='';$status=1;$validation=1;$updates=0;
        $schema=['requestBody'=>['content'=>['application/json'=>['schema'=>['properties'=>array_fill_keys(['name','content','entity','type','urgency'],['type'=>'string'])]]]]];
        Http::fake(function(Request $r)use(&$title,&$status,&$validation,&$updates,$schema,$user,$meDenied,$resolution){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            if($path==='/api.php/v3.0/Administration/User/Me')return $meDenied?Http::response(['status'=>'ERROR_RIGHT_MISSING'],403):Http::response(['id'=>42,'username'=>'api-user']);
            if($meDenied&&$path==='/api.php/v3.0/Administration/User'){
                parse_str(parse_url($r->url(),PHP_URL_QUERY)??'',$query);
                $this->assertSame('username=="api-user"',$query['filter']);
                return Http::response([['id'=>42,'username'=>'api-user','is_active'=>true,'is_deleted'=>false]]);
            }
            if($path==='/api.php/v3.0/doc.json')return Http::response(['paths'=>['/Assistance/Ticket'=>['post'=>$schema],'/Assistance/Ticket/{id}'=>['patch'=>['requestBody'=>['content'=>['application/json'=>['schema'=>['properties'=>['status'=>['type'=>'integer'],'global_validation'=>['type'=>'integer']]]]]]]]]]);
            if($path==='/api.php/v3.0/Assistance/Ticket'&&$r->method()==='POST'){
                $title=$r['name'];$this->assertStringContainsString('MiniCRM #'.$user->id,$r['content']);return Http::response(['id'=>41],201);
            }
            if($path==='/api.php/v3.0/Assistance/Ticket/41'){
                if($r->method()==='PATCH'){
                    $this->assertTrue($r->hasHeader('GLPI-Entity','4'));
                    $expected=$status===1?['status'=>2]:($resolution==='solve'&&$status===2?['status'=>5]:['status'=>6]);
                    if($status!==1&&in_array($resolution,['reject','unconfirmed'],true)&&$validation===1)$expected=['global_validation'=>4];
                    $this->assertSame($expected,$r->data());$status=$r['status']??$status;
                    if(isset($r['global_validation'])&&$resolution!=='unconfirmed')$validation=$r['global_validation'];
                    $updates++;return Http::response([],200);
                }
                return Http::response(['id'=>41,'name'=>$title,'entity'=>['id'=>4],'status'=>['id'=>$status],'global_validation'=>$validation]);
            }
            if($path==='/api.php/v3.0/Assistance/Ticket/41/TeamMember')return Http::response([['type'=>'User','id'=>42,'role'=>'requester']]);
            $this->fail('Unexpected route '.$path);
        });
        $id=$this->postJson('/api/v1/helpdesk/tickets',['request_key'=>(string)\Illuminate\Support\Str::uuid(),'kind'=>'incident','category_id'=>\App\Helpdesk\Categories::LOCAL_BASE+$category,'urgency'=>3,'title'=>'Leak','description'=>'Water leak'])->assertCreated()->assertJsonPath('data.ticket_number',41)->json('data.id');
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'user_id'=>$user->id,'requester_id'=>42,'requester_mode'=>'service','sync_state'=>'synced']);
        if(!$meDenied)Http::assertNotSent(fn(Request $r)=>parse_url($r->url(),PHP_URL_PATH)==='/api.php/v3.0/Administration/User');
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'accept@example.test','password'=>'password']),'backend_admin');
        $path='/api/v1/minicrm/admin/helpdesk/tickets/'.$id.'/accept';
        $this->postJson($path)->assertOk()->assertJsonPath('data.accepted',true)->assertJsonPath('data.status',2);
        $this->postJson($path)->assertOk()->assertJsonPath('data.accepted',true);
        $this->assertSame(1,$updates);
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'remote_status'=>2]);
        $adminStatus='/api/v1/minicrm/admin/helpdesk/tickets/'.$id.'/status';
        if($resolution==='solve'){
            $this->postJson($adminStatus,['action'=>'solve'])->assertOk()->assertJsonPath('data.status',5)->assertJsonPath('data.updated',true);
            $this->postJson($adminStatus,['action'=>'close'])->assertOk()->assertJsonPath('data.status',6)->assertJsonPath('data.progress','done');
            $this->postJson($adminStatus,['action'=>'close'])->assertOk()->assertJsonPath('data.updated',true);
            $this->assertSame(3,$updates);
        }elseif($resolution==='reject'){
            $this->postJson($adminStatus,['action'=>'reject'])->assertOk()->assertJsonPath('data.status',6)->assertJsonPath('data.progress','rejected');
            $this->postJson($adminStatus,['action'=>'reject'])->assertOk()->assertJsonPath('data.updated',true);
            $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'remote_validation'=>4]);
            $this->assertSame(3,$updates);
            return;
        }elseif($resolution==='unconfirmed'){
            $this->postJson($adminStatus,['action'=>'reject'])->assertStatus(202)->assertJsonPath('data.updated',false);
            $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'remote_validation'=>1,'remote_status'=>2]);
            $this->assertSame(2,$updates);
            return;
        }else{
            $this->postJson('/api/v1/helpdesk/tickets/'.$id.'/close')->assertOk()->assertJsonPath('data.status',6)->assertJsonPath('data.progress','done');
            $this->postJson('/api/v1/helpdesk/tickets/'.$id.'/close')->assertOk()->assertJsonPath('data.status',6);
            $this->assertSame(2,$updates);
        }
        $this->getJson('/api/v1/helpdesk/request-feed?status=done')->assertOk()->assertJsonPath('data.0.can_close',false);
        $this->assertDatabaseHas('helpdesk_tickets',['id'=>$id,'remote_status'=>6]);
    }

    public function test_me_permission_fallback_rejects_missing_ambiguous_or_inactive_accounts(): void
    {
        $rows=[];
        Http::fake(function(Request $r)use(&$rows){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            if($path==='/api.php/v3.0/Administration/User/Me')return Http::response(['status'=>'ERROR_RIGHT_MISSING'],403);
            if($path==='/api.php/v3.0/Administration/User')return Http::response($rows);
            $this->fail('Unexpected route '.$path);
        });
        foreach([[],[['id'=>5,'username'=>'someone-else','is_active'=>true]],[['id'=>5,'username'=>'api-user','is_active'=>false]],[['id'=>5,'username'=>'api-user','is_active'=>true],['id'=>6,'username'=>'api-user','is_active'=>true]]] as $rows){
            try{GlpiClient::configured()->authenticatedUserId();$this->fail('Unverified OAuth user must not be selected');}
            catch(GlpiApiException $e){$this->assertStringContainsString('could not be uniquely verified',$e->getMessage());}
        }
        $rows=[['id'=>42,'username'=>'api-user','is_active'=>true]];
        try{GlpiClient::configured()->authenticatedUserId(99);$this->fail('Wrong approver must not be accepted');}
        catch(GlpiApiException $e){
            $this->assertStringContainsString('GLPI OAuth user ID 42 does not match configured approver ID 99',$e->getMessage());
            $this->assertStringContainsString('MINICRM_GLPI_APPROVER_ID=42 or 0',$e->getMessage());
        }
        $this->assertSame(42,GlpiClient::configured()->authenticatedUserId(0));
        $this->assertSame(42,GlpiClient::configured()->authenticatedUserId(42));
    }

    public function test_me_fallback_does_not_mask_authentication_or_unrelated_errors(): void
    {
        Http::fake(function(Request $r){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            if($path==='/api.php/v3.0/Administration/User/Me')return Http::response(['status'=>'ERROR_RIGHT_MISSING'],401);
            $this->fail('Unexpected route '.$path);
        });
        try{GlpiClient::configured()->authenticatedUserId();$this->fail('401 must stop');}
        catch(GlpiApiException $e){$this->assertSame(401,$e->httpStatus);}
        Http::assertNotSent(fn(Request $r)=>parse_url($r->url(),PHP_URL_PATH)==='/api.php/v3.0/Administration/User');
    }

    public function test_bulk_clone_imports_missing_locations_and_fills_only_provisional_fields_on_retry(): void
    {
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'locations@example.test','password'=>'password']),'backend_admin');
        $rows=[
            ['id'=>7,'name'=>'P2-2-01','entity'=>['id'=>4],'custom_thap'=>'4','custom_dien_tich_thong_thuy'=>78.5],
            ['id'=>8,'name'=>'S2-0-01','entity'=>['id'=>4]],
            ['id'=>950,'name'=>'P2-2-02','entity'=>['id'=>4]],
            ['id'=>951,'name'=>'ROOM-UNKNOWN','entity'=>['id'=>4]],
        ];
        Http::fake(function(Request $r)use(&$rows){
            if(parse_url($r->url(),PHP_URL_PATH)==='/api.php/token')return $this->token($r);
            return Http::response($rows,206,['Content-Range'=>'0-3/4']);
        });
        $base='/api/v1/minicrm/admin/apartments';
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.created',4)->assertJsonPath('data.skipped',0)->assertJsonPath('data.location_defaulted',4);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'P2-2-01','building'=>'P2','floor'=>'2','bedrooms'=>2,'building_defaulted'=>true,'floor_defaulted'=>false,'is_active'=>false]);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'S2-0-01','building'=>'S2','floor'=>'0','building_defaulted'=>true,'is_active'=>false]);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'ROOM-UNKNOWN','building'=>'Chưa xác định','floor'=>'Chưa xác định','building_defaulted'=>true,'floor_defaulted'=>true]);
        $manual=DB::table('minicrm_apartments')->where('code','P2-2-02')->first();
        $this->putJson($base.'/'.$manual->id,['code'=>$manual->code,'building'=>'A7','floor'=>'2','bedrooms'=>3,'confirm_location'=>true,'confirm_bedrooms'=>true])->assertOk();
        $rows[0]['custom_thap']='A8';unset($rows[0]['custom_dien_tich_thong_thuy']);$rows[0]['custom_dien_tich_tim_tuong']=90;
        $rows[2]['custom_thap']='A8';
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.created',0)->assertJsonPath('data.existing',4)->assertJsonPath('data.skipped',0)->assertJsonPath('data.location_updated',1)->assertJsonPath('data.location_defaulted',2);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'P2-2-01','building'=>'A8','building_defaulted'=>false,'bedrooms'=>2,'bedrooms_defaulted'=>true]);
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$manual->id,'building'=>'A7','building_defaulted'=>false,'bedrooms'=>3,'bedrooms_defaulted'=>false]);
        $snapshot=DB::table('minicrm_glpi_apartment_snapshots')->where('glpi_asset_id',7)->first();
        $fields=json_decode($snapshot->fields,true);
        $this->assertEquals(78.5,$fields['dien_tich_thong_thuy']);$this->assertEquals(90,$fields['dien_tich_tim_tuong']);$this->assertSame('A8',$fields['thap']);
        $this->assertDatabaseCount('minicrm_apartments',4);
        $this->getJson($base.'?bedrooms_defaulted=1')->assertOk()->assertJsonCount(3,'data');
    }

    public function test_explicit_assigned_profile_and_entity_are_sent_and_403_is_sanitized(): void
    {
        config(['services.glpi.hl_profile_id'=>'9','minicrm.glpi_entity_id'=>0]);
        Http::fake(function(Request $r){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            $this->assertSame('/api.php/v3.0/Assets/Custom/CanHo',$path);
            $this->assertTrue($r->hasHeader('GLPI-Profile','9'));
            $this->assertTrue($r->hasHeader('GLPI-Entity','0'));
            return Http::response(['status'=>'ERROR_RIGHT_MISSING','detail'=>'private-password fake-oauth-token'],403);
        });
        $this->artisan('minicrm:check-glpi-apartments')
            ->expectsOutput('Configured entity ID: 0')
            ->expectsOutput('Configured High-Level profile: 9')
            ->expectsOutput('GLPI High-Level GET /Assets/Custom/CanHo HTTP 403 ERROR_RIGHT_MISSING (profile 9, entity 0). Check API endpoint, profile and entity permissions.')
            ->assertExitCode(1);
        Http::assertNotSent(fn(Request $r)=>str_contains($r->url(),'apirest.php'));
    }

    public function test_oauth_requester_and_ticket_link_use_documented_capabilities_when_available(): void
    {
        $team=[];$items=[];$title='Test ticket';
        $schema=fn($fields)=>['requestBody'=>['content'=>['application/json'=>['schema'=>['properties'=>array_fill_keys($fields,['type'=>'string'])]]]]];
        Http::fake(function(Request $r)use(&$team,&$items,$schema,$title){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/api.php/token')return $this->token($r);
            if($path==='/api.php/v3.0/Administration/User/Me')return Http::response(['id'=>42]);
            if($path==='/api.php/v3.0/doc.json')return Http::response(['paths'=>[
                '/Assistance/Ticket'=>['post'=>$schema(['name','content','entity','type'])],
                '/Assistance/Ticket/{id}/TeamMember'=>['get'=>[],'post'=>$schema(['type','id','role'])],
                '/Assistance/Ticket/{id}/Item'=>['get'=>[],'post'=>$schema(['itemtype','items_id'])],
            ]]);
            if($path==='/api.php/v3.0/Assistance/Ticket'&&$r->method()==='POST'){
                $this->assertSame($title,$r['name']);$this->assertSame(4,$r['entity']);$this->assertFalse(isset($r['input']));return Http::response(['id'=>41],201);
            }
            if($path==='/api.php/v3.0/Assistance/Ticket/41')return Http::response(['id'=>41,'name'=>$title,'entity'=>['id'=>4],'status'=>1]);
            if($path==='/api.php/v3.0/Assistance/Ticket/41/TeamMember'){
                if($r->method()==='POST'){$this->assertSame(31,$r['id']);$this->assertSame('requester',$r['role']);$team[]=['id'=>31,'type'=>'User','role'=>'requester'];return Http::response(null,201);}return Http::response($team);
            }
            if($path==='/api.php/v3.0/Assistance/Ticket/41/Item'){
                if($r->method()==='POST'){$this->assertSame(775,$r['items_id']);$this->assertSame(GlpiAssetSchema::TYPES['apartment'],$r['itemtype']);$items[]=['items_id'=>775,'itemtype'=>$r['itemtype']];return Http::response(['id'=>87],201);}return Http::response($items);
            }
            $this->fail('Unexpected route '.$path);
        });
        $client=GlpiClient::configured();$client->assertTicketCapabilities(31,775);
        $id=$client->createItem('Ticket',['name'=>$title,'content'=>'Test','entities_id'=>4,'type'=>1,'_users_id_requester'=>31]);
        $this->assertSame(41,$id);
        $client->ensureTicketRequester(41,31,4,$title);
        $client->ensureTicketRequester(41,31,4,$title);
        $client->ensureTicketApartment(41,775);
        $client->ensureTicketApartment(41,775);
        $this->assertCount(1,$team);$this->assertCount(1,$items);
        $this->assertNotNull($client->helpdeskSnapshot(41,31,4));
        $this->assertCount(1,Http::recorded(fn(Request $r)=>str_ends_with($r->url(),'/token'))); // reuse OAuth token
    }
}
