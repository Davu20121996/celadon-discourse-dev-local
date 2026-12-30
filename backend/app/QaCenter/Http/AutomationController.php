<?php

namespace App\QaCenter\Http;

use App\QaCenter\Services\AutomationCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

final class AutomationController
{
    public function index(Request $request)
    {
        $runs=DB::table('qa_automation_runs')->where('created_by',$request->user('backend_admin')->email)->orderByDesc('id')->paginate(20);
        $counts=DB::table('qa_automation_checks')->whereIn('run_id',$runs->pluck('id'))->selectRaw('run_id,status,count(*) as total')->groupBy('run_id','status')->get()->groupBy('run_id');
        return view('qa::automation',['runs'=>$runs,'counts'=>$counts,'checks'=>AutomationCatalog::checks(),'run'=>null,'items'=>collect()]);
    }

    public function create(Request $request)
    {
        $data=$request->validate(['build'=>'required|string|max:120','qa_only'=>'accepted']);
        $id=DB::transaction(function() use($request,$data) {
            $now=now();
            $id=DB::table('qa_automation_runs')->insertGetId(['build'=>$data['build'],'created_by'=>$request->user('backend_admin')->email,'created_at'=>$now,'updated_at'=>$now]);
            DB::table('qa_automation_checks')->insert(array_map(fn($c)=>['run_id'=>$id,'check_key'=>$c['key'],'definition'=>json_encode($c,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'created_at'=>$now,'updated_at'=>$now],AutomationCatalog::checks()));
            return $id;
        });
        return redirect()->route('admin.qa.automation.run',$id);
    }

    public function importLocal(Request $request)
    {
        $request->validate(['report'=>'required|file|max:32']);
        $report=json_decode(file_get_contents($request->file('report')->getRealPath()),true);
        if(is_array($report)&&($report['format']??null)==='qa-android-v1') return $this->importAndroid($request,$report);
        abort_unless(is_array($report)&&($report['format']??null)==='qa-local-v1',422,'Invalid local report.');
        $data=\Illuminate\Support\Facades\Validator::make($report,[
            'build'=>'required|string|max:120','checks'=>'required|array|size:2',
            'checks.*.id'=>['required','distinct',Rule::in(['backend-regression','miniapp-regression'])],
            'checks.*.status'=>['required',Rule::in(['pass','fail','blocked'])],
            'checks.*.tests'=>'required|integer|min:0|max:100000','checks.*.assertions'=>'required|integer|min:0|max:1000000',
            'checks.*.failed'=>'required|integer|min:0|lte:checks.*.tests','checks.*.duration_ms'=>'required|integer|min:0|max:300000',
        ])->validate();
        foreach($data['checks'] as $c) abort_if($c['status']==='pass'&&($c['tests']<1||$c['failed']>0),422,'Invalid pass count.');
        $id=DB::transaction(function()use($request,$data){
            $now=now();
            $id=DB::table('qa_automation_runs')->insertGetId(['build'=>$data['build'],'created_by'=>$request->user('backend_admin')->email,'created_at'=>$now,'updated_at'=>$now]);
            foreach($data['checks'] as $c){
                $label=$c['id']==='backend-regression'?'Backend regression (SQLite / HTTP giả lập)':'Mini App regression (Node)';
                $definition=['key'=>'LOCAL-'.$c['id'],'source'=>'local-report','label'=>$label];
                DB::table('qa_automation_checks')->insert(['run_id'=>$id,'check_key'=>$definition['key'],'definition'=>json_encode($definition,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'status'=>$c['status'],'detail'=>$c['tests'].' tests · '.$c['assertions'].' assertions · '.$c['failed'].' failed (báo cáo runner nhập, chưa kiểm chứng server).','duration_ms'=>$c['duration_ms'],'created_at'=>$now,'updated_at'=>$now]);
            }
            return $id;
        });
        return redirect()->route('admin.qa.automation.run',$id);
    }

    private function importAndroid(Request $request,array $report)
    {
        $data=\Illuminate\Support\Facades\Validator::make($report,[
            'build'=>'required|string|max:120','checks'=>'required|array|size:3',
            'checks.*.id'=>['required','distinct',Rule::in(['forum','privacy','requests'])],
            'checks.*.status'=>['required',Rule::in(['pass','fail','blocked'])],
            'checks.*.reason'=>['required',Rule::in(['device','navigation','accessibility','anchor','rendered'])],
            'checks.*.duration_ms'=>'required|integer|min:0|max:300000',
        ])->validate();
        $labels=['forum'=>'Diễn đàn','privacy'=>'Quyền riêng tư','requests'=>'Yêu cầu của tôi'];
        $reasons=['device'=>'Chưa có đúng một thiết bị ADB được cấp quyền.','navigation'=>'Không thấy thanh điều hướng rõ ràng; không bấm.','accessibility'=>'Không đọc được giao diện Android.','anchor'=>'Không tìm được tiêu đề màn hình sau khi điều hướng.','rendered'=>'Đã thấy tiêu đề màn hình sau khi điều hướng.'];
        foreach($data['checks'] as $c)abort_unless($c['status']===match($c['reason']){'rendered'=>'pass','anchor'=>'fail',default=>'blocked'},422,'Invalid device result.');
        $id=DB::transaction(function()use($request,$data,$labels,$reasons){
            $now=now();
            $id=DB::table('qa_automation_runs')->insertGetId(['build'=>$data['build'],'created_by'=>$request->user('backend_admin')->email,'created_at'=>$now,'updated_at'=>$now]);
            foreach($data['checks'] as $c){
                $definition=['key'=>'ANDROID-'.$c['id'],'source'=>'android-report','label'=>$labels[$c['id']]];
                DB::table('qa_automation_checks')->insert(['run_id'=>$id,'check_key'=>$definition['key'],'definition'=>json_encode($definition,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'status'=>$c['status'],'detail'=>$reasons[$c['reason']].' (Báo cáo thiết bị nhập; chỉ điều hướng.)','duration_ms'=>$c['duration_ms'],'created_at'=>$now,'updated_at'=>$now]);
            }
            return $id;
        });
        return redirect()->route('admin.qa.automation.run',$id);
    }

    private function runRecord(Request $request,int $run): object
    {
        abort_unless($record=DB::table('qa_automation_runs')->where('created_by',$request->user('backend_admin')->email)->find($run),404);
        return $record;
    }

    public function show(Request $request,int $run)
    {
        $record=$this->runRecord($request,$run);
        $items=DB::table('qa_automation_checks')->where('run_id',$run)->orderBy('id')->get();
        return view('qa::automation',['runs'=>collect(),'counts'=>collect(),'checks'=>AutomationCatalog::checks(),'run'=>$record,'items'=>$items]);
    }

    public function execute(Request $request,int $run,int $check)
    {
        $this->runRecord($request,$run);
        $item=DB::table('qa_automation_checks')->where('run_id',$run)->find($check);
        abort_unless($item,404);
        if ($item->status!=='untested') return response()->json(['status'=>$item->status,'detail'=>$item->detail]);
        $definition=json_decode($item->definition,true,512,JSON_THROW_ON_ERROR);
        // Serialize each check; only fixed, read-only server operations run here.
        $lock=Cache::lock('qa-automation-check:'.$check,120);
        if (!$lock->get()) return response()->json(['message'=>'Check đang chạy; tải lại sau.'],409);
        try {
            $item=DB::table('qa_automation_checks')->where('run_id',$run)->find($check);
            if ($item->status!=='untested') return response()->json(['status'=>$item->status,'detail'=>$item->detail]);
            $started=microtime(true);
            if ($definition['source']==='server') {
                [$status,$detail]=AutomationCatalog::serverResult($item->check_key);
                $duration=(int)((microtime(true)-$started)*1000);
            } else {
                $allowed=$definition['source']==='browser-ui'?['rendered','ui_error','timeout','popup','auth']:['json','http','shape','timeout','auth'];
                $data=$request->validate(['code'=>['required',Rule::in($allowed)],'duration_ms'=>'required|integer|min:0|max:300000']);
                $code=$data['code'];
                $status=match($code){'rendered','json'=>'pass','popup','auth'=>'blocked',default=>'fail'};
                $detail=AutomationCatalog::BROWSER_DETAILS[$code];
                $duration=$data['duration_ms'];
            }
            DB::table('qa_automation_checks')->where('id',$check)->where('run_id',$run)->where('status','untested')->update(['status'=>$status,'detail'=>$detail,'duration_ms'=>$duration,'updated_at'=>now()]);
            DB::table('qa_automation_runs')->where('id',$run)->update(['updated_at'=>now()]);
            return response()->json(compact('status','detail'));
        } finally { $lock->release(); }
    }
}
