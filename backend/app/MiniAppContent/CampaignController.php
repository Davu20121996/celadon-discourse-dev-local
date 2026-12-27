<?php
namespace App\MiniAppContent;

use App\Auth\Zalo\ZaloUpstreamException;
use App\MiniCrm\Services\Crm;
use App\Services\ZaloMiniAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class CampaignController
{
    private function table(){return DB::table('miniapp_campaigns');}
    private function impressions(){return DB::table('miniapp_campaign_impressions');}
    private function user(Request $r): int
    {
        abort_if(config('bridge.mock_mode'),403);
        $token=$r->bearerToken();
        abort_unless(is_string($token)&&strlen($token)>=8&&strlen($token)<=2048,401);
        try { return (int)app(ZaloMiniAppService::class)->authenticate($token,identityOnly:true)->user->id; }
        catch(ZaloUpstreamException){abort(401,'invalid_credentials');}
    }
    private function live($q)
    {
        return $q->where('status','active')->where(fn($q)=>$q->whereNull('starts_at')->orWhere('starts_at','<=',now()))
            ->where(fn($q)=>$q->whereNull('ends_at')->orWhere('ends_at','>',now()));
    }
    private function eligible(object $row,int $uid): bool
    {
        $m=Crm::operationalMemberships()->where('user_id',$uid);
        return match($row->target_type){
            'all'=>true,
            'residents'=>$m->exists(),
            'guest'=>!$m->exists(),
            'role'=>$m->where('role',$row->target_value)->exists(),
            'apartment'=>$m->where('apartment_id',(int)$row->target_value)->exists(),
            'building'=>$m->whereIn('apartment_id',Crm::table('apartments')->where('building',$row->target_value)->select('id'))->exists(),
            'group'=>Crm::table('group_users')->where('group_id',(int)$row->target_value)->where('user_id',$uid)->exists(),
            'user'=>(string)$uid===$row->target_value,
            default=>false,
        };
    }
    private function view(object $row,bool $compact=false): array
    {
        return ['id'=>$row->id,'title'=>$row->title,'body'=>$row->body,'destination'=>$row->destination,'topic_id'=>$row->topic_id,
            'image'=>$compact?null:(($row->image_base64??null)?'data:'.$row->image_mime.';base64,'.$row->image_base64:null)]
            + ($compact?['image_ref'=>$row->image_mime?(int)$row->id:null]:[])
            + ($row->kind==='banner' ? ['badge'=>$row->badge ?? CampaignText::DEFAULT_BANNER_BADGE] : []);
    }
    private function json($data){return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');}

    public function banners(Request $r) { return $this->bannerData($r,false); }
    public function bannerSummary(Request $r) { return $this->bannerData($r,true); }
    private function bannerData(Request $r,bool $compact)
    {
        $uid=$this->user($r);
        $configured=$this->table()->where('kind','banner')->where('status','!=','draft')->exists();
        // Select metadata first; only load images for authorized active banners.
        $rows=$this->live($this->table()->where('kind','banner'))->orderBy('sort_order')->orderBy('id')->get(['id','target_type','target_value']);
        $ids=$rows->filter(fn($row)=>$this->eligible($row,$uid))->take(8)->pluck('id');
        $columns=$compact?['id','kind','title','body','badge','destination','topic_id','target_type','target_value','image_mime']:['*'];
        $items=$this->live($this->table()->whereIn('id',$ids))->orderBy('sort_order')->orderBy('id')->get($columns)->filter(fn($row)=>$this->eligible($row,$uid))->map(fn($row)=>$this->view($row,$compact))->values();
        return $this->json(['configured'=>$configured,'items'=>$items]);
    }
    public function claim(Request $r)
    {
        $uid=$this->user($r);
        $d=$r->validate(['session_key'=>'required|uuid','compact'=>'sometimes|boolean']);
        return DB::transaction(function()use($uid,$d){
            // Lock user so concurrent devices cannot both claim the same campaign.
            DB::table('users')->where('id',$uid)->lockForUpdate()->first();
            $ids=$this->live($this->table()->where('kind','popup'))->orderBy('sort_order')->orderBy('id')->pluck('id');
            foreach($ids as $id){
                $compact=(bool)($d['compact']??false);
                $columns=$compact?['id','kind','title','body','destination','topic_id','target_type','target_value','image_mime','frequency','max_views']:['*'];
                $row=$this->live($this->table()->where('id',$id))->lockForUpdate()->first($columns);
                if(!$row||!$this->eligible($row,$uid))continue;
                $key=match($row->frequency){
                    'once'=>'once','daily'=>'day:'.now('Asia/Ho_Chi_Minh')->format('Y-m-d'),
                    default=>'session:'.strtolower($d['session_key']),
                };
                $q=$this->impressions()->where('campaign_id',$id)->where('user_id',$uid);
                if((clone $q)->where('delivery_key',$key)->exists())continue;
                if($row->frequency==='limited' && (clone $q)->count()>=$row->max_views)continue;
                // Once remains lifetime-once even if the admin changes frequency.
                if($row->frequency==='once' && (clone $q)->exists())continue;
                $impression=$this->impressions()->insertGetId(['campaign_id'=>$id,'user_id'=>$uid,'delivery_key'=>$key,'created_at'=>now()]);
                return $this->json(['popup'=>$this->view($row,$compact)+['impression_id'=>$impression]]);
            }
            return $this->json(['popup'=>null]);
        },3);
    }
    /** Fetch an image separately only after the caller is authorized for its live campaign. */
    public function image(Request $r,int $campaign)
    {
        $uid=$this->user($r);
        $row=$this->live($this->table()->where('id',$campaign))->first();
        abort_unless($row&&$this->eligible($row,$uid),404);
        if($row->kind==='popup')abort_unless($this->impressions()->where('campaign_id',$campaign)->where('user_id',$uid)->exists(),404);
        return $this->json(['image'=>$row->image_base64?'data:'.$row->image_mime.';base64,'.$row->image_base64:null]);
    }

    public function event(Request $r,int $impression)
    {
        $uid=$this->user($r);
        $d=$r->validate(['event'=>'required|in:clicked,dismissed']);
        $column=$d['event'].'_at';
        $q=$this->impressions()->where('id',$impression)->where('user_id',$uid);
        abort_unless((clone $q)->exists(),404);
        $q->whereNull($column)->update([$column=>now()]);
        return $this->json(['ok'=>true]);
    }

    private function metadata()
    {
        return $this->table()->select('id','kind','title','body','badge','image_mime','target_type','target_value','destination','topic_id','frequency','max_views','sort_order','status','starts_at','ends_at','updated_at');
    }
    public function index(Request $r)
    {
        $kind=$r->query('kind','banner')==='popup'?'popup':'banner';
        $rows=$this->metadata()->where('kind',$kind)->orderBy('sort_order')->orderByDesc('id')->paginate(15)->withQueryString();
        $stats=$this->impressions()->whereIn('campaign_id',$rows->pluck('id'))->groupBy('campaign_id')->selectRaw('campaign_id,count(*) as views,count(distinct user_id) as people,count(clicked_at) as clicks,count(dismissed_at) as dismissals')->get()->keyBy('campaign_id');
        $edit=$r->query('edit')?$this->metadata()->where('id',(int)$r->query('edit'))->where('kind',$kind)->first():null;
        $limits=CampaignText::limits($kind);
        return response()->view('admin-miniapp-campaigns',compact('kind','rows','edit','stats','limits'))->header('Cache-Control','private, no-store');
    }
    public function adminImage(int $campaign)
    {
        $row=$this->table()->where('id',$campaign)->first(['image_mime','image_base64']);
        abort_unless($row?->image_base64,404);
        return response(base64_decode($row->image_base64,true),200,['Content-Type'=>$row->image_mime,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
    public function save(Request $r,?int $campaign=null)
    {
        $limits=CampaignText::limits($r->input('kind')==='popup'?'popup':'banner');
        $d=$r->validate([
            'kind'=>'required|in:banner,popup','title'=>'required|string|max:'.$limits['title'],'body'=>'nullable|string|max:'.$limits['body'],
            'badge'=>'exclude_unless:kind,banner|nullable|string|max:'.CampaignText::limits('banner')['badge'],
            'image'=>'nullable|file|image|mimes:jpg,jpeg,png,webp|max:1024|dimensions:max_width=3000,max_height=3000',
            'target_type'=>'required|in:all,residents,guest,role,building,apartment,group,user','target_value'=>'nullable|string|max:100',
            'destination'=>'nullable|in:topic,minicrm,service-requests,requests,forum,notifications','topic_id'=>'nullable|integer|min:1|required_if:destination,topic',
            'frequency'=>'required|in:once,daily,session,limited','max_views'=>'required|integer|min:1|max:100','sort_order'=>'required|integer|min:0|max:10000',
            'starts_at'=>'nullable|date_format:Y-m-d\TH:i','ends_at'=>'nullable|date_format:Y-m-d\TH:i',
            'status'=>'required|in:draft,active,paused,ended',
        ], ['title.max'=>'Tiêu đề tối đa :max ký tự.','body.max'=>'Nội dung tối đa :max ký tự.','badge.max'=>'Nhãn banner tối đa :max ký tự.']);
        if (!empty($d['starts_at']) && !empty($d['ends_at']) && $d['ends_at'] <= $d['starts_at']) throw ValidationException::withMessages(['ends_at'=>'Ngày kết thúc phải sau ngày bắt đầu.']);
        $target=$d['target_value']??null;
        $valid=match($d['target_type']){
            'all','residents','guest'=>true,
            'role'=>in_array($target,Crm::ROLES,true),
            'building'=>filled($target)&&Crm::table('apartments')->where('building',$target)->exists(),
            'apartment'=>ctype_digit((string)$target)&&Crm::table('apartments')->where('id',(int)$target)->exists(),
            'group'=>ctype_digit((string)$target)&&Crm::table('groups')->where('id',(int)$target)->exists(),
            'user'=>ctype_digit((string)$target)&&DB::table('users')->where('id',(int)$target)->exists(),
            default=>false,
        };
        if(!$valid)throw ValidationException::withMessages(['target_value'=>'Đối tượng không tồn tại hoặc chưa hợp lệ.']);
        $d['target_value']=in_array($d['target_type'],['all','residents','guest'],true)?null:$target;
        if(in_array($d['target_type'],['apartment','group','user'],true))$d['target_value']=(string)(int)$target;
        $d['destination']=$d['destination']??null;
        $d['topic_id']=$d['destination']==='topic'?$d['topic_id']:null;
        foreach(['starts_at','ends_at'] as $key)$d[$key]=isset($d[$key])?Carbon::createFromFormat('Y-m-d\TH:i',$d[$key],'Asia/Ho_Chi_Minh')->utc()->format('Y-m-d H:i:s'):null;
        if(isset($d['image'])){
            $file=$d['image'];$d['image_mime']=$file->getMimeType();
            abort_unless(in_array($d['image_mime'],['image/jpeg','image/png','image/webp'],true),422);
            $d['image_base64']=base64_encode($file->get());
        }
        unset($d['image']);
        DB::transaction(function()use($d,$campaign){
            if($campaign){
                $old=$this->table()->where('id',$campaign)->lockForUpdate()->first();
                abort_unless($old&&$old->kind===$d['kind'],404);
                abort_if($old->status==='ended',409,'Chiến dịch đã kết thúc. Hãy tạo chiến dịch mới.');
                $this->table()->where('id',$campaign)->update($d+['updated_at'=>now()]);
            }else $this->table()->insert($d+['created_at'=>now(),'updated_at'=>now()]);
        },3);
        return redirect()->route('admin.campaigns.index',['kind'=>$d['kind']])->with('saved','Đã lưu chiến dịch.');
    }
}
