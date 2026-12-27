<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Http\Client\Request;
use Tests\TestCase;

final class AdminTicketTrashTest extends TestCase
{
    use RefreshDatabase;
    public function test_trash_verified_glpi_ticket_and_demo_without_purging_or_losing_history(): void
    {
        config(['auth.backend_admin.enabled'=>true,'services.glpi.base_url'=>'http://glpi_web','services.glpi.user_token'=>'fake-user','services.glpi.app_token'=>'fake-app','helpdesk.enabled'=>true,'bridge.mock_mode'=>false]);
        $admin=BackendAdmin::forceCreate(['id'=>1,'email'=>'trash@example.test','password'=>'password']);
        $this->actingAs($admin,'backend_admin');$user=User::factory()->create();
        $base=['user_id'=>$user->id,'payload_hash'=>str_repeat('a',64),'requester_id'=>31,'entity_id'=>0,'kind'=>'incident','category_id'=>7,'urgency'=>3,'title'=>'Leak','location'=>'test','created_at'=>now(),'updated_at'=>now()];
        $id=(string)Str::uuid();$demo=(string)Str::uuid();
        DB::table('helpdesk_tickets')->insert([$base+['id'=>$id,'request_key'=>(string)Str::uuid(),'sync_state'=>'synced','glpi_id'=>41,'remote_status'=>6,'demo_status'=>null],$base+['id'=>$demo,'request_key'=>(string)Str::uuid(),'sync_state'=>'demo','glpi_id'=>null,'remote_status'=>null,'demo_status'=>6]]);
        $wrong=true;$deletes=0;
        Http::preventStrayRequests();Http::fake(function(Request $r)use($id,&$wrong,&$deletes){
            $path=parse_url($r->url(),PHP_URL_PATH);
            if(str_ends_with($path,'/initSession'))return Http::response(['session_token'=>'fake-session']);
            if(str_ends_with($path,'/killSession'))return Http::response([]);
            if(str_ends_with($path,'/Ticket/41')&&$r->method()==='DELETE'){$deletes++;$this->assertSame('force_purge=0',parse_url($r->url(),PHP_URL_QUERY));return Http::response('',204);}
            if(str_ends_with($path,'/Ticket/41'))return Http::response(['name'=>'[MiniApp '.$id.'] Leak','entities_id'=>0,'is_deleted'=>0]);
            if(str_ends_with($path,'/Ticket/41/Ticket_User'))return Http::response([['tickets_id'=>41,'users_id'=>$wrong?999:31,'type'=>1]]);
            $this->fail('Unexpected GLPI endpoint '.$path);
        });
        $api='/api/v1/minicrm/admin/tickets';
        $this->postJson($api.'/trash',['reference'=>'helpdesk:'.$id])->assertConflict();$this->assertSame(0,$deletes);
        $this->getJson($api)->assertOk()->assertJsonCount(2,'data');
        $wrong=false;
        $this->postJson($api.'/trash',['reference'=>'helpdesk:'.$id])->assertOk()->assertJsonPath('data.glpi_trashed',true);
        $this->postJson($api.'/trash',['reference'=>'helpdesk:'.$id])->assertOk();$this->assertSame(1,$deletes);
        $this->postJson($api.'/trash',['reference'=>'helpdesk:'.$demo])->assertOk()->assertJsonPath('data.glpi_trashed',false);
        $this->getJson($api)->assertOk()->assertJsonCount(0,'data');
        $this->assertDatabaseCount('helpdesk_tickets',2);$this->assertDatabaseCount('minicrm_ticket_trash',2);
        $this->mock(\App\Services\ZaloMiniAppService::class,fn($m)=>$m->shouldReceive('authenticate')->with('test-zalo-token',null,true)->andReturn(new \App\Services\IdentityLinkResult($user,new \App\Models\ExternalIdentity,false)));
        $this->withToken('test-zalo-token')->getJson('/api/v1/helpdesk/tickets')->assertOk()->assertJsonCount(0,'data');
        $this->getJson('/api/v1/helpdesk/tickets/'.$id)->assertNotFound();
    }

