<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\User;
use App\QaCenter\Services\Catalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

final class QaCenterTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): void
    {
        config(['qa.enabled'=>true,'auth.backend_admin.enabled'=>true]);
        $admin = new BackendAdmin();
        $admin->forceFill(['id'=>1,'email'=>'qa@example.test','password'=>'qa-password-only-in-test'])->save();
        $this->actingAs($admin,'backend_admin');
    }

    private function create(string $scope='ui'): int
    {
        $this->post('/admin/qa-center/runs', ['name'=>'Android QA','miniapp_build'=>'qa-1','backend_build'=>'abc','device'=>'Android / Zalo','tester'=>'Tester A','fixture_notes'=>'QA-1501 / QA users only','scope'=>$scope,'qa_only'=>'1'])->assertRedirect();
        return (int)DB::table('qa_runs')->max('id');
    }

    public function test_catalog_import_and_authorization(): void
    {
        $catalog = Catalog::all();
        $this->assertCount(282,$catalog);
        $this->assertCount(282,array_unique(array_column($catalog,'key')));
        $this->assertCount(204,Catalog::selected('current'));
        $this->assertCount(50,Catalog::selected('ui'));
        $this->assertCount(78,Catalog::selected('legacy'));
        $this->assertCount(55,Catalog::screens());
        $keys = array_column($catalog,'key');
        foreach (Catalog::screens() as $screen) $this->assertEmpty(array_diff($screen['cases'],$keys));
        $this->assertNotSame(collect($catalog)->firstWhere('key','CRM-003')['steps'],collect($catalog)->firstWhere('key','OLD-CRM-003')['steps']);
        config(['qa.enabled'=>false,'auth.backend_admin.enabled'=>true]);
        $this->get('/admin/qa-center')->assertRedirect();
        config(['qa.enabled'=>true]);
        $this->get('/admin/qa-center')->assertRedirect();
        $this->actingAs(User::factory()->create(),'web')->get('/admin/qa-center')->assertRedirect();
        $this->admin();
        config(['qa.enabled'=>false]);
        $this->get('/admin/qa-center')->assertNotFound();
        config(['qa.enabled'=>true]);
        $this->get('/admin/qa-center')->assertOk()->assertSee('QA Center')->assertSee('282');
        $this->get('/admin/qa-center/catalog?q=UI-006')->assertOk()->assertSee('UI-006')->assertSee('1503');
        $this->get('/admin/qa-center/styles')->assertOk();
    }

    public function test_real_ui_run_snapshot_records_result_retest_and_export(): void
    {
        $this->admin();
        config(['qa.miniapp_url'=>'https://zalo.me/qa-testing']);
        $run = $this->create();
        $this->assertSame(50,DB::table('qa_run_cases')->where('run_id',$run)->where('status','untested')->count());
        $this->get('/admin/qa-center/runs/'.$run)->assertOk()->assertSee('Tiếp tục ca chưa test')->assertSee('Kiểm tra không bỏ sót màn hình')->assertSee('Thiếu trong đợt');
        $case = DB::table('qa_run_cases')->where('run_id',$run)->first();
        $url = '/admin/qa-center/runs/'.$run.'/cases/'.$case->id;
        $this->get($url)->assertOk()->assertSee('Thực hiện trên giao diện thật')->assertSee('https://zalo.me/qa-testing');
        $payload = ['revision'=>0,'tester'=>'Tester A','device'=>'Android / Zalo','observation'=>'=TEST OBSERVATION','status'=>'pass'];
        $this->post($url,$payload)->assertSessionHasErrors('actual_ui');
        $this->post($url,$payload+['actual_ui'=>'1'])->assertSessionHasErrors('steps');
        $payload['status']='fail';
        $this->post($url,$payload+['actual_ui'=>'1'])->assertRedirect($url);
        $this->assertDatabaseHas('qa_run_cases',['id'=>$case->id,'status'=>'fail','revision'=>1]);
        $this->post($url,$payload+['actual_ui'=>'1'])->assertSessionHasErrors('revision');
        $payload['revision']=1;
        $payload['status']='pass';
        $this->post($url,$payload+['actual_ui'=>'1','steps'=>array_keys(Catalog::steps(json_decode($case->definition,true)))])->assertRedirect($url);
        $this->assertDatabaseHas('qa_run_cases',['id'=>$case->id,'status'=>'pass','revision'=>2]);
        $this->assertSame(2,DB::table('qa_results')->where('run_case_id',$case->id)->count());
        $this->get($url)->assertOk()->assertSee('Lần 1')->assertSee('Lần 2');
        $csv = $this->get('/admin/qa-center/runs/'.$run.'/export')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=TEST OBSERVATION",$csv);
        $other = $this->create();
        $this->get('/admin/qa-center/runs/'.$other.'/cases/'.$case->id)->assertNotFound();
        $this->post('/admin/qa-center/runs/'.$other.'/cases/'.$case->id,$payload+['actual_ui'=>'1','steps'=>array_keys(Catalog::steps(json_decode($case->definition,true)))])->assertNotFound();
    }

    public function test_release_plans_create_separate_ordered_real_ui_runs(): void
    {
        $this->admin();
        $this->get('/admin/qa-center')->assertOk()->assertSee('Test nhanh Admin + GLPI')->assertSee('Test nhanh Zalo thật')->assertSee('REL-M-01');
        foreach (['release-admin'=>['REL-A-',10], 'release-miniapp'=>['REL-M-',12]] as $scope=>[$prefix,$count]) {
            $run = $this->create($scope);
            $cases = DB::table('qa_run_cases')->where('run_id',$run)->orderBy('id')->get();
            $this->assertCount($count,$cases);
            $this->assertSame($prefix.'01',$cases->first()->case_key);
            foreach ($cases as $case) {
                $this->assertStringStartsWith($prefix,$case->case_key);
                $this->assertSame('untested',$case->status);
            }
        }
        $this->assertStringEndsWith('#/tickets', Catalog::targetLink(Catalog::selected('release-admin')[3], Catalog::links()));
        $this->assertSame([99,113],array_column(Catalog::releasePlans(),'minutes'));
    }

    public function test_automation_runs_are_separate_read_only_and_record_fixed_results(): void
    {
        $this->get('/admin/qa-center/automation')->assertRedirect();
        $this->admin();
        $this->get('/admin/qa-center/automation')->assertOk()->assertSee('Tạo đợt tự động');
        $this->post('/admin/qa-center/automation',['build'=>'qa-1'])->assertSessionHasErrors('qa_only');
        $this->post('/admin/qa-center/automation',['build'=>'qa-1','qa_only'=>'1'])->assertRedirect();
        $run=DB::table('qa_automation_runs')->first();
        $this->assertSame(16,DB::table('qa_automation_checks')->where('run_id',$run->id)->count());
        $this->get('/admin/qa-center/automation/'.$run->id)->assertOk()->assertSee('qa-automation.js');
        $ui=DB::table('qa_automation_checks')->where('check_key','AUTO-UI-dashboard')->first();
        $url='/admin/qa-center/automation/'.$run->id.'/checks/'.$ui->id;
        $this->postJson($url,['code'=>'json','duration_ms'=>42])->assertUnprocessable();
        $this->postJson($url,['code'=>'rendered','duration_ms'=>42])->assertOk()->assertJsonPath('status','pass');
        $this->postJson($url,['code'=>'timeout','duration_ms'=>42])->assertOk()->assertJsonPath('status','pass');
        $db=DB::table('qa_automation_checks')->where('check_key','AUTO-SERVER-database')->first();
        $this->postJson('/admin/qa-center/automation/'.$run->id.'/checks/'.$db->id,['code'=>'rendered'])->assertOk()->assertJsonPath('status','pass');
        $this->assertDatabaseCount('qa_runs',0);
        $this->assertDatabaseCount('qa_results',0);
        $this->assertDatabaseCount('minicrm_apartments',0);
        $file=UploadedFile::fake()->createWithContent('qa-local-report.json',json_encode(['format'=>'qa-local-v1','build'=>'dev-test','checks'=>[
            ['id'=>'backend-regression','status'=>'pass','tests'=>3,'assertions'=>7,'failed'=>0,'duration_ms'=>100],
            ['id'=>'miniapp-regression','status'=>'fail','tests'=>2,'assertions'=>0,'failed'=>1,'duration_ms'=>200],
        ]]));
        $this->post('/admin/qa-center/automation/import-local',['report'=>$file])->assertRedirect();
        $imported=DB::table('qa_automation_runs')->where('build','dev-test')->first();
        $this->assertNotNull($imported);
        $this->get('/admin/qa-center/automation/'.$imported->id)->assertOk()->assertSee('Báo cáo runner local');
        $this->assertDatabaseHas('qa_automation_checks',['run_id'=>$imported->id,'check_key'=>'LOCAL-miniapp-regression','status'=>'fail']);
        $android=UploadedFile::fake()->createWithContent('qa-android-report.json',json_encode(['format'=>'qa-android-v1','build'=>'Android QA','checks'=>array_map(fn($id)=>['id'=>$id,'status'=>'blocked','reason'=>'device','duration_ms'=>0],['forum','privacy','requests'])]));
        $this->post('/admin/qa-center/automation/import-local',['report'=>$android])->assertRedirect();
        $deviceRun=DB::table('qa_automation_runs')->where('build','Android QA')->first();
        $this->assertSame(3,DB::table('qa_automation_checks')->where('run_id',$deviceRun->id)->where('status','blocked')->count());
        $this->get('/admin/qa-center/automation/'.$deviceRun->id)->assertOk()->assertSee('Báo cáo Android thật');
        config(['qa.enabled'=>false]);
        $this->get('/admin/qa-center/automation')->assertNotFound();
    }

    public function test_fixture_creation_is_opt_in_inactive_idempotent_and_does_not_grant_members(): void
    {
        $this->admin();
        $run = $this->create();
        $url = '/admin/qa-center/runs/'.$run.'/fixtures';
        config(['qa.isolated_fixtures'=>false]);
        $this->post($url,['isolated'=>'1'])->assertForbidden();
        config(['qa.isolated_fixtures'=>true]);
        $this->post($url,[])->assertSessionHasErrors('isolated');
        $this->post($url,['isolated'=>'1'])->assertRedirect();
        $this->post($url,['isolated'=>'1'])->assertRedirect();
        $this->assertSame(7,DB::table('qa_fixtures')->where('run_id',$run)->count());
        $this->assertSame(0,DB::table('minicrm_apartments')->where('is_active',true)->count());
        $this->assertSame(0,DB::table('minicrm_memberships')->count());
        $this->get('/admin/qa-center/runs/'.$run)->assertOk()->assertSee('QA-R'.$run.'-1501');
    }

    public function test_blocked_without_ui_and_private_screenshot_requires_acknowledgment(): void
    {
        $this->admin();
        $run = $this->create();
        $case = DB::table('qa_run_cases')->where('run_id',$run)->first();
        $url = '/admin/qa-center/runs/'.$run.'/cases/'.$case->id;
        $payload = ['revision'=>0,'tester'=>'QA','device'=>'iOS','status'=>'blocked','observation'=>'Missing device'];
        $this->post($url,$payload)->assertRedirect($url);
        $this->assertDatabaseHas('qa_results',['run_case_id'=>$case->id,'status'=>'blocked','actual_ui'=>false]);
        $payload['revision']=1;
        $payload['status']='fail';
        $payload['actual_ui']='1';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j3ioAAAAASUVORK5CYII=');
        $makeFile = fn()=>UploadedFile::fake()->createWithContent('qa.png',$png);
        $this->post($url,$payload+['evidence'=>$makeFile()])->assertSessionHasErrors('redacted');
        $this->post($url,$payload+['evidence'=>$makeFile(),'redacted'=>'1'])->assertRedirect($url);
        $evidence = DB::table('qa_evidences')->first();
        $this->get('/admin/qa-center/evidence/'.$evidence->id)->assertOk()->assertHeader('Content-Type','image/png');
        auth('backend_admin')->logout();
        $this->get('/admin/qa-center/evidence/'.$evidence->id)->assertRedirect();
    }
}
