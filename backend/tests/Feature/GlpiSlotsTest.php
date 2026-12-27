<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Request;
use Tests\TestCase;

final class GlpiSlotsTest extends TestCase
{
    use RefreshDatabase;

    public function test_slots_are_derived_from_apartment_and_exact_glpi_codes_without_writes(): void
    {
        config(['auth.backend_admin.enabled'=>true,'minicrm.glpi_entity_id'=>0,'minicrm.glpi_asset_types.apartment'=>'Computer','minicrm.glpi_asset_types.parking'=>'','minicrm.glpi_asset_types.resident_card'=>'','minicrm.glpi_asset_types.car_card'=>'','services.glpi.base_url'=>'http://glpi_web','services.glpi.user_token'=>'fake-user','services.glpi.app_token'=>'fake-app']);
        $admin=BackendAdmin::forceCreate(['id'=>1,'email'=>'slots@example.test','password'=>'test-password']);
        $this->actingAs($admin,'backend_admin');
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'1503','building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $user=User::factory()->create(['name'=>'Owner']);
        $subject='aabbccdd-1234-4567-8abc-001122334455';
        $user->forceFill(['bridge_subject'=>$subject])->save();
        $member=DB::table('minicrm_memberships')->insertGetId(['apartment_id'=>$apt,'user_id'=>$user->id,'status'=>'active','role'=>'owner','created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_parking_spaces')->insert(['apartment_id'=>$apt,'code'=>'P-1503','created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_cards')->insert(['membership_id'=>$member,'type'=>'resident','code'=>'R-1503','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();
        $relations=[];
        Http::fake(function(Request $r)use($subject,&$relations){
            $p=parse_url($r->url(),PHP_URL_PATH);
            if(str_ends_with($p,'/initSession'))return Http::response(['session_token'=>'fake-session']);
            if(str_ends_with($p,'/killSession'))return Http::response([]);
            if(str_ends_with($p,'/search/Group'))return Http::response(['totalcount'=>1,'data'=>[['2'=>51]]]);
            if(str_ends_with($p,'/Group/51/Group_User'))return Http::response($relations);
            if(str_ends_with($p,'/Group_User') && $r->method()==='POST'){
                $this->assertSame(['groups_id'=>51,'users_id'=>31,'is_manager'=>0,'is_userdelegate'=>0,'is_dynamic'=>0],$r['input']);
                $relations[]=['id'=>151,'groups_id'=>51,'users_id'=>31];
                return Http::response(['id'=>151],201);
            }
            if(str_ends_with($p,'/Group/51'))return Http::response(['id'=>51,'name'=>'1503','entities_id'=>0]);
            if(str_ends_with($p,'/search/User'))return Http::response(['totalcount'=>1,'data'=>[['2'=>31]]]);
            if(str_ends_with($p,'/User/31'))return Http::response(['id'=>31,'name'=>'zalo-'.$subject,'is_active'=>1,'is_deleted'=>0]);
            if(str_ends_with($p,'/search/Computer'))return Http::response(['totalcount'=>2,'data'=>[['2'=>81],['2'=>82]]]);
            if(str_ends_with($p,'/Computer/81'))return Http::response(['id'=>81,'name'=>'1503','entities_id'=>0]);
            if(str_ends_with($p,'/Computer/82'))return Http::response(['id'=>82,'name'=>'1503','entities_id'=>0]);
            $this->fail('Unexpected API call: '.$p);
        });
        $path='/api/v1/minicrm/admin/apartments/'.$apt.'/glpi-slots';
        $this->getJson($path)->assertOk()->assertJsonPath('data.apartment.code','1503')->assertJsonPath('data.department.members.0.user_id',$user->id)->assertJsonCount(4,'data.resident_cards')->assertJsonPath('data.resident_cards.0.code','R-1503')->assertJsonPath('data.resident_cards.1.remote_state','empty')->assertJsonCount(2,'data.parking.0.cards');
        Http::assertNothingSent();
        $this->postJson($path.'/compare')->assertOk()->assertJsonPath('data.department.remote_id',51)->assertJsonPath('data.department.members.0.remote_state','ready_to_add')->assertJsonPath('data.department.members.0.remote_user_id',31)->assertJsonPath('data.apartment.remote_state','ambiguous')->assertJsonPath('data.apartment.remote_id',null)->assertJsonPath('data.resident_cards.0.remote_state','type_unconfigured');
        Http::assertNotSent(fn(Request $r)=>$r->method()!=='GET');
        $this->postJson($path.'/department-members')->assertConflict()->assertJsonPath('message','glpi_department_write_disabled');
        config(['minicrm.glpi_department_write_enabled'=>true]);
        DB::table('minicrm_settings')->where('id',1)->update(['helpdesk_demo_enabled'=>true]);
        $this->postJson($path.'/department-members')->assertConflict()->assertJsonPath('message','glpi_department_demo_active');
        DB::table('minicrm_settings')->where('id',1)->update(['helpdesk_demo_enabled'=>false]);
        $this->postJson($path.'/department-members',['group_id'=>999,'user_id'=>999])->assertOk()->assertJsonPath('data.added',1)->assertJsonPath('data.department.members.0.remote_state','in_group');
        $this->postJson($path.'/department-members')->assertOk()->assertJsonPath('data.added',0);
        $this->assertCount(1,$relations);
    }

    public function test_actual_custom_asset_schema_parent_links_and_resident_projection(): void
    {
        config(['auth.backend_admin.enabled'=>true,'minicrm.glpi_entity_id'=>0,'minicrm.glpi_asset_types'=>\App\MiniCrm\Services\GlpiAssetSchema::TYPES,'services.glpi.base_url'=>'http://glpi_web','services.glpi.user_token'=>'fake-user','services.glpi.app_token'=>'fake-app']);
        $admin=BackendAdmin::forceCreate(['id'=>1,'email'=>'schema@example.test','password'=>'test-password']);
        $this->actingAs($admin,'backend_admin');
        DB::table('minicrm_settings')->where('id',1)->update(['is_active'=>true]);
        $apt=DB::table('minicrm_apartments')->insertGetId(['code'=>'1503','building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $user=User::factory()->create();
        $member=DB::table('minicrm_memberships')->insertGetId(['apartment_id'=>$apt,'user_id'=>$user->id,'role'=>'owner','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        DB::table('minicrm_cards')->insert(['membership_id'=>$member,'type'=>'resident','code'=>'R-BAD','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $rows=[
            'CanHoAsset'=>[1008=>['id'=>1008,'name'=>'A6-15-03','entities_id'=>0,'custom_thap'=>2,'custom_so_phong_ngu'=>5,'custom_dien_tich_thong_thuy'=>78.5,'custom_so_phieu_bieu_quyet'=>1]],
            'OXeOtoAsset'=>[201=>['id'=>201,'name'=>'P-01','entities_id'=>0,'custom_can_ho'=>1008,'custom_dien_tich'=>12]],
            'TheCuDanAsset'=>[301=>['id'=>301,'name'=>'R-BAD','entities_id'=>0,'custom_can_ho'=>1009,'custom_ho_ten_chu_the'=>'Other apartment','custom_hinh_anh_faceid'=>'PRIVATE'],302=>['id'=>302,'name'=>'R-GOOD','entities_id'=>0,'custom_can_ho'=>1008,'custom_ho_ten_chu_the'=>'Owner','custom_hinh_anh_faceid'=>'PRIVATE']],
            'TheOtoAsset'=>[401=>['id'=>401,'name'=>'CAR-01','entities_id'=>0,'custom_o_xe'=>201]],
        ];
        Http::preventStrayRequests();
        Http::fake(function(Request $r)use($rows){
            $path=rawurldecode(parse_url($r->url(),PHP_URL_PATH));
            if(str_ends_with($path,'/initSession'))return Http::response(['session_token'=>'fake-session']);
            if(str_ends_with($path,'/killSession'))return Http::response([]);
            if(str_ends_with($path,'/search/Group'))return Http::response(['totalcount'=>0,'data'=>[]]);
            if(!preg_match('~/(search/|listSearchOptions/)?Glpi\\\\CustomAsset\\\\([A-Za-z]+Asset)(?:/(\d+))?$~',$path,$m))$this->fail('Unexpected API call: '.$path);
            $kind=$m[2];$list=$rows[$kind];$rel=$kind==='TheOtoAsset'?'custom_o_xe':'custom_can_ho';
            if($m[1]==='listSearchOptions/')return Http::response(['817'=>['field'=>$rel]]);
            parse_str(parse_url($r->url(),PHP_URL_QUERY)??'',$q);
            if($m[1]==='search/'){
                $c=$q['criteria'][0];$matches=array_filter($list,fn($row)=>(int)$c['field']===817?(string)($row[$rel]??'')===(string)$c['value']:$row['name']===$c['value']);
                return Http::response(['totalcount'=>count($matches),'data'=>array_values(array_map(fn($row)=>['2'=>$row['id']],$matches))]);
            }
            $row=$list[(int)$m[3]];
            if($kind==='CanHoAsset'&&!empty($q['expand_dropdowns'])){$row['custom_thap']='A6';$row['custom_so_phong_ngu']='2PN';}
            return Http::response($row);
        });
        $path='/api/v1/minicrm/admin/apartments/'.$apt.'/glpi-slots';
        $this->postJson($path.'/compare')->assertOk()->assertJsonPath('data.apartment.lookup_code','A6-15-03')->assertJsonPath('data.apartment.remote_id',1008)->assertJsonPath('data.apartment.fields.so_phong_ngu','2PN')->assertJsonPath('data.resident_cards.0.remote_state','relation_mismatch')->assertJsonMissing(['custom_hinh_anh_faceid'=>'PRIVATE'])->assertJsonMissing(['ho_ten_chu_the'=>'Other apartment'])->assertJsonPath('data.linked_assets.parking.0.code','P-01')->assertJsonPath('data.linked_assets.parking.0.cards.0.code','CAR-01')->assertJsonPath('data.linked_assets.resident_cards.0.code','R-GOOD');
        DB::table('minicrm_apartments')->where('id',$apt)->update(['bedrooms'=>3]);
        $this->postJson($path.'/apply-bedrooms')->assertOk()->assertJsonPath('data.bedrooms',2);
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$apt,'bedrooms'=>2]);
        $this->postJson($path.'/import-parking')->assertOk()->assertJsonPath('data.created',1);
        $this->postJson($path.'/import-parking')->assertOk()->assertJsonPath('data.created',0);
        $this->assertDatabaseHas('minicrm_parking_spaces',['apartment_id'=>$apt,'code'=>'P-01']);
        Http::assertNotSent(fn(Request $r)=>$r->method()!=='GET');
        $this->mock(\App\Services\ZaloMiniAppService::class,fn($mock)=>$mock->shouldReceive('authenticate')->with('resident-token',null,true)->andReturn(new \App\Services\IdentityLinkResult($user,new \App\Models\ExternalIdentity,false)));
        $this->withToken('resident-token')->getJson('/api/v1/minicrm/apartments/'.$apt)->assertOk()->assertJsonPath('data.glpi_apartment.remote_code','A6-15-03')->assertJsonPath('data.glpi_apartment.fields.dien_tich_thong_thuy',78.5)->assertJsonPath('data.glpi_apartment.fields.so_phong_ngu','2PN')->assertJsonPath('data.parking_spaces.0.code','P-01')->assertJsonMissing(['ho_ten_chu_the'=>'Other apartment']);
        DB::table('minicrm_memberships')->where('id',$member)->update(['status'=>'revoked']);
        $this->getJson('/api/v1/minicrm/apartments/'.$apt)->assertForbidden();
    }
    public function test_bulk_import_projects_pages_and_preserves_existing_apartments(): void
    {
        config(['auth.backend_admin.enabled'=>true,'minicrm.glpi_entity_id'=>0,'services.glpi.base_url'=>'http://glpi_web','services.glpi.user_token'=>'fake-user','services.glpi.app_token'=>'fake-app']);
        $this->actingAs(BackendAdmin::forceCreate(['id'=>1,'email'=>'bulk@example.test','password'=>'password']),'backend_admin');
        $existing=DB::table('minicrm_apartments')->insertGetId(['code'=>'1503','building'=>'A6','floor'=>'15','bedrooms'=>2,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $rows=[['id'=>775,'name'=>'A6-15-03','entities_id'=>0,'custom_thap'=>'A6','custom_so_phong_ngu'=>'3PN'],['id'=>776,'name'=>'A6-15-04','entities_id'=>0,'custom_thap'=>'A6','custom_so_phong_ngu'=>'2PN'],['id'=>777,'name'=>'A6-15-05','entities_id'=>1,'custom_thap'=>'A6','custom_so_phong_ngu'=>'2PN'],['id'=>778,'name'=>'A6-15-06','entities_id'=>0,'custom_thap'=>'A6','custom_so_phong_ngu'=>0]];
        Http::preventStrayRequests();Http::fake(function(Request $r)use($rows){
            $path=rawurldecode(parse_url($r->url(),PHP_URL_PATH));
            if(str_ends_with($path,'/initSession'))return Http::response(['session_token'=>'fake-session']);
            if(str_ends_with($path,'/killSession'))return Http::response([]);
            if(str_ends_with($path,'/Glpi\\CustomAsset\\CanHoAsset')){
                parse_str(parse_url($r->url(),PHP_URL_QUERY)??'',$query);
                $offset=(int)explode('-',$query['range'])[0];
                return Http::response(array_slice($rows,$offset,2),206,['Content-Range'=>$offset.'-'.($offset+1).'/4']);
            }
            $this->fail('Unexpected GLPI path: '.$path);
        });
        $url='/api/v1/minicrm/admin/apartments/clone-glpi-all';
        $this->postJson($url,['offset'=>0])->assertOk()->assertJsonPath('data.created',1)->assertJsonPath('data.existing',1)->assertJsonPath('data.skipped',0)->assertJsonPath('data.next',2);
        $this->postJson($url,['offset'=>2])->assertOk()->assertJsonPath('data.skipped',1)->assertJsonPath('data.created',1)->assertJsonPath('data.defaulted',1)->assertJsonPath('data.next',null);
        $this->postJson($url,['offset'=>0])->assertOk()->assertJsonPath('data.created',0)->assertJsonPath('data.existing',2);
        $this->assertDatabaseHas('minicrm_apartments',['id'=>$existing,'code'=>'1503','bedrooms'=>3,'is_active'=>true]);
        $this->assertDatabaseHas('minicrm_glpi_apartment_snapshots',['apartment_id'=>$existing,'glpi_asset_id'=>775,'remote_code'=>'A6-15-03']);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'A6-15-04','is_active'=>false]);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'A6-15-06','bedrooms'=>2,'bedrooms_defaulted'=>true,'is_active'=>false]);
        $this->assertDatabaseCount('minicrm_apartments',3);
        Http::assertNotSent(fn(Request $r)=>$r->method()!=='GET');
    }
}
