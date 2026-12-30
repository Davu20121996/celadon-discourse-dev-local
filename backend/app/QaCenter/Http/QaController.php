<?php

namespace App\QaCenter\Http;

use App\QaCenter\Services\Catalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class QaController
{
    public const STATUSES = ['untested'=>'Chưa test','pass'=>'Pass','fail'=>'Fail','blocked'=>'Blocked','na'=>'Không áp dụng'];

    public function index()
    {
        $catalog = collect(Catalog::all());
        $runs = DB::table('qa_runs')->orderByDesc('id')->paginate(20);
        $counts = DB::table('qa_run_cases')->whereIn('run_id', $runs->pluck('id'))->selectRaw('run_id, status, count(*) as total')->groupBy('run_id','status')->get()->groupBy('run_id');
        return view('qa::index', ['runs'=>$runs,'counts'=>$counts,'modules'=>$catalog->groupBy('module')->sortKeys(), 'catalog'=>$catalog,'screenCount'=>count(Catalog::screens()),'screens'=>Catalog::screens(),'plans'=>Catalog::releasePlans(),'links'=>Catalog::links(),'statuses'=>self::STATUSES]);
    }

    public function catalog(Request $request)
    {
        $module = $request->query('module','');
        $q = $request->query('q','');
        abort_unless(is_string($module) && is_string($q), 422);
        $all = collect(Catalog::all());
        $cases = $all->filter(fn ($c) => (!$module || $c['module'] === $module) && (!$q || mb_stripos($c['key'].' '.$c['steps'].' '.$c['expected'], $q) !== false));
        return view('qa::catalog',['cases'=>$cases,'modules'=>$all->pluck('module')->unique()->sort(),'q'=>$q,'module'=>$module]);
    }

    public function create(Request $r)
    {
        $d = $r->validate([
            'name'=>'required|string|max:160','miniapp_build'=>'required|string|max:120','backend_build'=>'required|string|max:120',
            'device'=>'required|string|max:120','tester'=>'required|string|max:120','fixture_notes'=>'required|string|max:4000',
            'scope'=>'required|in:current,all,legacy,ui,release-miniapp,release-admin','modules'=>'nullable|array','modules.*'=>'string|max:120','qa_only'=>'accepted',
        ]);
        $cases = Catalog::selected($d['scope'], $d['modules'] ?? []);
        if (!$cases) throw ValidationException::withMessages(['modules'=>'Không có test case phù hợp.']);
        $id = DB::transaction(function () use ($d,$cases,$r) {
            $now = now();
            $id = DB::table('qa_runs')->insertGetId(collect($d)->only(['name','miniapp_build','backend_build','device','tester','fixture_notes'])->all() + ['created_by'=>$r->user('backend_admin')->email,'created_at'=>$now,'updated_at'=>$now]);
            // Chunk to stay within SQLite and PostgreSQL binding limits.
            foreach (array_chunk($cases, 40) as $chunk) {
                DB::table('qa_run_cases')->insert(array_map(fn ($c) => ['run_id'=>$id,'case_key'=>$c['key'],'module'=>$c['module'],'definition'=>json_encode($c, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'created_at'=>$now,'updated_at'=>$now],$chunk));
            }
            return $id;
        });
        return redirect()->route('admin.qa.run', $id);
    }

    private function runRecord(int $run): object
    {
        abort_unless($record = DB::table('qa_runs')->find($run),404);
        return $record;
    }

    public function run(Request $r, int $run)
    {
        $record = $this->runRecord($run);
        $status = $r->query('status','');
        $module = $r->query('module','');
        abort_unless(is_string($module) && is_string($status) && (!$status || isset(self::STATUSES[$status])),422);
        $all = DB::table('qa_run_cases')->where('run_id',$run)->orderBy('id')->get();
        $visible = $all->filter(fn ($c) => (!$status || $c->status === $status) && (!$module || $c->module === $module));
        $next = $all->firstWhere('status','untested');
        $fixtures = DB::table('qa_fixtures')->where('run_id',$run)->orderBy('id')->get();
        return view('qa::run',['run'=>$record,'cases'=>$visible,'all'=>$all,'next'=>$next,'module'=>$module,'status'=>$status,'statuses'=>self::STATUSES,'fixtures'=>$fixtures,'coverage'=>Catalog::screenCoverage($all)]);
    }

    // Only creates empty, inactive apartments. Never changes system activation,
    // assigns a real account, generates tickets, or deletes operational data.
    public function fixtures(Request $r, int $run)
    {
        abort_unless(config('qa.isolated_fixtures'),403);
        $r->validate(['isolated'=>'accepted']);
        $this->runRecord($run);
        DB::transaction(function () use ($run) {
            DB::table('qa_runs')->where('id',$run)->lockForUpdate()->first();
            if (DB::table('qa_fixtures')->where('run_id',$run)->exists()) return;
            $now = now();
            foreach ([1501=>2,1502=>3,1503=>2,1504=>2,1505=>2,1506=>3,1507=>2] as $number=>$bedrooms) {
                $code = 'QA-R'.$run.'-'.$number;
                if (DB::table('minicrm_apartments')->where('code',$code)->exists()) throw ValidationException::withMessages(['isolated'=>'Mã căn QA đã tồn tại ngoài đợt này; không ghi đè.']);
                $id = DB::table('minicrm_apartments')->insertGetId(['code'=>$code,'building'=>'QA-R'.$run,'floor'=>'15','bedrooms'=>$bedrooms,'is_active'=>false,'created_at'=>$now,'updated_at'=>$now]);
                DB::table('qa_fixtures')->insert(['run_id'=>$run,'apartment_id'=>$id,'code'=>$code,'created_at'=>$now,'updated_at'=>$now]);
            }
        });
        return redirect()->route('admin.qa.run',$run)->with('saved','Đã chuẩn bị căn QA Inactive. Gán tài khoản Zalo QA thật và chuẩn bị trạng thái qua Admin trước khi test.');
    }

    public function testCase(int $run, int $case)
    {
        $record = $this->runRecord($run);
        abort_unless($item = DB::table('qa_run_cases')->where('run_id',$run)->find($case),404);
        $history = DB::table('qa_results')->where('run_case_id',$case)->orderByDesc('attempt')->get();
        $evidences = DB::table('qa_evidences')->whereIn('result_id',$history->pluck('id'))->select('id','result_id')->get()->groupBy('result_id');
        $definition = json_decode($item->definition,true,512,JSON_THROW_ON_ERROR);
        $next = DB::table('qa_run_cases')->where('run_id',$run)->where('status','untested')->where('id','>',$case)->orderBy('id')->first();
        $previous = DB::table('qa_run_cases')->where('run_id',$run)->where('id','<',$case)->orderByDesc('id')->first();
        $links=Catalog::links();
        return view('qa::case',['run'=>$record,'item'=>$item,'definition'=>$definition,'steps'=>Catalog::steps($definition),'targetLink'=>Catalog::targetLink($definition,$links),'history'=>$history,'evidences'=>$evidences,'links'=>$links,'statuses'=>self::STATUSES,'next'=>$next,'previous'=>$previous]);
    }

    public function save(Request $r, int $run, int $case)
    {
        $this->runRecord($run);
        $data = $r->validate([
            'revision'=>'required|integer|min:0','status'=>['required',Rule::in(['pass','fail','blocked','na'])],
            'tester'=>'required|string|max:120','device'=>'required|string|max:120','observation'=>'required|string|max:5000',
            'actual_ui'=>'nullable|in:1','steps'=>'nullable|array|max:100','steps.*'=>'integer|min:0|distinct','ticket_ref'=>'nullable|string|max:150',
            'evidence'=>'nullable|file|mimes:png,jpg,jpeg,webp|max:2048','redacted'=>'nullable|in:1',
            'next'=>'nullable|in:1',
        ]);
        if (in_array($data['status'], ['pass','fail'],true) && ! $r->boolean('actual_ui')) {
            throw ValidationException::withMessages(['actual_ui'=>'Chỉ ghi Pass/Fail sau khi thực hiện trên giao diện thật.']);
        }
        $file = $r->file('evidence');
        $image = null;
        if ($file) {
            if (!$r->boolean('redacted')) throw ValidationException::withMessages(['redacted'=>'Xác nhận ảnh đã che dữ liệu nhạy cảm trước khi tải.']);
            $bytes = file_get_contents($file->getRealPath());
            $meta = @getimagesizefromstring($bytes);
            if (!$meta || !in_array($meta['mime'],['image/png','image/jpeg','image/webp'],true) || $meta[0]*$meta[1] > 16000000) {
                throw ValidationException::withMessages(['evidence'=>'Chỉ nhận ảnh PNG/JPEG/WebP hợp lệ, tối đa 16 megapixel.']);
            }
            $image = ['mime'=>$meta['mime'],'image_base64'=>base64_encode($bytes)];
        }
        DB::transaction(function () use ($r,$run,$case,$data,$image) {
            $item = DB::table('qa_run_cases')->where('run_id',$run)->where('id',$case)->lockForUpdate()->first();
            abort_unless($item,404);
            if ((int)$item->revision !== (int)$data['revision']) throw ValidationException::withMessages(['revision'=>'Kết quả đã thay đổi, tải lại trước khi ghi.']);
            $steps = Catalog::steps(json_decode($item->definition,true,512,JSON_THROW_ON_ERROR));
            $checked = array_map('intval',$data['steps']??[]);
            if (array_diff($checked,array_keys($steps))) throw ValidationException::withMessages(['steps'=>'Bước kiểm thử không hợp lệ.']);
            $completed = count($checked) === count($steps);
            if ($data['status'] === 'pass' && !$completed) throw ValidationException::withMessages(['steps'=>'Cần đánh dấu toàn bộ bước đã thực hiện và đối chiếu kết quả.']);
            $attempt = (int)$item->revision+1;
            $now = now();
            $updated = DB::table('qa_run_cases')->where('id',$case)->where('revision',$data['revision'])->update(['status'=>$data['status'],'revision'=>$attempt,'updated_at'=>$now]);
            abort_unless($updated === 1,409);
            $id = DB::table('qa_results')->insertGetId(['run_case_id'=>$case,'attempt'=>$attempt,'status'=>$data['status'],'tester'=>$data['tester'],'device'=>$data['device'],'observation'=>$data['observation'],'ticket_ref'=>$data['ticket_ref']??null,'actual_ui'=>$r->boolean('actual_ui'),'steps_completed'=>$completed,'checked_steps'=>json_encode($checked,JSON_THROW_ON_ERROR),'recorded_by'=>$r->user('backend_admin')->email,'created_at'=>$now,'updated_at'=>$now]);
            if ($image) DB::table('qa_evidences')->insert($image+['result_id'=>$id,'created_at'=>$now,'updated_at'=>$now]);
        });
        if ($r->boolean('next')) {
            $next = DB::table('qa_run_cases')->where('run_id',$run)->where('status','untested')->orderBy('id')->first();
            if ($next) return redirect()->route('admin.qa.case',[$run,$next->id])->with('saved','Đã lưu kết quả.');
            return redirect()->route('admin.qa.run',$run)->with('saved','Đã lưu kết quả.');
        }
        return redirect()->route('admin.qa.case',[$run,$case])->with('saved','Đã lưu kết quả, lịch sử được giữ nguyên.');
    }

    public function evidence(int $evidence)
    {
        abort_unless($item = DB::table('qa_evidences')->find($evidence),404);
        abort_unless(in_array($item->mime,['image/png','image/jpeg','image/webp'],true),404);
        return response(base64_decode($item->image_base64,true),200,['Content-Type'=>$item->mime,'Content-Disposition'=>'inline; filename="qa-evidence-'.$item->id.'"','Content-Security-Policy'=>"default-src 'none'; sandbox"]);
    }

    public function export(int $run)
    {
        $record = $this->runRecord($run);
        $cases = DB::table('qa_run_cases')->where('run_id',$run)->orderBy('id')->get();
        return response()->streamDownload(function () use ($record,$cases) {
            $out = fopen('php://output','w');
            fwrite($out,"\xEF\xBB\xBF");
            // CSV uses comma separator; escape formulas in user-entered values.
            $write = static function (array $cells) use ($out) { fputcsv($out,array_map(static fn($v)=>preg_match('/^[\s]*[=+\-@\t\r\n]/u',(string)$v)?"'".$v:(string)$v,$cells),',','"',''); };
            $write(['ID','Module','Màn hình','Kết quả','Lần test','Tester','Thiết bị','Nhận xét','Ticket QA','Mini App build','Backend build']);
            foreach ($cases as $c) {
                $d = json_decode($c->definition,true);
                $attempt = DB::table('qa_results')->where('run_case_id',$c->id)->where('attempt',$c->revision)->first();
                $write([$c->case_key,$c->module,$d['screen'],$c->status,$c->revision,$attempt->tester??'', $attempt->device??'', $attempt->observation??'', $attempt->ticket_ref??'', $record->miniapp_build,$record->backend_build]);
            }
            fclose($out);
        },'qa-run-'.$run.'.csv',['Content-Type'=>'text/csv; charset=UTF-8']);
    }
}
