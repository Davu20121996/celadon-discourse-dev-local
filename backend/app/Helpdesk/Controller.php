<?php
namespace App\Helpdesk;

use App\MiniCrm\Services\Crm;
use App\MiniCrm\Services\GlpiSlots;
use App\Models\User;
use App\Services\GlpiApiException;
use App\Services\GlpiClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class Controller
{
    public const ASSET_LABELS=['parking'=>'Ô xe ô tô','resident_card'=>'Thẻ cư dân','car_card'=>'Thẻ xe ô tô'];
    private const ROLE_LABELS = ['owner'=>'Chủ hộ','co_owner'=>'Đồng sở hữu','tenant_representative'=>'Khách thuê đại diện','resident'=>'Cư dân','visitor'=>'Khách vãng lai'];
    /** Creation is independent of apartment-wide ticket visibility. */
    private const TICKET_ROLES = Crm::ROLES;
    private function tickets() { return DB::table('helpdesk_tickets')->whereNull('deleted_at'); }
    private function replies() { return DB::table('helpdesk_replies'); }
    private function user(Request $r) { return $r->attributes->get('helpdesk_user'); }
    private function own(Request $r, string $id): object
    {
        $row = RequestFeed::helpdesk((int)$this->user($r)->id)->where('id',$id)->first();
        abort_unless($row,404);
        return $row;
    }

    private function categories(string $kind): array
    {
        return Categories::active($kind);
    }

    /** Apartments where user has a ticket-eligible role. */
    private function apartments(int $user): array
    {
        return Crm::operationalMemberships()->where('user_id',$user)->whereIn('role',self::TICKET_ROLES)
            ->join('minicrm_apartments as apt','apt.id','=','minicrm_memberships.apartment_id')
            ->orderBy('apt.code')->get(['apt.id','apt.code','apt.building','apt.building_defaulted','minicrm_memberships.role','minicrm_memberships.id as membership_id'])->all();
    }

    /** Residents may report shared apartment/parking assets and their own cards only. */
    private function ticketTargetsFor(object $apartment): array
    {
        $targets=GlpiSlots::ticketTargets((int)$apartment->id);
        if($apartment->role!=='resident')return $targets;
        $own=Crm::table('cards')->where('membership_id',$apartment->membership_id)->pluck('id')->map(fn($id)=>(int)$id)->all();
        return array_values(array_filter($targets,fn($target)=>$target['kind']==='parking'||in_array((int)$target['id'],$own,true)));
    }

    private function roles(array $apartments, ?object $selected=null): array
    {
        if ($selected) return [$selected->role];
        $roles=array_values(array_intersect(self::TICKET_ROLES,array_column($apartments,'role')));
        return $roles ?: ['visitor'];
    }

    /** Whether the current user has at least one ticket-eligible membership. */
    private function canCreateTicket(int $user): bool
    {
        return Crm::operationalMemberships()->where('user_id',$user)->whereIn('role',self::TICKET_ROLES)->exists();
    }

    private function canRequestService(array $apartments, ?object $selected=null): bool
    {
        return $selected ? in_array($selected->role,Crm::MANAGERS,true) : (bool)array_intersect(array_column($apartments,'role'),Crm::MANAGERS);
    }

    public function catalog(Request $r)
    {
        $uid=$this->user($r)->id;
        $apartments=$this->apartments($uid);
        $canRequest=$this->canRequestService($apartments);
        foreach($apartments as $apt){
            $apt->can_request_services=$this->canRequestService($apartments,$apt);
            $apt->assets=array_map(fn($target)=>['kind'=>$target['kind'],'id'=>$target['id'],'code'=>$target['code'],'label'=>self::ASSET_LABELS[$target['kind']]],$this->ticketTargetsFor($apt));
            $apt->tower=self::tower($apt);
            unset($apt->membership_id,$apt->building,$apt->building_defaulted);
        }
        $types=[
                ['id'=>'incident','label'=>'Báo sự cố','categories'=>$this->categories('incident')],
                ...($canRequest ? [['id'=>'request','label'=>'Yêu cầu dịch vụ','categories'=>$this->categories('request')]] : []),
        ];
        return response()->json(['data'=>[
            'types'=>$types,
            'services'=>ServiceCatalog::items($types,$apartments),
            'apartments'=>$apartments,'resident_roles'=>$this->roles($apartments),'requester_name'=>$this->user($r)->name,
            'urgencies'=>[1,2,3,4,5],'impacts'=>[1,2,3,4,5],
            'can_create_ticket'=>$this->canCreateTicket($uid),
            'can_request_services'=>$canRequest,
            'demo_enabled'=>Demo::enabled(),
        ]]);
    }

    private static function tower(?object $apt): ?string
    {
        if(!$apt||$apt->building_defaulted)return null;
        $name=trim((string)$apt->building);
        return preg_match('/^(?:Tháp\s+)?(A[5-8])$/iu',$name,$m)?'Tháp '.strtoupper($m[1]):null;
    }

    private function requester(Request $r, GlpiClient $client, bool $diagnostics=false): int
    {
        $subject = $this->user($r)->bridge_subject;
        abort_unless(is_string($subject) && preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/',$subject),409,'helpdesk_identity_missing');
        try { $id = $client->helpdeskRequester('zalo-'.$subject); }
        catch (GlpiApiException $e) { abort(503,$diagnostics?$e->getMessage():'helpdesk_glpi_unavailable'); }
        abort_unless($id > 0,409,'helpdesk_identity_missing');
        return $id;
    }

    private function queuedFailure($q, string $message)
    {
        (clone $q)->where('sync_state','queued')->whereNull('glpi_id')->update(['sync_error'=>$message,'updated_at'=>now()]);
        return response()->json(['data'=>$this->presentation($q->first())],202);
    }

    private function requesterForExistingTicket(Request $r, GlpiClient $client, object $row): int
    {
        // The owner is already verified locally by own(). For shared-requester
        // tickets the remote UUID marker is additionally verified by refresh().
        return $row->requester_mode==='service'||(int)$row->user_id!==(int)$this->user($r)->id?(int)$row->requester_id:$this->requester($r,$client);
    }

    private function presentation(object $row): array
    {
        $demo=$row->sync_state==='demo';
        $status=$demo?(int)$row->demo_status:($row->sync_state==='synced'?$row->remote_status:null);
        return [
            'id'=>$row->id,'ticket_number'=>$row->sync_state === 'synced' ? $row->glpi_id : null,
            'is_demo'=>$demo,'demo_number'=>$demo?Demo::number($row):null,
            'title'=>$row->title,'kind'=>$row->kind,'location'=>$row->location,'category_label'=>$row->category_label??null,'resident_roles'=>json_decode($row->resident_roles ?? 'null',true),
            'urgency'=>(int)$row->urgency,'impact'=>$row->impact===null?null:(int)$row->impact,'tower'=>$row->tower,'status'=>$status,
            'progress'=>$demo?($status===7?'rejected':self::progress($status,null)):($row->sync_state === 'synced' ? self::progress($row->remote_status,$row->remote_validation) : 'submitted'),
            'sync_state'=>$row->sync_state,'checked_at'=>$row->checked_at,
            'sla'=>RequestFeed::sla($row->sla_due_at??null,$row->sla_resolved_at??null,$demo?'unknown':self::progress($row->remote_status,$row->remote_validation)),
            'created_at'=>\Illuminate\Support\Carbon::parse($row->created_at)->toISOString(),
        ];
    }

    private static function progress($status,$validation): string
    {
        if ((int)$validation===4) return 'rejected';
        return match ((int)$status) {1,10=>'submitted',3=>'received',2,4=>'processing',5,6=>'done',default=>'unknown'};
    }

    private function filterProgress($query, string $progress): void
    {
        if ($progress==='all') return;
        $query->where(function($q)use($progress){
            $q->where(function($real)use($progress){$real->where('sync_state','!=','demo');$this->filterRemoteProgress($real,$progress);});
            $statuses=match($progress){'submitted'=>[1],'received'=>[3],'processing'=>[2,4],'solved'=>[5],'closed'=>[6],'done'=>[5,6],'rejected'=>[7],'open'=>[1,2,3,4,5],default=>[]};
            $q->orWhere(fn($demo)=>$demo->where('sync_state','demo')->whereIn('demo_status',$statuses));
        });
    }

    private function filterRemoteProgress($query, string $progress): void
    {
        $notRejected=fn ($q)=>$q->whereNull('remote_validation')->orWhere('remote_validation','!=',4);
        if ($progress==='rejected') $query->where('sync_state','synced')->where('remote_validation',4);
        elseif ($progress==='closed') $query->where('sync_state','synced')->where($notRejected)->where('remote_status',6);
        elseif ($progress==='solved') $query->where('sync_state','synced')->where($notRejected)->where('remote_status',5);
        elseif ($progress==='open') $query->where(fn ($q)=>$q->where('sync_state','!=','synced')->orWhere(fn ($q)=>$q->where($notRejected)->where(fn ($q)=>$q->whereNull('remote_status')->orWhere('remote_status','!=',6))));
        elseif ($progress==='submitted') $query->where(fn ($q)=>$q->where('sync_state','!=','synced')->orWhere(fn ($q)=>$q->where($notRejected)->whereIn('remote_status',[1,10])));
        elseif (in_array($progress,['received','processing','done'],true)) $query->where('sync_state','synced')->where($notRejected)->whereIn('remote_status',match($progress){'received'=>[3],'processing'=>[2,4],default=>[5,6]});
    }
    public function index(Request $r)
    {
        $filters = $r->validate(['q'=>'nullable|string|max:140','status'=>'nullable|in:all,open,closed,submitted,received,processing,done,solved,rejected','page'=>'nullable|integer|min:1|max:10000']);
        $query = RequestFeed::helpdesk((int)$this->user($r)->id);
        $this->filterProgress($query,$filters['status'] ?? 'all');
        if (trim($filters['q'] ?? '') !== '') {
            $search = trim($filters['q']);
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(title) LIKE ?', ['%'.mb_strtolower($search).'%']);
                if (ctype_digit(ltrim($search,'#'))) $q->orWhere('glpi_id',(int)ltrim($search,'#'));
                if (preg_match('/^#?demo-([a-f0-9]{1,8})$/i',$search,$match)) $q->orWhere(fn($demo)=>$demo->where('sync_state','demo')->whereRaw('LOWER(CAST(id AS TEXT)) LIKE ?',[strtolower($match[1]).'%']));
            });
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(20);
        return response()->json(['data'=>array_map($this->presentation(...),$page->items()),'meta'=>['page'=>$page->currentPage(),'last_page'=>$page->lastPage()]]);
    }
    public function summary(Request $r)
    {
        $query=RequestFeed::helpdesk((int)$this->user($r)->id);
        $this->filterProgress($query,'open');
        $count=$query->count();
        return response()->json(['data'=>['open_count'=>$count]]);
    }
    public function create(Request $r)
    {
        $d = $r->validate([
            'request_key'=>'required|uuid','kind'=>'required|in:incident,request',
            'category_id'=>'required|integer|min:1','urgency'=>'required|integer|between:1,5','impact'=>'nullable|integer|between:1,5',
            'title'=>'required|string|max:140','description'=>'required|string|max:5000',
            'apartment_id'=>'nullable|integer|min:1',
            'asset_kind'=>'nullable|required_with:asset_local_id|in:parking,resident_card,car_card',
            'asset_local_id'=>'nullable|required_with:asset_kind|integer|min:1',
            'service_fields'=>'sometimes|array',
        ]);
        if (!empty($d['service_fields'])) {
            $serviceCategory=Categories::find($d['kind'],(int)$d['category_id']);
            abort_unless($serviceCategory,422,'helpdesk_category_invalid');
            $fields=collect(ServiceCatalog::extraFields($d['kind'],$serviceCategory['asset_kind']??null))->keyBy('key');
            $lines=[];
            foreach ($d['service_fields'] as $field=>$value) {
                abort_unless($fields->has($field)&&is_string($value)&&mb_strlen($value)<=$fields[$field]['max_length'],422,'helpdesk_service_field_invalid');
            }
            // Stable order preserves the request-key fingerprint across retries.
            foreach ($fields as $field=>$definition) {
                $value=trim($d['service_fields'][$field]??'');
                if ($value!=='') $lines[]=$definition['label'].': '.$value;
            }
            if ($lines) $d['description'] .= "\n\n".implode("\n",$lines);
            abort_unless(mb_strlen($d['description'])<=5000,422,'helpdesk_service_description_too_long');
        }
        $uid = $this->user($r)->id;
        $key = strtolower($d['request_key']);
        $fingerprint=[$d['kind'],(int)$d['category_id'],(int)$d['urgency'],$d['title'],$d['description'],(int)($d['apartment_id'] ?? 0)];
        $assetKind=$d['asset_kind']??null;$assetLocalId=isset($d['asset_local_id'])?(int)$d['asset_local_id']:null;
        if($assetKind)$fingerprint=array_merge($fingerprint,[$assetKind,$assetLocalId]);
        if(isset($d['impact']))$fingerprint[]=['impact'=>(int)$d['impact']];
        $hash = hash('sha256',json_encode($fingerprint,JSON_THROW_ON_ERROR));
        $existing = DB::table('helpdesk_tickets')->where('user_id',$uid)->where('request_key',$key)->first();
        abort_if($existing && $existing->deleted_at,410,'helpdesk_ticket_unavailable');
        if ($existing) {
            abort_unless(hash_equals($existing->payload_hash,$hash),409,'helpdesk_key_conflict');
            if ($existing->sync_state !== 'queued') return response()->json(['data'=>$this->presentation($existing)]);
        }
        $category=Categories::find($d['kind'],(int)$d['category_id']);
        abort_unless($existing || ($category && $category['is_active']),422,'helpdesk_category_invalid');
        $apartments=$this->apartments($uid);
        $demo=!$existing && Demo::enabled();
        if ($demo) abort_unless($apartments,403,'helpdesk_apartment_forbidden');
        $apt=null;
        $location = 'Khu vực chung';
        if (!empty($d['apartment_id'])) {
            $apt = collect($apartments)->firstWhere('id',(int)$d['apartment_id']);
            abort_unless($apt,403,'helpdesk_apartment_forbidden');
            $location = 'Căn hộ '.$apt->code;
        }
        // Roles are derived from active memberships, never from submitted tags.
        // Previously accepted requests may retry their original immutable payload.
        if (!$existing && $d['kind']==='request') abort_unless($this->canRequestService($apartments,$apt),403,'helpdesk_service_forbidden');
        // An asset category classifies a ticket independently of whether a
        // resident knows the precise physical asset. A selected asset, if any,
        // must still match the category and belong to the authorized apartment.
        // Keep retries of older tickets valid even after staff changes the catalog.
        if(!$existing&&($requiredKind=$category['asset_kind']??null)){
            abort_unless($apt,422,'helpdesk_asset_requires_apartment');
            abort_unless($assetKind===null||$requiredKind===$assetKind,422,'helpdesk_category_asset_mismatch');
            if($requiredKind!=='apartment'&&$assetKind===null)$location.=' · '.self::ASSET_LABELS[$requiredKind].' (chưa chọn tài sản cụ thể'.($d['kind']==='request'?'; có thể yêu cầu cấp mới':'').')';
        }
        $entity = (int)config('helpdesk.entity_id');
        $target=null;
        if($assetKind){
            abort_unless($apt,422,'helpdesk_asset_requires_apartment');
            $target=collect($this->ticketTargetsFor($apt))->first(fn($t)=>$t['kind']===$assetKind&&$t['id']===$assetLocalId);
            abort_unless($target,403,'helpdesk_asset_forbidden');
            abort_unless(!$existing||$existing->asset_code===$target['code'],409,'helpdesk_asset_changed');
            $location.=' · '.self::ASSET_LABELS[$assetKind].' '.$target['code'];
        }
        $residentRoles=json_encode($this->roles($apartments,$apt),JSON_THROW_ON_ERROR);
        $this->tickets()->insertOrIgnore([
            'id'=>(string)Str::uuid(),'user_id'=>$uid,'request_key'=>$key,'payload_hash'=>$hash,
            'requester_id'=>0,'entity_id'=>$entity,'kind'=>$d['kind'],'category_id'=>$d['category_id'],'category_label'=>$category['label']??null,
            'urgency'=>$d['urgency'],'impact'=>$d['impact']??null,'tower'=>self::tower($apt),'title'=>$d['title'],'description'=>$d['description'],'location'=>$location,'resident_roles'=>$residentRoles,
            'apartment_id'=>$d['apartment_id'] ?? null,'asset_kind'=>$assetKind,'asset_local_id'=>$assetLocalId,'asset_code'=>$target['code']??null,'sync_state'=>$demo?'demo':'queued','demo_status'=>$demo?1:null,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $row = $this->tickets()->where('user_id',$uid)->where('request_key',$key)->first();
        abort_unless($row && hash_equals($row->payload_hash,$hash) && (int)$row->entity_id === $entity,409,'helpdesk_key_conflict');
        if ($row->sync_state!=='queued') return response()->json(['data'=>$this->presentation($row)],$demo && $row->sync_state==='demo'?201:200);
        $q = $this->tickets()->where('id',$row->id);
        // Preserve the role at submission across retries; older queued tickets have no snapshot yet.
        if ($row->resident_roles===null && $row->sync_state==='queued') {
            (clone $q)->where('sync_state','queued')->whereNull('resident_roles')->update(['resident_roles'=>$residentRoles]);
        }
        // A queued ticket has no remote ID and no ambiguous POST. Permit an
        // explicitly configured move from resident requester to the shared account.
        // Already created or uncertain tickets never change requester.
        $configuredMode=(string)config('helpdesk.requester_mode','service');
        $switchToService=$configuredMode==='service'&&$row->requester_mode==='resident'&&$row->sync_state==='queued'&&!$row->glpi_id;
        $requesterMode=(int)$row->requester_id>0&&!$switchToService?$row->requester_mode:$configuredMode;
        if(!in_array($requesterMode,['service','resident'],true))return $this->queuedFailure($q,'Invalid HELPDESK_REQUESTER_MODE.');
        try {
            $client=GlpiClient::configured();
            $requester=$requesterMode==='service'?$client->authenticatedUserId():$this->requester($r,$client,true);
        }
        catch (GlpiApiException $e) { return $this->queuedFailure($q,$e->getMessage()); }
        catch (HttpExceptionInterface $e) {
            if (!in_array($e->getStatusCode(),[409,503],true)) throw $e;
            return $this->queuedFailure($q,$e->getStatusCode()===409?'GLPI requester not found: check active Zalo-linked GLPI account and User read permission.':$e->getMessage());
        }
        abort_unless($switchToService || (int)$row->requester_id===0 || (int)$row->requester_id===$requester,409,'helpdesk_key_conflict');
        // Use only a server-verified apartment mapping. Common-area tickets have no asset.
        $asset=null;$generalWithoutLink=false;
        if($row->apartment_id){
            // ITIL classification is independent of associated-item capability.
            // A safely queued ticket has no confirmed remote creation; preserve
            // the asset code in text even if a prior attempt pinned an asset.
            try{$generalWithoutLink=!$client->supportsTicketAssetLinks();}
            catch(GlpiApiException $e){return $this->queuedFailure($q,$e->getMessage());}
        }
        if($row->apartment_id&&!$generalWithoutLink){
            try{$asset=$row->asset_kind?GlpiSlots::ticketTarget($client,(int)$row->apartment_id,$row->asset_kind,(int)$row->asset_local_id,$row->asset_code,$entity):GlpiSlots::ticketApartment($client,(int)$row->apartment_id,$entity);}
            catch(GlpiApiException $e){return $this->queuedFailure($q,$e->getMessage());}
            if(!$asset)return $this->queuedFailure($q,'GLPI asset mapping missing or not verified in the configured entity.');
            $previousAsset=$row->asset_kind?$row->glpi_target_asset_id:$row->glpi_apartment_asset_id;
            abort_unless(!$previousAsset||(int)$previousAsset===$asset,409,'helpdesk_key_conflict');
        }

        try{$client->assertTicketCapabilities($requester,$asset);}
        catch(GlpiApiException $e){return $this->queuedFailure($q,$e->getMessage());}
        if ((clone $q)->where('sync_state','queued')->whereNull('glpi_id')->where('requester_id',(int)$row->requester_id)->update(['sync_state'=>'working','sync_error'=>null,'requester_id'=>$requester,'requester_mode'=>$requesterMode,($row->asset_kind?'glpi_target_asset_id':'glpi_apartment_asset_id')=>$asset,'updated_at'=>now()])) {
            $row=(clone $q)->first();
            $roleLabels=array_map(fn ($role)=>self::ROLE_LABELS[$role] ?? $role,json_decode($row->resident_roles,true) ?? []);
            $categoryLabel=$row->category_label??$category['label']??null;
            // A local category is classified in the ticket text; GLPI receives
            // category 0 (general) until an explicit remote mapping is added.
            try {
                $formFields=$row->impact!==null?$client->ticketFormFields((int)$row->impact,$row->tower,$row->id,$entity,\Illuminate\Support\Carbon::parse($row->created_at)->toISOString()):[];
                $remote = $client->createItem('Ticket',[
                    'name'=>self::remoteTitle($row),'content'=>self::html($row->description."\n\nVị trí: ".$row->location.($row->tower?"\nTháp: ".$row->tower:'').($row->impact!==null?"\nMức độ ảnh hưởng: ".$row->impact."/5":'')."\nPhân loại cư dân: ".implode(', ',$roleLabels).($requesterMode==='service'?"\nNgười gửi Mini App: ".$this->user($r)->name." (MiniCRM #".$row->user_id.")":'').($categoryLabel?"\nDanh mục: ".$categoryLabel:'').($generalWithoutLink?"\n".(!empty($category['glpi_id'])?'Danh mục ITIL GLPI':'GLPI chung').": thông tin tài sản được ghi trong nội dung, chưa có quan hệ asset qua API.":'')),
                    'type'=>Categories::ticketType($row->kind),'urgency'=>(int)$row->urgency,
                    'itilcategories_id'=>(int)($category['glpi_id']??0),'entities_id'=>$entity,
                    '_users_id_requester'=>$requester,
                ]+$formFields);
                $q->update(['glpi_id'=>$remote,'sync_state'=>'checking','description'=>null,'updated_at'=>now()]);
            } catch (GlpiApiException $e) {
                $q->update(['sync_state'=>$e->createRejected ? 'queued' : 'uncertain','sync_error'=>$e->getMessage(),'updated_at'=>now()]);
            }
            self::refresh($q->first(),$client);
        }
        $row = $q->first();
        return response()->json(['data'=>$this->presentation($row)],$row->sync_state === 'synced' ? 201 : 202);
    }

    public function retry(Request $r,string $id)
    {
        $row = $this->own($r,$id);
        abort_unless((int)$row->user_id===(int)$this->user($r)->id,404);
        abort_unless($row->sync_state === 'queued' && !$row->glpi_id && $row->description !== null,409,'helpdesk_ticket_unavailable');
        $r->replace([
            'request_key'=>$row->request_key,'kind'=>$row->kind,'category_id'=>(int)$row->category_id,
            'urgency'=>(int)$row->urgency,'impact'=>$row->impact,'title'=>$row->title,'description'=>$row->description,
            'apartment_id'=>$row->apartment_id === null ? null : (int)$row->apartment_id,
            'asset_kind'=>$row->asset_kind,'asset_local_id'=>$row->asset_local_id,
        ]);
        return $this->create($r);
    }

    public function retryForAdmin(Request $r,string $id)
    {
        Crm::allow($r,'bql');
        abort_unless(config('helpdesk.enabled')&&!config('bridge.mock_mode'),503,'helpdesk_disabled');
        $row=$this->tickets()->where('id',$id)->first();
        abort_unless($row,404);
        abort_if(Crm::table('ticket_trash')->where('reference','helpdesk:'.$id)->exists(),404);
        $user=User::find($row->user_id);
        abort_unless($user,409,'helpdesk_identity_missing');
        // Staff can resubmit only the stored request, with the original resident identity.
        // The normal retry path revalidates membership, asset, entity and request key.
        $r->attributes->set('helpdesk_user',$user);
        $result=$this->retry($r,$id);
        Crm::audit($r,'helpdesk.retry','settings',1,['reference'=>'helpdesk:'.$id]);
        return $result->header('Cache-Control','private, no-store');
    }

    public function refreshForAdmin(Request $r,string $id)
    {
        Crm::allow($r,'bql');
        abort_unless(config('helpdesk.enabled')&&!config('bridge.mock_mode'),503,'helpdesk_disabled');
        $q=$this->tickets()->where('id',$id);
        $row=$q->first();
        abort_unless($row,404);
        abort_if(Crm::table('ticket_trash')->where('reference','helpdesk:'.$id)->exists(),404);
        abort_unless($row->requester_id>0&&$row->sync_state!=='demo'&&($row->glpi_id||in_array($row->sync_state,['uncertain','working'],true)),409,'helpdesk_ticket_unavailable');
        // An active request may still be creating the GLPI ticket. Do not reconcile it early.
        abort_if($row->sync_state==='working'&&\Illuminate\Support\Carbon::parse($row->updated_at)->gt(now()->subMinutes(2)),409,'helpdesk_ticket_unavailable');
        try {
            $snapshot=self::refresh($row,GlpiClient::configured());
        } catch (GlpiApiException $e) {
            $q->update(['sync_error'=>$e->getMessage()]);
            $snapshot=null;
        }
        $row=$q->first();
        abort_unless($row,404);
        return response()->json(['data'=>$this->presentation($row)+['live'=>$snapshot!==null,'sync_error'=>$row->sync_error]],$snapshot?200:202)->header('Cache-Control','private, no-store');
    }

    /** Operational acceptance of a new support ticket, not an ITIL validation decision. */
    public function acceptForAdmin(Request $r,string $id)
    {
        return $this->changeForAdmin($r,$id,'accept');
    }

    public function statusForAdmin(Request $r,string $id)
    {
        $data=$r->validate(['action'=>'required|in:solve,close,reject']);
        return $this->changeForAdmin($r,$id,$data['action']);
    }

    private function changeForAdmin(Request $r,string $id,string $action)
    {
        Crm::allow($r,'bql');
        abort_unless(config('helpdesk.enabled')&&!config('bridge.mock_mode'),503,'helpdesk_disabled');
        $lock=\Illuminate\Support\Facades\Cache::lock('helpdesk-admin-accept-'.$id,120);
        abort_unless($lock->get(),409,'Ticket is being updated. Reload and retry.');
        try {
            $q=$this->tickets()->where('id',$id);
            $row=(clone $q)->first();
            abort_unless($row&&!Crm::table('ticket_trash')->where('reference','helpdesk:'.$id)->exists(),404);
            abort_unless($row->sync_state==='synced'&&$row->glpi_id&&$row->requester_id>0,409,'Ticket not synced to GLPI.');
            $client=GlpiClient::configured();
            $read=function()use($client,$row){
                $snapshot=$client->helpdeskSnapshot((int)$row->glpi_id,(int)$row->requester_id,(int)$row->entity_id,false);
                if(!$snapshot||($snapshot['ticket']['name']??null)!==self::remoteTitle($row))throw new GlpiApiException('GLPI ticket identity verification failed.');
                return $snapshot['ticket'];
            };
            $save=function(array $ticket)use($q){
                (clone $q)->update(['remote_status'=>(int)($ticket['status']??0),'remote_validation'=>isset($ticket['global_validation'])?(int)$ticket['global_validation']:null,'checked_at'=>now(),'updated_at'=>now(),'sync_error'=>null]+RequestFeed::slaFields($ticket));
            };
            $target=match($action){'accept'=>2,'solve'=>5,default=>6};
            $confirmed=function(array $ticket)use($target,$action){
                $status=(int)($ticket['status']??0);$validation=(int)($ticket['global_validation']??0);
                if($action==='reject')return $status===6&&$validation===4;
                return !in_array($validation,[2,4],true)&&($status===$target||($action==='accept'&&in_array($status,[3,4],true)));
            };
            try {
                $ticket=$read();$save($ticket);
                $status=(int)($ticket['status']??0);$validation=(int)($ticket['global_validation']??0);
                if(!$confirmed($ticket)){
                    // Do not overwrite an independent GLPI approval or reopen a finished ticket.
                    abort_if($validation===2||($validation===4&&$action!=='reject')||$status===10,409,'Handle the ITIL approval directly in GLPI.');
                    abort_if($action==='reject'&&!in_array($validation,[0,1,4],true),409,'Existing GLPI approval must be handled directly in GLPI.');
                    $allowed=match($action){'accept'=>[1],'solve'=>[2,3,4],'close'=>[2,3,4,5],default=>[1,2,3,4]};
                    abort_unless(in_array($status,$allowed,true),409,'Ticket state does not allow this action.');
                    // Confirm refusal first: a server ignoring this field must not silently close
                    // a ticket as successful. A confirmed refusal can safely retry closure.
                    if($action==='reject'&&$validation!==4){
                        try{$client->updateItem('Ticket',(int)$row->glpi_id,['global_validation'=>4],(int)$row->entity_id);}
                        catch(GlpiApiException $e){
                            $ticket=$read();$save($ticket);
                            if((int)($ticket['global_validation']??0)!==4)throw $e;
                        }
                        $ticket=$read();$save($ticket);
                        if((int)($ticket['global_validation']??0)!==4)throw new GlpiApiException('GLPI did not confirm ticket refusal; ticket was not closed.');
                    }
                    $input=['status'=>$target];
                    try{$client->updateItem('Ticket',(int)$row->glpi_id,$input,(int)$row->entity_id);}
                    catch(GlpiApiException $e){
                        // A lost response can still mean the write succeeded; read before retrying.
                        $ticket=$read();$save($ticket);
                        if(!$confirmed($ticket))throw $e;
                    }
                    $ticket=$read();$save($ticket);
                    if(!$confirmed($ticket))throw new GlpiApiException('GLPI did not confirm ticket status: '.$action.'.');
                    Crm::audit($r,'helpdesk.'.$action,'settings',1,['reference'=>'helpdesk:'.$id,'glpi_id'=>$row->glpi_id,'remote_status'=>$target]);
                }
                return response()->json(['data'=>$this->presentation((clone $q)->first())+['live'=>true,'accepted'=>$action==='accept','updated'=>true]],200)->header('Cache-Control','private, no-store');
            } catch(GlpiApiException $e) {
                (clone $q)->update(['sync_error'=>$e->getMessage()]);
                return response()->json(['data'=>$this->presentation((clone $q)->first())+['live'=>false,'accepted'=>false,'updated'=>false,'sync_error'=>$e->getMessage()]],202)->header('Cache-Control','private, no-store');
            }
        } finally {$lock->release();}
    }

    public function retryReply(Request $r,string $id,string $replyId)
    {
        $ticket=$this->own($r,$id);
        $reply = $this->replies()->where('ticket_id',$id)->where('id',$replyId)->first();
        abort_unless($reply,404);
        abort_unless((int)($reply->author_user_id??$ticket->user_id)===(int)$this->user($r)->id,404);
        abort_unless($reply->sync_state === 'queued' && !$reply->glpi_id && $reply->body !== null,409,'helpdesk_ticket_unavailable');
        $r->replace(['request_key'=>$reply->request_key,'body'=>$reply->body]);
        return $this->reply($r,$id);
    }

    public static function remoteTitle(object $row): string
    {
        return '[MiniApp '.$row->id.'] '.$row->title;
    }

    private static function html(string $s): string
    {
        return nl2br(htmlspecialchars($s,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'));
    }
    private static function plain(?string $s): string
    {
        // GLPI stores HTML, sometimes entity encoded. Return text, never HTML.
        return trim(strip_tags(html_entity_decode(preg_replace('/<br\s*\/?\s*>/i',"\n",$s ?? ''),ENT_QUOTES | ENT_HTML5,'UTF-8')));
    }
    private static function residentDescription(?string $s): string
    {
        // The integration adds this diagnostic as the final line of the remote ticket.
        // Keep it available to staff, but not in the resident-facing description.
        return trim(preg_replace('/(?:\r?\n)+(?:Danh mục ITIL GLPI|GLPI chung): thông tin tài sản được ghi trong nội dung, chưa có quan hệ asset qua API\.\s*\z/u','',self::plain($s)));
    }
    public static function refresh(object $row, GlpiClient $client, bool $timeline = false): ?array
    {
        if ($row->sync_state==='demo') return null;
        if($row->deleted_at??null)return null;
        $q = DB::table('helpdesk_tickets')->where('id',$row->id)->whereNull('deleted_at');
        try {
            $remote = $row->glpi_id;
            if (!$remote && in_array($row->sync_state,['uncertain','working'],true)) {
                $remote = $client->findTicketByTitle(self::remoteTitle($row),(int)$row->entity_id);
                if (!$remote) return null;
                $q->update(['glpi_id'=>$remote,'sync_state'=>'checking','description'=>null,'updated_at'=>now()]);
            }
            if (!$remote) return null;
            if(in_array($row->sync_state,['working','uncertain','checking'],true))$client->ensureTicketRequester((int)$remote,(int)$row->requester_id,(int)$row->entity_id,self::remoteTitle($row));
            $snapshot = $client->helpdeskSnapshot((int)$remote,(int)$row->requester_id,(int)$row->entity_id,$timeline);
            if (!$snapshot || ($row->requester_mode==='service'&&!str_starts_with((string)($snapshot['ticket']['name']??''),'[MiniApp '.$row->id.'] '))) {
                $q->update(['sync_state'=>'blocked','sync_error'=>'GLPI ticket requester, entity or MiniApp reference verification failed.','remote_status'=>null,'remote_validation'=>null,'checked_at'=>now(),'updated_at'=>now()]);
                return null;
            }
            if($row->glpi_apartment_asset_id&&!$row->glpi_apartment_linked_at&&$client->supportsTicketAssetLinks()){
                // Verify requester/entity via helpdeskSnapshot before writing the relationship.
                if(GlpiSlots::ticketApartment($client,(int)$row->apartment_id,(int)$row->entity_id)!==(int)$row->glpi_apartment_asset_id)return null;
                $client->ensureTicketApartment((int)$remote,(int)$row->glpi_apartment_asset_id);
                $q->update(['glpi_apartment_linked_at'=>now()]);
            }
            if($row->asset_kind&&$row->glpi_target_asset_id&&!$row->glpi_target_linked_at&&$client->supportsTicketAssetLinks()){
                if(!$row->glpi_target_asset_id||GlpiSlots::ticketTarget($client,(int)$row->apartment_id,$row->asset_kind,(int)$row->asset_local_id,$row->asset_code,(int)$row->entity_id)!==(int)$row->glpi_target_asset_id)return null;
                $client->ensureTicketAsset((int)$remote,$row->asset_kind,(int)$row->glpi_target_asset_id);
                $q->update(['glpi_target_linked_at'=>now()]);
            }
            $q->update(['sync_state'=>'synced','sync_error'=>null,'remote_status'=>(int)($snapshot['ticket']['status'] ?? 0),'remote_validation'=>isset($snapshot['ticket']['global_validation'])?(int)$snapshot['ticket']['global_validation']:null,'checked_at'=>now(),'updated_at'=>now()]+RequestFeed::slaFields($snapshot['ticket']));
            return $snapshot;
        } catch (GlpiApiException $e) {
            $q->update(['sync_error'=>$e->getMessage()]);
            return null;
        }
    }
    public function show(Request $r,string $id)
    {
        $row = $this->own($r,$id);
        if ($row->sync_state==='demo') return response()->json(['data'=>$this->presentation($row)+[
            'description'=>$row->description,'can_reply'=>in_array((int)$row->demo_status,[1,2,3],true),'can_close'=>(int)$row->demo_status===5,
            'live'=>true,'timeline'=>Demo::timeline($id),'pending_replies'=>[],
        ]]);
        $client = GlpiClient::configured();
        if ($row->glpi_id || in_array($row->sync_state,['working','uncertain'],true)) {
            $requester = $this->requesterForExistingTicket($r,$client,$row);
            abort_unless($requester === (int)$row->requester_id,403);
        }
        $snapshot = self::refresh($row,$client,true);
        $row = $this->own($r,$id);
        $data = $this->presentation($row);
        $data['priority']=$snapshot&&isset($snapshot['ticket']['priority'])?(int)$snapshot['ticket']['priority']:null;
        $data['description'] = $snapshot ? self::residentDescription($snapshot['ticket']['content'] ?? '') : ($row->glpi_id ? null : $row->description);
        $data['can_reply'] = $snapshot && $data['progress']!=='rejected' && in_array((int)$row->remote_status,[1,2,3,4],true);
        $data['can_close'] = (int)$row->user_id===(int)$this->user($r)->id && $snapshot !== null && ($snapshot['ticket']['name']??null)===self::remoteTitle($row) && !in_array((int)$row->remote_validation,[2,4],true) && in_array((int)$row->remote_status,[2,4,5],true);
        $data['can_retry'] = (int)$row->user_id===(int)$this->user($r)->id && $row->sync_state==='queued';
        $data['live'] = $snapshot !== null;
        $data['timeline'] = $snapshot ? array_map(fn($f)=>[
            'id'=>(int)($f['id'] ?? 0),'body'=>self::plain($f['content'] ?? ''),
            'created_at'=>$f['date'] ?? null,
        ],$snapshot['followups']) : [];
        if ($snapshot) {
            foreach ($this->replies()->where('ticket_id',$id)->whereIn('sync_state',['working','uncertain'])->get() as $pending) {
                $marker = "[MiniApp ".$pending->id." · requester #".$row->requester_id."]";
                $matches = array_values(array_filter($snapshot['followups'],fn($f)=>str_starts_with(self::plain($f['content'] ?? ''),$marker."\n")));
                if (count($matches) === 1 && (int)($matches[0]['id'] ?? 0)>0) {
                    $this->replies()->where('id',$pending->id)->whereIn('sync_state',['working','uncertain'])->update(['glpi_id'=>(int)$matches[0]['id'],'sync_state'=>'synced','body'=>null,'updated_at'=>now()]);
                }
            }
        }
        $uid=(int)$this->user($r)->id;
        $data['pending_replies'] = $this->replies()->where('ticket_id',$id)->where('sync_state','!=','synced')
            ->where(fn($q)=>$q->where('author_user_id',$uid)->when((int)$row->user_id===$uid,fn($q)=>$q->orWhereNull('author_user_id')))->get(['id','sync_state','created_at']);
        return response()->json(['data'=>$data]);
    }

    public function close(Request $r,string $id)
    {
        $row = $this->own($r,$id);
        abort_unless((int)$row->user_id===(int)$this->user($r)->id,404);
        if ($row->sync_state==='demo') {
            DB::transaction(function()use($r,$id){
                $row=$this->tickets()->where('id',$id)->where('user_id',$this->user($r)->id)->where('sync_state','demo')->lockForUpdate()->first();
                abort_unless($row && in_array((int)$row->demo_status,[5,6],true),409,'helpdesk_ticket_not_solved');
                if ((int)$row->demo_status===5) $this->tickets()->where('id',$id)->update(['demo_status'=>6,'updated_at'=>now()]);
            });
            return response()->json(['data'=>$this->presentation($this->own($r,$id))]);
        }
        $lock=\Illuminate\Support\Facades\Cache::lock('helpdesk-admin-accept-'.$id,120);
        abort_unless($lock->get(),409,'helpdesk_close_unconfirmed');
        try {
            $row=$this->own($r,$id);
            $client = GlpiClient::configured();
            abort_unless($row->glpi_id && $this->requesterForExistingTicket($r,$client,$row) === (int)$row->requester_id,403);
            // Recheck the actual remote requester, entity, reference and state, not cached status or client input.
            $snapshot = self::refresh($row,$client);
            abort_unless($snapshot&&($snapshot['ticket']['name']??null)===self::remoteTitle($row),409,'helpdesk_ticket_unavailable');
            $status = (int)($snapshot['ticket']['status'] ?? 0);
            abort_unless(!in_array((int)($snapshot['ticket']['global_validation'] ?? 0),[2,4],true) && in_array($status,[2,4,5,6],true),409,'helpdesk_ticket_not_solved');
            if ($status!==6) {
                try {
                    $client->updateItem('Ticket',(int)$row->glpi_id,['status'=>6],(int)$row->entity_id);
                } catch (GlpiApiException) {
                    // A lost response may still have closed the ticket; verify before reporting success.
                }
                $snapshot = self::refresh($row,$client);
                abort_unless($snapshot&&($snapshot['ticket']['name']??null)===self::remoteTitle($row) && (int)($snapshot['ticket']['status'] ?? 0)===6 && !in_array((int)($snapshot['ticket']['global_validation'] ?? 0),[2,4],true),409,'helpdesk_close_unconfirmed');
            }
            return response()->json(['data'=>$this->presentation($this->own($r,$id))]);
        } finally {$lock->release();}
    }

    public function reply(Request $r,string $id)
    {
        $row = $this->own($r,$id);
        $d = $r->validate(['request_key'=>'required|uuid','body'=>'required|string|max:4000']);
        $key = strtolower($d['request_key']);
        $hash = hash('sha256',$d['body']);
        $old = $this->replies()->where('ticket_id',$id)->where('request_key',$key)->first();
        if ($old) {
            abort_unless((int)($old->author_user_id??$row->user_id)===(int)$this->user($r)->id,404);
            abort_unless(hash_equals($old->payload_hash,$hash),409,'helpdesk_key_conflict');
            if ($old->sync_state !== 'queued') return response()->json(['data'=>['id'=>$old->id,'sync_state'=>$old->sync_state]]);
        }
        if ($row->sync_state==='demo') {
            $reply=DB::transaction(function()use($r,$id,$key,$hash,$d){
                $locked=$this->tickets()->where('id',$id)->where('user_id',$this->user($r)->id)->where('sync_state','demo')->lockForUpdate()->first();
                $old=$this->replies()->where('ticket_id',$id)->where('request_key',$key)->first();
                if ($old) {abort_unless(hash_equals($old->payload_hash,$hash),409,'helpdesk_key_conflict');return $old;}
                abort_unless($locked && in_array((int)$locked->demo_status,[1,2,3],true),409,'helpdesk_ticket_closed');
                $replyId=(string)Str::uuid();
                $this->replies()->insert(['id'=>$replyId,'ticket_id'=>$id,'request_key'=>$key,'payload_hash'=>$hash,'body'=>$d['body'],'sync_state'=>'demo','author_role'=>'resident','created_at'=>now(),'updated_at'=>now()]);
                return $this->replies()->where('id',$replyId)->first();
            });
            return response()->json(['data'=>['id'=>$reply->id,'sync_state'=>'demo']],201);
        }
        $client = GlpiClient::configured();
        abort_unless($row->glpi_id && $this->requesterForExistingTicket($r,$client,$row) === (int)$row->requester_id,403);
        $snapshot = self::refresh($row,$client);
        abort_unless($snapshot,409,'helpdesk_ticket_unavailable');
        abort_unless((int)($snapshot['ticket']['global_validation'] ?? 0)!==4 && in_array((int)($snapshot['ticket']['status'] ?? 0),[1,2,3,4],true),409,'helpdesk_ticket_closed');
        $this->replies()->insertOrIgnore(['id'=>(string)Str::uuid(),'ticket_id'=>$id,'request_key'=>$key,'payload_hash'=>$hash,'body'=>$d['body'],'author_user_id'=>$this->user($r)->id,'sync_state'=>'queued','created_at'=>now(),'updated_at'=>now()]);
        $reply = $this->replies()->where('ticket_id',$id)->where('request_key',$key)->first();
        abort_unless($reply && (int)($reply->author_user_id??$row->user_id)===(int)$this->user($r)->id && hash_equals($reply->payload_hash,$hash),409,'helpdesk_key_conflict');
        $q = $this->replies()->where('id',$reply->id);
        if ($this->replies()->where('id',$reply->id)->where('sync_state','queued')->update(['sync_state'=>'working','updated_at'=>now()])) {
            try {
                $remote = $client->createItem('ITILFollowup',[
                    'itemtype'=>'Ticket','items_id'=>(int)$row->glpi_id,'is_private'=>0,
                    'content'=>self::html("[MiniApp ".$reply->id." · requester #".$row->requester_id."]\n".(($row->requester_mode==='service'||(int)$row->user_id!==(int)$this->user($r)->id)?"Người gửi Mini App: ".$this->user($r)->name." (MiniCRM #".$this->user($r)->id.")\n":'').$reply->body),
                ]);
                $q->update(['glpi_id'=>$remote,'sync_state'=>'synced','body'=>null,'updated_at'=>now()]);
            } catch (GlpiApiException $e) {
                $q->update(['sync_state'=>$e->createRejected ? 'queued' : 'uncertain','updated_at'=>now()]);
            }
        }
        $reply = $q->first();
        return response()->json(['data'=>['id'=>$reply->id,'sync_state'=>$reply->sync_state]],$reply->sync_state === 'synced' ? 201 : 202);
    }
}
