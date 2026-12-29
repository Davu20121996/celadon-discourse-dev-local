<?php
namespace App\Helpdesk;

use App\MiniCrm\Services\Crm;
use App\MiniCrm\Services\ServiceRequests;
use App\Services\GlpiClient;
use App\Services\GlpiApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;

final class RequestFeed
{
    public const MANAGERS=['owner','co_owner','tenant_representative'];
    public static function managed(int $uid) {
        return Crm::operationalMemberships()->where('user_id',$uid)->whereIn('role',self::MANAGERS)->select('apartment_id');
    }
    public static function canCreate(int $uid): bool {
        return Crm::operationalMemberships()->where('user_id',$uid)->whereIn('role',Crm::ROLES)->exists();
    }
    public static function helpdesk(int $uid) {
        return DB::table('helpdesk_tickets')->whereNull('deleted_at')->where(fn($q)=>$q->where('user_id',$uid)->orWhere(fn($q)=>$q->where('sync_state','!=','demo')->whereIn('apartment_id',self::managed($uid))));
    }
    public static function business(int $uid) {
        $actor=match(DB::connection()->getDriverName()){
            'pgsql'=>"(CAST(sr.details AS jsonb)->>'actor')",
            'sqlite'=>"json_extract(sr.details, '$.actor')",
            default=>"JSON_UNQUOTE(JSON_EXTRACT(sr.details, '$.actor'))",
        };
        return Crm::table('service_requests as sr')->where('sr.sync_status','!=','trashed')
            ->where(fn($q)=>$q->whereRaw($actor.' = ?',['user:'.$uid])->orWhereIn('sr.apartment_id',self::managed($uid)))
            ->where('sr.kind','!=','member_invitation')
            ->where(fn($q)=>$q->where('sr.kind','!=','member_change')->orWhere(fn($q)=>$q->where('sr.details','not like','%"action":"membership.assigned"%')->where('sr.details','not like','%"action":"household.saved"%')));
    }
    public static function slaFields(array $ticket): array {
        $parse=static function($v){ if(!is_string($v)||!$v||str_starts_with($v,'0000-'))return null; try{return Carbon::parse($v)->utc();}catch(\Throwable){return null;} };
        return ['sla_due_at'=>$parse($ticket['time_to_resolve']??null),'sla_resolved_at'=>$parse($ticket['solvedate']??$ticket['solved_at']??$ticket['solve_date']??null)];
    }
    /** Refresh only SLA metadata; do not change the local business approval workflow. */
    public static function refreshBusinessSla(GlpiClient $client,int $limit=20): int {
        $count=0;
        foreach(Crm::table('service_requests')->where('sync_status','!=','trashed')->whereNotNull('ticket_id')
            ->orderByRaw('CASE WHEN sla_checked_at IS NULL THEN 0 ELSE 1 END')->orderBy('sla_checked_at')->limit($limit)->get() as $row){
            $q=Crm::table('service_requests')->where('id',$row->id)->where('ticket_id',$row->ticket_id);
            try{
                $ticket=$client->getItem('Ticket',(int)$row->ticket_id);
                if(($ticket['name']??null)===ServiceRequests::title($row)&&isset($ticket['entities_id'])&&(int)$ticket['entities_id']===(int)config('minicrm.glpi_entity_id')&&(int)($ticket['is_deleted']??0)===0){$q->update(self::slaFields($ticket));$count++;}
            }catch(GlpiApiException){}
            $q->update(['sla_checked_at'=>now()]);
        }
        return $count;
    }
    public static function sla(?string $due,?string $resolved,string $stage): string {
        if(!$due)return 'unknown';
        if($resolved)return Carbon::parse($resolved)->lte(Carbon::parse($due))?'met':'breached';
        if(in_array($stage,['done','rejected'],true))return 'unknown';
        return now()->gt(Carbon::parse($due))?'breached':'on_track';
    }
    private const TITLES=['verification'=>'Xác minh căn hộ','card_request'=>'Cấp thẻ','card_lost'=>'Báo mất thẻ','member_unlink'=>'Hủy liên kết căn hộ','member_removal'=>'Trả căn / xóa thành viên','member_change'=>'Phân loại cư dân'];
    private function uid(Request $r): int {return (int)$r->attributes->get('helpdesk_user')->id;}
    public function index(Request $r) {
        $d=$r->validate(['apartment_id'=>'nullable|integer|min:1','status'=>'nullable|in:all,submitted,received,processing,done,rejected,unknown','page'=>'nullable|integer|min:1|max:10000']);
        $uid=$this->uid($r);
        $h=self::helpdesk($uid)->where('sync_state','!=','demo')
            ->leftJoin('minicrm_apartments as apt','apt.id','=','helpdesk_tickets.apartment_id')
            ->selectRaw("'helpdesk' as source, CAST(helpdesk_tickets.id AS TEXT) as id, helpdesk_tickets.apartment_id, apt.code as apartment_code, kind, title, category_label, glpi_id as ticket_number, helpdesk_tickets.created_at, sla_due_at, sla_resolved_at, CASE WHEN sync_state!='synced' THEN 'submitted' WHEN remote_validation=4 THEN 'rejected' WHEN remote_status IN (1,10) THEN 'submitted' WHEN remote_status=3 THEN 'received' WHEN remote_status IN (2,4) THEN 'processing' WHEN remote_status IN (5,6) THEN 'done' ELSE 'unknown' END as progress, CASE WHEN helpdesk_tickets.user_id=? AND sync_state='synced' AND glpi_id IS NOT NULL AND remote_status IN (2,4,5) AND (remote_validation IS NULL OR remote_validation NOT IN (2,4)) THEN 1 ELSE 0 END as can_close",[$uid]);
        $b=self::business($uid)->leftJoin('minicrm_apartments as apt','apt.id','=','sr.apartment_id')
            ->selectRaw("'business' as source, CAST(sr.id AS TEXT) as id, sr.apartment_id, apt.code as apartment_code, sr.kind, CASE WHEN sr.kind='card_request' AND sr.details LIKE '%\"replaces_card_id\":%' AND sr.details NOT LIKE '%\"replaces_card_id\":null%' THEN 'card_replacement' ELSE sr.kind END as title, CAST(NULL AS TEXT) as category_label, sr.ticket_id as ticket_number, sr.created_at, sr.sla_due_at, sr.sla_resolved_at, sr.workflow_stage as progress, 0 as can_close");
        $q=DB::query()->fromSub($h->unionAll($b),'feed')->when(isset($d['apartment_id']),fn($q)=>$q->where('apartment_id',$d['apartment_id']));
        $counts=(clone $q)->select('progress')->selectRaw('COUNT(*) as n')->groupBy('progress')->pluck('n','progress');
        // SLA is aggregated over the entire apartment-filtered scope, not just the current page.
        $sla=['met'=>0,'breached'=>0,'on_track'=>0,'unknown'=>0];
        foreach((clone $q)->select('sla_due_at','sla_resolved_at','progress')->cursor() as $row)$sla[self::sla($row->sla_due_at,$row->sla_resolved_at,$row->progress)]++;
        $page=$q->when(($d['status']??'all')!=='all',fn($q)=>$q->where('progress',$d['status']))->orderByDesc('created_at')->orderByDesc('id')->paginate(20);
        $apartments=Crm::operationalMemberships()->where('user_id',$uid)->join('minicrm_apartments as apt','apt.id','=','minicrm_memberships.apartment_id')->distinct()->orderBy('apt.code')->get(['apt.id','apt.code']);
        return response()->json(['data'=>array_map(function($row){
            if($row->source==='business')$row->title=($row->title==='card_replacement'?'Cấp lại thẻ':(self::TITLES[$row->kind]??'Yêu cầu dịch vụ'));
            $row->sla=self::sla($row->sla_due_at,$row->sla_resolved_at,$row->progress);
            $row->can_close=(bool)$row->can_close;
            return $row;
        },$page->items()),'meta'=>['last_page'=>$page->lastPage(),'total'=>$page->total(),'counts'=>$counts,'sla'=>$sla,'apartments'=>$apartments,'can_create'=>self::canCreate($uid)]]);
    }
    private function row(Request $r,int $id): object {
        $row=self::business($this->uid($r))->leftJoin('minicrm_apartments as apt','apt.id','=','sr.apartment_id')->where('sr.id',$id)->first(['sr.*','apt.code as apartment_code']);
        abort_unless($row,404);return $row;
    }
    private function snapshot(object $row,GlpiClient $client): ?array {
        if(!$row->ticket_id)return null;
        $requester=$client->authenticatedUserId((int)config('minicrm.glpi_approver_id'));
        $snapshot=$client->helpdeskSnapshot((int)$row->ticket_id,$requester,(int)config('minicrm.glpi_entity_id'),true);
        return $snapshot&&($snapshot['ticket']['name']??null)===ServiceRequests::title($row)?$snapshot:null;
    }
    public function show(Request $r,int $id) {
        $row=$this->row($r,$id);$snapshot=null;
        try{$snapshot=$this->snapshot($row,GlpiClient::configured());}catch(GlpiApiException){}
        if($snapshot){$sla=self::slaFields($snapshot['ticket']);Crm::table('service_requests')->where('id',$id)->update($sla+['sla_checked_at'=>now()]);$row=(object)array_merge((array)$row,$sla);}
        $details=json_decode($row->details,true)??[];
        return response()->json(['data'=>[
            'id'=>$id,'title'=>($row->kind==='card_request'&&!empty($details['replaces_card_id']))?'Cấp lại thẻ':(self::TITLES[$row->kind]??'Yêu cầu dịch vụ'),'kind'=>$row->kind,'apartment_code'=>$row->apartment_code,'ticket_number'=>$row->ticket_id,'progress'=>$row->workflow_stage,'created_at'=>$row->created_at,'sync_state'=>$row->sync_status,'live'=>!!$snapshot,
            'description'=>isset($details['note'])&&is_string($details['note'])?$details['note']:null,
            'resident_closed_at'=>$row->resident_closed_at,
            'can_close'=>($details['actor']??null)==='user:'.$this->uid($r)&&$row->workflow_stage==='done'&&$row->ticket_id&&$row->sync_status==='synced'&&(int)$row->revision===(int)$row->synced_revision&&!$row->resident_closed_at&&$snapshot&&in_array((int)($snapshot['ticket']['status']??0),[5,6],true),
            'sla'=>self::sla($row->sla_due_at?(string)$row->sla_due_at:null,$row->sla_resolved_at?(string)$row->sla_resolved_at:null,$row->workflow_stage),
            'can_reply'=>$snapshot&&$row->workflow_stage!=='rejected'&&(int)($snapshot['ticket']['global_validation']??0)!==4&&in_array((int)($snapshot['ticket']['status']??0),[1,2,3,4],true),
            'timeline'=>array_map(fn($f)=>['id'=>$f['id'],'body'=>trim(strip_tags(html_entity_decode(preg_replace('/<br\s*\/?\s*>/i',"\n",$f['content']??''),ENT_QUOTES|ENT_HTML5,'UTF-8'))),'created_at'=>$f['date']??null],$snapshot['followups']??[]),
        ]]);
    }
    public function reply(Request $r,int $id) {
        $row=$this->row($r,$id);$uid=$this->uid($r);
        $d=$r->validate(['request_key'=>'required|uuid','body'=>'required|string|max:4000']);
        $q=Crm::table('service_replies')->where('service_request_id',$id)->where('user_id',$uid)->where('request_key',$d['request_key']);
        $hash=hash('sha256',$d['body']);
        if($old=(clone $q)->first()){abort_unless($old->payload_hash===$hash,409);return response()->json(['data'=>['sync_state'=>$old->sync_state]]);}
        $client=GlpiClient::configured();
        try{$snapshot=$this->snapshot($row,$client);}catch(GlpiApiException){abort(409,'helpdesk_ticket_unavailable');}
        abort_unless($snapshot&&$row->workflow_stage!=='rejected'&&(int)($snapshot['ticket']['global_validation']??0)!==4&&in_array((int)($snapshot['ticket']['status']??0),[1,2,3,4],true),409,'helpdesk_ticket_closed');
        $ref=(string)Str::uuid();
        if(Crm::table('service_replies')->insertOrIgnore(['id'=>$ref,'service_request_id'=>$id,'user_id'=>$uid,'request_key'=>$d['request_key'],'payload_hash'=>$hash,'sync_state'=>'working','created_at'=>now(),'updated_at'=>now()])){
            try{$client->createItem('ITILFollowup',['itemtype'=>'Ticket','items_id'=>(int)$row->ticket_id,'is_private'=>0,'content'=>nl2br(htmlspecialchars("[MiniCRM reply $ref · User #$uid]\n".$d['body'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'))]);$state='synced';}
            catch(GlpiApiException $e){$state=$e->createRejected?'failed':'uncertain';}
            $q->update(['sync_state'=>$state,'updated_at'=>now()]);
        }
        return response()->json(['data'=>['sync_state'=>$q->value('sync_state')]],202);
    }
}
