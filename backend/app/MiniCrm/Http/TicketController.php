<?php

namespace App\MiniCrm\Http;

use App\MiniCrm\Services\Crm;
use App\MiniCrm\Services\ServiceRequests;
use App\Helpdesk\Demo;
use App\Services\GlpiClient;
use App\Services\GlpiApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Unified staff queue. Business mutations remain in the existing controllers. */
final class TicketController
{
    public function index(Request $r)
    {
        Crm::allow($r,'bql');
        $f=$r->validate([
            'kind'=>'nullable|in:verification,card_request,card_lost,member_unlink,member_removal,member_change,incident,request,helpdesk,unlink,demo',
            'stage'=>'nullable|in:submitted,received,processing,done,rejected,unknown',
            'asset_kind'=>'nullable|in:apartment,parking,resident_card,car_card,common','apartment_id'=>'nullable|integer|min:1','reference'=>'nullable|string|max:120',
            'search'=>'nullable|string|max:100','page'=>'nullable|integer|min:1','per_page'=>'nullable|integer|between:1,100',
            'exclude_demo'=>'sometimes|boolean',
        ]);
        $v=Crm::verificationRows()->select([])->selectRaw("
            'verification' as source, CAST(minicrm_verifications.id AS TEXT) as id, 'verification' as kind,
            'verification:' || minicrm_verifications.id as reference,
            apartment.id as apartment_id, apartment.code as apartment_code, applicant.name as user_name,
            minicrm_verifications.role as title, minicrm_verifications.status as status,
            CASE WHEN minicrm_verifications.status='rejected' THEN 'rejected'
                 WHEN minicrm_verifications.status='approved' THEN CASE WHEN minicrm_verifications.link_status='linked' THEN 'done' ELSE 'processing' END
                 ELSE minicrm_verifications.workflow_stage END as workflow_stage,
            service_request.ticket_id as ticket_id, service_request.approval_id as approval_id, service_request.glpi_approval_mode, service_request.glpi_apartment_asset_id, service_request.glpi_apartment_linked_at,
            service_request.sync_status as sync_status, service_request.sync_error as sync_error,
            minicrm_verifications.link_error as link_error, minicrm_verifications.link_status as link_status,
            minicrm_verifications.created_at as created_at, 1 as operational,
            applicant.id as user_id, minicrm_verifications.note as note, minicrm_verifications.decision_note as decision_note,
            CAST(minicrm_verifications.valid_until AS TEXT) as valid_until, CAST(NULL AS TEXT) as resident_roles, CAST(NULL AS TEXT) as category_label, CAST(NULL AS TEXT) as asset_kind, CAST(NULL AS TEXT) as asset_code, CAST(NULL AS BIGINT) as asset_glpi_id, apartment.bedrooms_defaulted as bedrooms_defaulted, apartment.building_defaulted as building_defaulted, apartment.floor_defaulted as floor_defaulted, CAST(NULL AS INTEGER) as remote_status
        ");
        $c=Crm::cardRows()->select([])->selectRaw("
            'card' as source, CAST(minicrm_cards.id AS TEXT) as id, 'card_request' as kind,
            'card:' || minicrm_cards.id as reference, apartment.id as apartment_id, apartment.code as apartment_code,
            COALESCE(card_user.name,household.name) as user_name, minicrm_cards.type as title, minicrm_cards.status as status,
            CASE WHEN minicrm_cards.status='rejected' OR (minicrm_cards.status='revoked' AND minicrm_cards.issued_at IS NULL) THEN 'rejected'
                 WHEN minicrm_cards.issued_at IS NOT NULL OR minicrm_cards.status='active' THEN 'done'
                 ELSE minicrm_cards.workflow_stage END as workflow_stage,
            card_request.ticket_id as ticket_id, card_request.approval_id as approval_id, card_request.glpi_approval_mode, card_request.glpi_apartment_asset_id, card_request.glpi_apartment_linked_at,
            card_request.sync_status as sync_status, card_request.sync_error as sync_error,
            CAST(NULL AS TEXT) as link_error, CAST(NULL AS TEXT) as link_status, minicrm_cards.created_at as created_at,
            CASE WHEN apartment.is_active AND settings.is_active THEN 1 ELSE 0 END as operational,
            membership.user_id as user_id, CAST(NULL AS TEXT) as note, CAST(NULL AS TEXT) as decision_note, CAST(NULL AS TEXT) as valid_until, CAST(NULL AS TEXT) as resident_roles, CAST(NULL AS TEXT) as category_label, CAST(NULL AS TEXT) as asset_kind, CAST(NULL AS TEXT) as asset_code, CAST(NULL AS BIGINT) as asset_glpi_id, apartment.bedrooms_defaulted as bedrooms_defaulted, apartment.building_defaulted as building_defaulted, apartment.floor_defaulted as floor_defaulted, CAST(NULL AS INTEGER) as remote_status
        ");
        $g=Crm::table('service_requests as sr')->leftJoin('minicrm_apartments as apt','apt.id','=','sr.apartment_id')
            ->leftJoin('minicrm_cards as loss_card',fn($join)=>$join->on('sr.reference','=',DB::raw("'card_lost:' || loss_card.id")))
            ->leftJoin('minicrm_memberships as loss_member','loss_member.id','=','loss_card.membership_id')
            ->leftJoin('users as loss_user','loss_user.id','=','loss_member.user_id')
            ->leftJoin('minicrm_household_members as loss_household','loss_household.id','=','loss_card.household_member_id')
            ->whereNotIn('sr.kind',['verification','card_request','member_invitation'])
            ->where(fn ($q)=>$q->where('sr.kind','!=','member_change')->orWhere(fn ($q)=>$q
                ->where('sr.details','not like','%"action":"membership.assigned"%')
                ->where('sr.details','not like','%"action":"household.saved"%')))
            ->selectRaw("
                'service' as source, CAST(sr.id AS TEXT) as id, sr.kind, sr.reference, sr.apartment_id, apt.code as apartment_code,
                COALESCE(loss_user.name,loss_household.name) as user_name, COALESCE(loss_card.code,sr.kind) as title, sr.status, sr.workflow_stage, sr.ticket_id, sr.approval_id, sr.glpi_approval_mode, sr.glpi_apartment_asset_id, sr.glpi_apartment_linked_at,
                sr.sync_status, sr.sync_error, CAST(NULL AS TEXT) as link_error, CAST(NULL AS TEXT) as link_status, sr.created_at, 1 as operational,
                loss_member.user_id as user_id, CAST(NULL AS TEXT) as note, CAST(NULL AS TEXT) as decision_note, CAST(NULL AS TEXT) as valid_until, CAST(NULL AS TEXT) as resident_roles, CAST(NULL AS TEXT) as category_label, CASE WHEN loss_card.type='car' THEN 'car_card' WHEN loss_card.id IS NOT NULL THEN 'resident_card' ELSE NULL END as asset_kind, loss_card.code as asset_code, CAST(NULL AS BIGINT) as asset_glpi_id, apt.bedrooms_defaulted as bedrooms_defaulted, apt.building_defaulted as building_defaulted, apt.floor_defaulted as floor_defaulted, CAST(NULL AS INTEGER) as remote_status
            ");
        $h=DB::table('helpdesk_tickets as ht')->leftJoin('users as u','u.id','=','ht.user_id')
            ->leftJoin('minicrm_apartments as apt','apt.id','=','ht.apartment_id')
            ->leftJoin('helpdesk_categories as hc',fn($join)=>$join->on('hc.kind','=','ht.kind')->where('hc.is_local',true)->whereRaw('hc.id + '.\App\Helpdesk\Categories::LOCAL_BASE.' = ht.category_id'))
            ->selectRaw("
                'helpdesk' as source, CAST(ht.id AS TEXT) as id, ht.kind, 'helpdesk:' || ht.id as reference,
                ht.apartment_id, apt.code as apartment_code, u.name as user_name, ht.title,
                CASE WHEN ht.sync_state='demo' THEN CAST(ht.demo_status AS TEXT)
                     WHEN ht.sync_state='synced' THEN CASE WHEN ht.remote_validation=4 THEN 'rejected' WHEN ht.remote_validation=3 THEN 'approved' WHEN ht.remote_validation=2 OR ht.remote_status=10 THEN 'pending' ELSE CAST(NULL AS TEXT) END
                     ELSE CAST(NULL AS TEXT) END as status,
                CASE WHEN ht.sync_state='demo' THEN CASE ht.demo_status WHEN 1 THEN 'submitted' WHEN 3 THEN 'received' WHEN 2 THEN 'processing' WHEN 5 THEN 'done' WHEN 6 THEN 'done' WHEN 7 THEN 'rejected' ELSE 'unknown' END
                     WHEN ht.sync_state!='synced' THEN 'submitted' WHEN ht.remote_validation=4 THEN 'rejected'
                     WHEN ht.remote_status IN (1,10) THEN 'submitted' WHEN ht.remote_status=3 THEN 'received'
                     WHEN ht.remote_status IN (2,4) THEN 'processing' WHEN ht.remote_status IN (5,6) THEN 'done' ELSE 'unknown' END as workflow_stage,
                ht.glpi_id as ticket_id, CAST(NULL AS BIGINT) as approval_id, CAST(NULL AS VARCHAR) as glpi_approval_mode, ht.glpi_apartment_asset_id, ht.glpi_apartment_linked_at, ht.sync_state as sync_status,
                ht.sync_error, CAST(NULL AS TEXT) as link_error, CAST(NULL AS TEXT) as link_status, ht.created_at, 1 as operational,
                ht.user_id as user_id, CAST(NULL AS TEXT) as note, CAST(NULL AS TEXT) as decision_note, CAST(NULL AS TEXT) as valid_until, ht.resident_roles, CAST(ht.category_label AS TEXT) as category_label, COALESCE(ht.asset_kind, hc.asset_kind, CASE WHEN ht.apartment_id IS NOT NULL THEN 'apartment' ELSE 'common' END) as asset_kind, CASE WHEN ht.asset_kind IS NULL AND hc.asset_kind IN ('parking','resident_card','car_card') THEN NULL ELSE COALESCE(ht.asset_code,apt.code) END as asset_code, CASE WHEN ht.asset_kind IS NULL AND hc.asset_kind IN ('parking','resident_card','car_card') THEN NULL ELSE COALESCE(ht.glpi_target_asset_id,ht.glpi_apartment_asset_id) END as asset_glpi_id, apt.bedrooms_defaulted as bedrooms_defaulted, apt.building_defaulted as building_defaulted, apt.floor_defaulted as floor_defaulted, ht.remote_status as remote_status
            ");
        $q=DB::query()->fromSub($v->unionAll($c)->unionAll($g)->unionAll($h),'tickets')
            ->whereNotExists(fn($t)=>$t->selectRaw('1')->from('minicrm_ticket_trash')->whereColumn('minicrm_ticket_trash.reference','tickets.reference'));
        if ($f['exclude_demo']??false) $q->where(fn($q)=>$q->whereNull('sync_status')->orWhere('sync_status','!=','demo'));
        if (isset($f['kind'])) {
            if ($f['kind']==='helpdesk') $q->where('source','helpdesk')->where('sync_status','!=','demo');
            elseif ($f['kind']==='demo') $q->where('source','helpdesk')->where('sync_status','demo');
            elseif ($f['kind']==='unlink') $q->whereIn('kind',['member_unlink','member_removal']);
            else $q->where('kind',$f['kind']);
        }
        foreach (['stage','apartment_id','reference','asset_kind'] as $key) {
            if (isset($f[$key])) $q->where($key==='stage'?'workflow_stage':$key,$f[$key]);
        }
        if ($search=trim($f['search']??'')) {
            $term='%'.mb_strtolower($search).'%';
            $q->where(function($q)use($term,$search){$q->whereRaw('LOWER(apartment_code) LIKE ?',[$term])->orWhereRaw('LOWER(user_name) LIKE ?',[$term])
                ->orWhereRaw('LOWER(asset_code) LIKE ?',[$term])->orWhereRaw('LOWER(title) LIKE ?',[$term])->orWhere('reference','like',$term)
                ->orWhereRaw('CAST(ticket_id AS TEXT) LIKE ?',[ltrim($term,'%#').'%']);
                if(preg_match('/^#?demo-([a-f0-9]{1,8})$/i',$search,$match)) $q->orWhere(fn($demo)=>$demo->where('sync_status','demo')->whereRaw('LOWER(id) LIKE ?',[strtolower($match[1]).'%']));
            });
        }
        $page=$q->orderByDesc('created_at')->orderBy('reference')->paginate($f['per_page']??25)->through(function ($row) {
            $row->resident_roles=json_decode($row->resident_roles ?? 'null',true);
            $row->demo_number=$row->source==='helpdesk' && $row->sync_status==='demo'?Demo::number($row):null;
            return $row;
        });
        $public=rtrim((string)config('services.glpi.public_base_url'),'/');
        $public=filter_var($public,FILTER_VALIDATE_URL) && in_array(parse_url($public,PHP_URL_SCHEME),['http','https'],true)?$public:null;
        return $page->toArray()+['glpi_enabled'=>ServiceRequests::enabled(),'glpi_public_base_url'=>$public,'demo_enabled'=>Demo::enabled()];
    }

    public function card(Request $r,int $card)
    {
        Crm::allow($r,'bql');
        $row=Crm::cardRows()->where('minicrm_cards.id',$card)->first();
        abort_unless($row,404);
        return response()->json(['data'=>Crm::cardView($row)]);
    }

    public function trash(Request $r)
    {
        Crm::allow($r); // super admin only; remote trash is a destructive operation
        $d=$r->validate(['reference'=>'required|string|max:120','local_only'=>'sometimes|boolean']);$ref=$d['reference'];$localOnly=(bool)($d['local_only']??false);
        return DB::transaction(function()use($r,$ref,$localOnly){
            if($previous=Crm::table('ticket_trash')->where('reference',$ref)->first())return response()->json(['data'=>['deleted'=>true,'glpi_trashed'=>(bool)$previous->glpi_trashed]]);
            $remote=null;$title=null;$entity=null;$requester=null;
            if(str_starts_with($ref,'helpdesk:')){
                $id=substr($ref,9);abort_unless(\Illuminate\Support\Str::isUuid($id),404);
                $row=DB::table('helpdesk_tickets')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
                abort_if(in_array($row->sync_state,['working','uncertain','checking'],true),409,'ticket_trash_pending');
                abort_if(DB::table('helpdesk_replies')->where('ticket_id',$id)->whereIn('sync_state',['working','uncertain'])->exists(),409,'ticket_trash_pending');
                $remote=$row->glpi_id;$title=\App\Helpdesk\Controller::remoteTitle($row);$entity=(int)$row->entity_id;$requester=(int)$row->requester_id;
                if($remote)abort_unless($requester>0&&$row->sync_state==='synced',409,'ticket_trash_pending');
            }else{
                $row=Crm::table('service_requests')->where('reference',$ref)->lockForUpdate()->first();
                if(str_starts_with($ref,'verification:')){
                    $id=substr($ref,13);abort_unless(ctype_digit($id),404);
                    $record=Crm::table('verifications')->where('id',(int)$id)->first();abort_unless($record,404);
                    abort_unless($record->status==='rejected'||($record->status==='approved'&&$record->link_status==='linked'),409,'ticket_trash_business_pending');
                }elseif(str_starts_with($ref,'card:')){
                    $id=substr($ref,5);abort_unless(ctype_digit($id),404);
                    $record=Crm::table('cards')->where('id',(int)$id)->first();abort_unless($record,404);
                    abort_unless($record->issued_at||$record->status==='active'||in_array($record->status,['rejected','revoked'],true),409,'ticket_trash_business_pending');
                }else{
                    abort_unless($row&&!in_array($row->kind,['verification','card_request','member_invitation'],true)&&!ServiceRequests::isLocalMembershipRequest($row),404);
                    abort_unless(in_array($row->workflow_stage,['done','rejected'],true),409,'ticket_trash_business_pending');
                }
                if($row){
                    abort_if($row->sync_status==='working'||str_starts_with($row->sync_status,'uncertain'),409,'ticket_trash_pending');
                    $remote=$row->ticket_id;$title=ServiceRequests::title($row);$entity=(int)config('minicrm.glpi_entity_id');
                }
            }
            if($remote&&!$localOnly){
                try{GlpiClient::configured()->trashTicket((int)$remote,$title,$entity,$requester);}
                catch(GlpiApiException $e){abort(409,'ticket_trash_glpi_failed: '.$e->getMessage());}
            }
            if(str_starts_with($ref,'helpdesk:'))DB::table('helpdesk_tickets')->where('id',$id)->update(['deleted_at'=>now(),'updated_at'=>now()]);
            elseif($row)Crm::table('service_requests')->where('reference',$ref)->update(['sync_status'=>$localOnly&&$remote?'archived':'trashed','updated_at'=>now()]);
            $remoteTrashed=(bool)$remote&&!$localOnly;
            Crm::table('ticket_trash')->insert(['reference'=>$ref,'glpi_id'=>$remote,'glpi_trashed'=>$remoteTrashed,'actor'=>$r->attributes->get('crm_actor'),'deleted_at'=>now()]);
            Crm::audit($r,'ticket.trashed','settings',1,['reference'=>$ref,'glpi_id'=>$remote,'glpi_trashed'=>$remoteTrashed]);
            return response()->json(['data'=>['deleted'=>true,'glpi_trashed'=>$remoteTrashed]]);
        });
    }

    /** Remove a local ticket without contacting GLPI or deleting business records. */
    public function deleteLocal(Request $r)
    {
        Crm::allow($r);
        $ref=$r->validate(['reference'=>'required|string|max:120'])['reference'];
        return DB::transaction(function()use($r,$ref){
            $remote=null;$purged=false;
            if (str_starts_with($ref,'helpdesk:')) {
                $id=substr($ref,9);abort_unless(\Illuminate\Support\Str::isUuid($id),404);
                $q=DB::table('helpdesk_tickets')->where('id',$id);
                $row=(clone $q)->lockForUpdate()->first();
                if (!$row && Crm::table('ticket_trash')->where('reference',$ref)->exists()) return response()->json(['data'=>['deleted'=>true,'purged'=>true]]);
                abort_unless($row,404);
                abort_if(in_array($row->sync_state,['working','checking'],true),409,'ticket_trash_pending');
                $replies=DB::table('helpdesk_replies')->where('ticket_id',$id);
                abort_if((clone $replies)->where('sync_state','working')->exists(),409,'ticket_trash_pending');
                $remote=$row->glpi_id;
                $replies->delete();$q->delete();$purged=true;
            } else {
                $q=Crm::table('service_requests')->where('reference',$ref);
                $row=(clone $q)->lockForUpdate()->first();
                if (str_starts_with($ref,'verification:') || str_starts_with($ref,'card:')) {
                    // These queue entries are projections of actual verification/card records.
                    // Keep their underlying records and workflow, even when the queue entry is hidden.
                    [$prefix,$id]=explode(':',$ref,2);
                    abort_unless(ctype_digit($id)&&Crm::table($prefix==='verification'?'verifications':'cards')->where('id',(int)$id)->exists(),404);
                    abort_unless($ref===$prefix.':'.(int)$id,404);
                    $remote=$row?->ticket_id;
                } else {
                    if (!$row && Crm::table('ticket_trash')->where('reference',$ref)->exists()) return response()->json(['data'=>['deleted'=>true,'purged'=>true]]);
                    abort_unless($row&&!in_array($row->kind,['verification','card_request','member_invitation'],true)&&!ServiceRequests::isLocalMembershipRequest($row),404);
                    abort_if($row->sync_status==='working',409,'ticket_trash_pending');
                    $remote=$row->ticket_id;$q->delete();$purged=true;
                }
            }
            Crm::table('ticket_trash')->insertOrIgnore(['reference'=>$ref,'glpi_id'=>$remote,'glpi_trashed'=>false,'actor'=>$r->attributes->get('crm_actor'),'deleted_at'=>now()]);
            Crm::audit($r,$purged?'ticket.local_deleted':'ticket.queue_hidden','settings',1,['reference'=>$ref,'glpi_id'=>$remote,'glpi_trashed'=>false]);
            return response()->json(['data'=>['deleted'=>true,'purged'=>$purged]]);
        },3);
    }
}