    public function test_clone_exact_dev_asset_and_retire_only_old_dev_apartments(): void
    {
        config(['auth.backend_admin.enabled'=>true,'minicrm.glpi_entity_id'=>0,'minicrm.glpi_asset_types.apartment'=>\App\MiniCrm\Services\GlpiAssetSchema::TYPES['apartment'],'services.glpi.base_url'=>'http://glpi_web','services.glpi.user_token'=>'fake-user','services.glpi.app_token'=>'fake-app']);
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'dev@example.test','password'=>'password']),'backend_admin');
        foreach(['A6dev-1501','A6dev-1502','A6dev-1503','A6-1503'] as $code)DB::table('minicrm_apartments')->insert(['code'=>$code,'building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_apartments')->insert(['code'=>'S2-0-28','building'=>'A8','floor'=>'0','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $wrong=true;
        Http::preventStrayRequests();Http::fake(function(Request $r)use(&$wrong){
            $path=rawurldecode(parse_url($r->url(),PHP_URL_PATH));
            if(str_ends_with($path,'/initSession'))return Http::response(['session_token'=>'fake-session']);
            if(str_ends_with($path,'/killSession'))return Http::response([]);
            if(str_ends_with($path,'/search/Glpi\\CustomAsset\\CanHoAsset'))return Http::response(['totalcount'=>1,'data'=>[['2'=>$wrong?1022:1040]]]);
            if(str_ends_with($path,'/Glpi\\CustomAsset\\CanHoAsset/1022'))return Http::response(['name'=>'S2-0-28','id'=>1022,'entities_id'=>0,'custom_thap'=>4,'custom_so_phong_ngu'=>0,'custom_dien_tich_thong_thuy'=>0]);
            if(str_ends_with($path,'/Glpi\\CustomAsset\\CanHoAsset/1040'))return Http::response(['name'=>$wrong?'S2-0-28':'S2-0-28-dev','id'=>$wrong?1022:1040,'entities_id'=>0,'custom_thap'=>4,'custom_so_phong_ngu'=>12,'custom_dien_tich_thong_thuy'=>0]);
            $this->fail('Unexpected GLPI endpoint '.$path);
        });
        $path='/api/v1/minicrm/admin/apartments/clone-glpi-dev';
        $this->postJson($path,['bedrooms'=>2])->assertConflict();
        $this->assertDatabaseMissing('minicrm_apartments',['code'=>'S2-0-28-dev']);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'A6dev-1501','is_active'=>true]);
        $wrong=false;
        $this->postJson($path,['bedrooms'=>2])->assertOk()->assertJsonPath('data.code','S2-0-28-dev')->assertJsonCount(3,'data.retired');
        $this->postJson($path,['bedrooms'=>2])->assertOk()->assertJsonPath('data.created',false);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'S2-0-28-dev','building'=>'A8','floor'=>'0','bedrooms'=>2,'is_active'=>false]);
        $this->assertDatabaseHas('minicrm_glpi_apartment_snapshots',['code'=>'S2-0-28-dev','remote_code'=>'S2-0-28-dev','glpi_asset_id'=>1040]);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'A6-1503','is_active'=>true]);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'S2-0-28','is_active'=>true]);
        foreach(['A6dev-1501','A6dev-1502','A6dev-1503'] as $code)$this->assertDatabaseHas('minicrm_apartments',['code'=>$code,'is_active'=>false]);
        Http::assertNotSent(fn(Request $r)=>$r->method()!=='GET');
    }
    public function test_clone_apartment_by_id_previews_fields_is_idempotent_and_never_changes_glpi(): void
    {
        config(['auth.backend_admin.enabled'=>true,'minicrm.glpi_entity_id'=>0,'minicrm.glpi_asset_types.apartment'=>\App\MiniCrm\Services\GlpiAssetSchema::TYPES['apartment'],'services.glpi.base_url'=>'http://glpi_web','services.glpi.user_token'=>'fake-user','services.glpi.app_token'=>'fake-app']);
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'clone@example.test','password'=>'password']),'backend_admin');
        $valid=true;$apiError=false;
        Http::preventStrayRequests();Http::fake(function(Request $r)use(&$valid,&$apiError){
            $path=rawurldecode(parse_url($r->url(),PHP_URL_PATH));
            if(str_ends_with($path,'/initSession'))return $apiError?Http::response(['ERROR_API_DISABLED','private remote message'],400):Http::response(['session_token'=>'fake-session']);
            if(str_ends_with($path,'/killSession'))return Http::response([]);
            if(str_ends_with($path,'/Glpi\\CustomAsset\\CanHoAsset/775'))return Http::response(['name'=>'A6-15-03','id'=>775,'entities_id'=>$valid?0:1,'custom_thap'=>'A6','custom_so_phong_ngu'=>'3PN','custom_dien_tich_thong_thuy'=>90,'users_id'=>999]);
            $this->fail('Unexpected GLPI endpoint '.$path);
        });
        $base='/api/v1/minicrm/admin/apartments';
        $this->getJson($base.'/glpi-preview?reference=775')->assertOk()->assertJsonPath('data.building','A6')->assertJsonPath('data.floor','15')->assertJsonPath('data.bedrooms',3)->assertJsonPath('data.bedrooms_defaulted',false)->assertJsonPath('data.fields.so_phong_ngu','3PN')->assertJsonMissingPath('data.fields.users_id');
        $this->assertDatabaseCount('minicrm_apartments',0);
        $body=['glpi_asset_id'=>775,'code'=>'A6-15-03'];
        $this->postJson($base.'/clone-glpi',$body)->assertOk()->assertJsonPath('data.created',true);
        $this->postJson($base.'/clone-glpi',$body)->assertOk()->assertJsonPath('data.created',false);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'A6-15-03','building'=>'A6','floor'=>'15','bedrooms'=>3,'bedrooms_defaulted'=>false,'is_active'=>false]);
        $this->assertDatabaseCount('minicrm_apartments',1);
        $this->assertDatabaseCount('minicrm_memberships',0);
        $valid=false;
        $this->postJson($base.'/clone-glpi',$body)->assertConflict();
        $apiError=true;
        $this->getJson($base.'/glpi-preview?reference=775')->assertUnprocessable()->assertJsonPath('message','GLPI initSession · GLPI trả HTTP 400 (ERROR_API_DISABLED). REST API V1 GLPI chưa được bật. Kiểm tra cấu hình API của GLPI.');
        Http::assertNotSent(fn(Request $r)=>$r->method()!=='GET');
    }

}
