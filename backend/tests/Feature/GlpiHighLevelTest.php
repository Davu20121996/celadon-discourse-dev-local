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
            if(isset($query['filter']))return Http::response([$rows[0]]);
            $start=(int)$query['start'];return Http::response([$rows[$start]],206,['Content-Range'=>$start.'-'.$start.'/2']);
        });
        $base='/api/v1/minicrm/admin/apartments';
        $this->postJson($base.'/clone-glpi-all',['offset'=>0])->assertOk()->assertJsonPath('data.created',1)->assertJsonPath('data.next',1);
        $this->postJson($base.'/clone-glpi-all',['offset'=>1])->assertOk()->assertJsonPath('data.created',1)->assertJsonPath('data.next',null);
        $this->getJson($base.'/glpi-preview?reference=775')->assertOk()->assertJsonPath('data.code','A6-15-03')->assertJsonPath('data.bedrooms',2);
        $this->assertDatabaseHas('minicrm_glpi_apartment_snapshots',['glpi_asset_id'=>775,'entity_id'=>4]);
        $this->assertDatabaseHas('minicrm_apartments',['code'=>'A6-15-04','bedrooms'=>3,'is_active'=>false]);
        Http::assertNotSent(fn(Request $r)=>str_contains($r->url(),'apirest.php'));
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
