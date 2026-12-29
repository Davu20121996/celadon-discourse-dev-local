<?php

namespace App\MiniCrm\Services;

use App\Services\GlpiClient;
use App\Services\GlpiApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Transactional request state, not a second audit trail. GLPI receives the request and decision. */
final class ServiceRequests
{
    public static function enabled(): bool { return (bool) config('minicrm.glpi_enabled'); }

    public static function record(Request $r, string $reference, string $kind, int $apartment, array $details, string $status = 'pending'): void
    {
        // Membership invitations and adding members are local MiniCRM workflows.
        if ($kind === 'member_invitation' || ($kind === 'member_change' && in_array($details['action'] ?? null,['membership.assigned','household.saved'],true))) return;
        $q = Crm::table('service_requests')->where('reference',$reference);
        // A checkout must retain cancellation of an existing card workflow even
        // if the GLPI integration is temporarily disabled. No new workflow then.
        if (!self::enabled() && !in_array($kind,['member_unlink','card_lost'],true) && ($kind!=='card_request' || !(clone $q)->exists())) return;
        $existing = $q->lockForUpdate()->first();
        $payload = json_encode(['actor'=>$r->attributes->get('crm_actor'), 'actor_name'=>$r->attributes->get('crm_actor_name')] + $details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $workflow = $existing->workflow_stage ?? 'submitted';
        if (in_array($kind,['verification','card_request'],true)) {
            $workflow=match($status) {
                'rejected'=>'rejected',
                'approved'=>($details['link_status'] ?? null)==='blocked'?'processing':'done',
                default=>$details['workflow_stage'] ?? $workflow,
            };
        }
        if (!$existing) {
            Crm::table('service_requests')->insert(['reference'=>$reference,'kind'=>$kind,'apartment_id'=>$apartment,'details'=>$payload,'status'=>$status,'workflow_stage'=>$workflow,'created_at'=>now(),'updated_at'=>now()]);
        } else {
            $q->update(['decision'=>$payload,'status'=>$status,'workflow_stage'=>$workflow,'revision'=>$existing->revision+1,'updated_at'=>now()]);
        }
    }

    public static function requireTicket(string $reference): void
    {
        if (!self::enabled() || str_starts_with($reference,'household:')) return;
        abort_unless(Crm::table('service_requests')->where('reference',$reference)->whereNotNull('ticket_id')->exists(), 409, 'glpi_request_pending');
    }

    public static function decideVerification(Request $r, int $id, string $decision, string $note): void
    {
        self::decideApproval($r,'verification:'.$id,$decision,$note);
    }

    public static function decideApproval(Request $r, string $reference, string $decision, string $note): void
    {
        if (!self::enabled()) return;
        $row = Crm::table('service_requests')->where('reference',$reference)->first();
        abort_unless(self::approvalReady($row),409,'glpi_approval_pending');
        $comment = 'MiniCRM | '.$r->attributes->get('crm_actor').' | '.$r->attributes->get('crm_actor_name')."\n".$note;
        try {
            $client=GlpiClient::configured();
            if(self::localApproval($row)) {
                // BQL makes the actual decision in MiniCRM; record() stores the
                // actor and note transactionally, then sync() mirrors it to GLPI.
                $client->authenticatedUserId((int)config('minicrm.glpi_approver_id'));
                $client->verifyServiceTicket((int)$row->ticket_id,self::title($row),(int)config('minicrm.glpi_entity_id'));
            } else $client->decideTicketValidation((int)$row->approval_id,(int)$row->ticket_id,(int)config('minicrm.glpi_approver_id'),$decision === 'approved' ? 3 : 4,$comment);
        } catch (Throwable $e) {
            report($e);
            abort(409,'glpi_decision_failed');
        }
    }

    private static function localApproval(?object $row): bool
    {
        return $row && in_array($row->kind,['verification','card_request'],true) && ($row->glpi_approval_mode??null)==='local_status' && !$row->approval_id;
    }

    public static function approvalReady(?object $row): bool
    {
        return (bool)($row?->ticket_id && ($row->approval_id || (self::localApproval($row)&&$row->sync_status==='synced')));
    }

    public static function ensureVerificationTicket(int $id): object
    {
        abort_unless(self::enabled(),409,'glpi_workflow_disabled');
        DB::transaction(function () use ($id) {
            $v = Crm::table('verifications')->where('id',$id)->lockForUpdate()->first();
            abort_unless($v,404);
            abort_unless($v->status === 'pending',409,'verification_not_pending');
            abort_unless(Crm::systemActive(true),403,'minicrm_inactive');
            Crm::apartment($v->apartment_id,true);
            if (Crm::table('service_requests')->where('reference','verification:'.$id)->exists()) return;
            $r = Request::create('/');
            $r->attributes->set('crm_actor','user:'.$v->user_id);
            self::record($r,'verification:'.$id,'verification',$v->apartment_id,['user_id'=>$v->user_id,'role'=>$v->role,'note'=>$v->note,'valid_until'=>$v->valid_until,'workflow_stage'=>$v->workflow_stage]);
        },3);
        return self::ensureTicket('verification:'.$id);
    }

    public static function recordCard(Request $r, object $card): void
    {
        self::record($r,'card:'.$card->id,'card_request',(int)$card->apartment_id,[
            'card_id'=>$card->id,'apartment_code'=>$card->apartment_code,'user_id'=>$card->user_id,'replaces_card_id'=>$card->replaces_card_id,
            'workflow_stage'=>$card->workflow_stage ?? 'submitted',
            'membership_id'=>$card->membership_id,'household_member_id'=>$card->household_member_id,'member_name'=>$card->user_name,
            'type'=>$card->type,'motorcycle_integrated'=>(bool)$card->motorcycle_integrated,'motorcycle_type'=>$card->motorcycle_type,'parking_space_id'=>$card->parking_space_id,'plate'=>$card->plate,'brand'=>$card->brand,'model'=>$card->model,'color'=>$card->color,'parking_position'=>$card->parking_position,
        ]);
    }

    public static function ensureCardTicket(Request $r, int $id): object
    {
        abort_unless(self::enabled(),409,'glpi_workflow_disabled');
        DB::transaction(function () use ($r,$id) {
            $card=Crm::cardRows()->where('minicrm_cards.id',$id)->first();
            abort_unless($card,404);
            Crm::apartment($card->apartment_id,true);
            Crm::requireOperationalApartment($card->apartment_id);
            $card=Crm::cardRows()->where('minicrm_cards.id',$id)->first();
            abort_unless($card && $card->status==='pending',409,'card_not_pending');
            abort_unless($card->membership_status==='active' && (!$card->membership_valid_until || now()->lt($card->membership_valid_until)) && (!$card->membership_starts_at || now()->gte($card->membership_starts_at)),403);
            if (!Crm::table('service_requests')->where('reference','card:'.$id)->exists()) self::recordCard($r,$card);
        },3);
        return self::ensureTicket('card:'.$id);
    }

    public static function retryBusiness(int $id): object
    {
        abort_unless(self::enabled(),409,'glpi_workflow_disabled');
        $row=Crm::table('service_requests')->where('id',$id)->first();
        abort_unless($row&&!in_array($row->kind,['verification','card_request'],true)&&!self::isLocalMembershipRequest($row),404);
        abort_unless(in_array($row->sync_status,['queued','failed_create_ticket','retry_update','uncertain_create_ticket'],true),409,'glpi_sync_review');
        return self::ensureTicket($row->reference);
    }

    private static function ensureTicket(string $reference): object
    {
        $request = Crm::table('service_requests')->where('reference',$reference);
        $row = $request->first();
        if ($row->sync_status === 'uncertain_create_ticket' && !$row->ticket_id) {
            try {
                $ticket = GlpiClient::configured()->findTicketByTitle(self::title($row), (int)config('minicrm.glpi_entity_id'));
                if ($ticket) $request->where('sync_status','uncertain_create_ticket')->whereNull('ticket_id')
                    ->update(['ticket_id'=>$ticket,'sync_status'=>'queued','sync_error'=>null,'updated_at'=>now()]);
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Explicit rejections are safe to retry after the operator fixes GLPI permissions/config.
        Crm::table('service_requests')->where('reference',$reference)
            ->whereIn('sync_status',['failed_create_ticket','failed_create_approval'])
            ->update(['sync_status'=>'queued','updated_at'=>now()]);
        self::sync($reference);
        return Crm::table('service_requests')->where('reference',$reference)->first();
    }

    public static function title(object $row): string
    {
        return '[MiniCRM '.$row->reference.'] '.($row->kind==='member_unlink'?'Hủy liên kết căn hộ':$row->kind);
    }

    private static function content(object $row): string
    {
        $details=json_decode($row->details,true)??[];
        $code=$details['apartment_code']??($row->apartment_id?Crm::table('apartments')->where('id',$row->apartment_id)->value('code'):null);
        $context=$code?"\nApartment: ".$code:"";
        if(in_array($row->kind,['card_request','card_lost'],true))$context.="\nCard type: ".(($details['type']??null)==='car'?'Car card':'Resident card');
        if($row->apartment_id)$context.="\nApartment GLPI Asset ID: ".($row->glpi_apartment_asset_id??'unknown')."\nAsset relation: ".($row->glpi_apartment_linked_at?'linked in GLPI':'reference in ticket content; not associated via API');
        if(self::localApproval($row))$context.="\nApproval: MiniCRM BQL (no GLPI TicketValidation).";
        return '<pre>'.htmlspecialchars($row->details.$context.($row->decision ? "\nDecision: ".$row->decision : ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</pre>';
    }

    public static function expireInvitations(): void
    {
        foreach (Crm::table('household_members')->where('status','active')->where('invitation_expires_at','<=',now())->limit(100)->get() as $row) {
            DB::transaction(function () use ($row) {
                Crm::apartment($row->apartment_id,true);
                $q = Crm::table('household_members')->where('id',$row->id)->where('status','active')->where('invitation_expires_at','<=',now());
                if (!$q->update(['status'=>'revoked','phone_lookup_hash'=>null,'updated_at'=>now()])) return;
                Crm::table('invitations')->where('household_member_id',$row->id)->whereNull('accepted_by')->update(['revoked_at'=>now(),'updated_at'=>now()]);
                $r = Request::create('/');
                $r->attributes->set('crm_actor','system');
                Crm::auditHousehold($r,'invitation.revoked',$row->id,$row->apartment_id,$row,['decision'=>'expired']);
            },3);
        }
    }

    private static function backfillPending(): void
    {
        foreach (Crm::table('verifications as v')->where('v.status','pending')->whereNotExists(fn ($q)=>$q->selectRaw('1')->from('minicrm_service_requests as sr')->whereRaw("sr.reference = 'verification:' || v.id"))->limit(100)->get(['v.*']) as $v) {
            DB::transaction(function () use ($v) {
                $pending = Crm::table('verifications')->where('id',$v->id)->where('status','pending')->lockForUpdate()->first();
                if (!$pending || Crm::table('service_requests')->where('reference','verification:'.$v->id)->exists()) return;
                $r = Request::create('/');
                $r->attributes->set('crm_actor','user:'.$v->user_id);
                self::record($r,'verification:'.$v->id,'verification',$v->apartment_id,['user_id'=>$v->user_id,'role'=>$v->role,'note'=>$v->note,'valid_until'=>$v->valid_until,'workflow_stage'=>$pending->workflow_stage]);
            },3);
        }
    }

    // Legacy unsynchronized invitations/additions must not create GLPI tickets
    // after the policy change. Existing remote tickets remain historical.
    public static function isLocalMembershipRequest(object $row): bool
    {
        if ($row->kind === 'member_invitation') return true;
        $details = json_decode($row->details ?? '{}',true);
        return $row->kind === 'member_change' && in_array($details['action'] ?? null,['membership.assigned','household.saved'],true);
    }

    private static function eligibleForGlpi($query)
    {
        return $query->where('kind','!=','member_invitation')
            ->where(fn ($q) => $q->where('kind','!=','member_change')
                ->orWhere(fn ($q) => $q->where('details','not like','%"action":"membership.assigned"%')
                    ->where('details','not like','%"action":"household.saved"%')));
    }

    private static function diagnostic(Throwable $error): string
    {
        // Only GlpiClient's sanitized diagnostics are safe to expose in Admin.
        return $error instanceof GlpiApiException ? $error->getMessage() : 'Internal synchronization error. Check backend logs.';
    }

    public static function sync(?string $reference = null): int
    {
        if (!self::enabled()) return 0;
        if ($reference === null) self::backfillPending();
        $client = GlpiClient::configured();
        // The older adapter rejected these requests before a remote POST.
        // Retry only these known capability failures; ambiguous creates stay locked.
        if($client->usesHighLevelApi()){
            self::eligibleForGlpi(Crm::table('service_requests'))
                ->when($reference!==null,fn($q)=>$q->where('reference',$reference))
                ->where('sync_status','failed_create_ticket')->whereNull('ticket_id')
                ->where(fn($q)=>$q->where('sync_error','GLPI High-Level API has no Ticket associated-item endpoint. Asset ticket remains queued; GLPI needs a version exposing this route.')
                    ->orWhere('sync_error','GLPI High-Level ticket approval route is not verified; request remains queued.'))
                ->update(['sync_status'=>'queued','sync_error'=>null,'updated_at'=>now()]);
        }
        $pending = self::eligibleForGlpi(Crm::table('service_requests'))->whereIn('sync_status',['queued','synced','retry_update'])->when($reference !== null,fn ($q)=>$q->where('reference',$reference));
        if (!Crm::systemActive()) $pending->where('kind','!=','verification');
        $pending->where(fn ($q)=>$q->where('kind','!=','card_request')->orWhere(fn ($q)=>$q->where('kind','card_request')->whereIn('apartment_id',Crm::table('apartments')->where('is_active',true)->whereRaw(Crm::systemActive()?'1 = 1':'1 = 0')->select('id'))));
        // A valid dedicated GLPI category must be configured before remote creation;
        // unlink itself commits locally regardless of GLPI availability.
        if ((int)config('minicrm.glpi_unlink_category_id')<1) {
            (clone $pending)->where('kind','member_unlink')->whereNull('ticket_id')->update(['sync_error'=>'Missing MINICRM_GLPI_UNLINK_CATEGORY_ID']);
            $pending->where(fn($q)=>$q->where('kind','!=','member_unlink')->orWhereNotNull('ticket_id'));
        }
        if (!(clone $pending)->where(fn ($q)=>$q->whereColumn('revision','>','synced_revision')->orWhere('sync_status','retry_update'))->exists()) return 0;
        // Resolve the actual ENV token before any write. A stale Read-Only token
        // must not create a ticket or target an unrelated account for approval.
        try { $apiUser = $client->authenticatedUserId((int) config('minicrm.glpi_approver_id')); } catch (Throwable $e) {
            (clone $pending)->where(fn ($q)=>$q->whereColumn('revision','>','synced_revision')->orWhere('sync_status','retry_update'))
                ->update(['sync_error'=>self::diagnostic($e)]);
            report($e);
            return 0;
        }
        $count = 0;
        foreach ($pending
            ->where(fn ($q)=>$q->whereColumn('revision','>','synced_revision')->orWhere('sync_status','retry_update'))
            ->orderBy('id')->limit(30)->get() as $row) {
            $q = Crm::table('service_requests')->where('id',$row->id);
            $stage = 'create_ticket';
            // Claim before a remote POST. An interrupted write is deliberately not retried blindly.
            if (!$q->where('sync_status',$row->sync_status)->where('revision',$row->revision)
                ->where('synced_revision',$row->synced_revision)->update(['sync_status'=>'working','updated_at'=>now()])) continue;
            $q = Crm::table('service_requests')->where('id',$row->id);
            $row = $q->first();
            try {
                // High-Level has no verified TicketValidation adapter. Keep BQL
                // approval local for both verification and card workflows.
                if($client->usesHighLevelApi()&&in_array($row->kind,['verification','card_request'],true)&&!$row->approval_id){
                    $row->glpi_approval_mode='local_status';
                    $q->update(['glpi_approval_mode'=>'local_status']);
                }
                $localApproval=self::localApproval($row);
                if($localApproval&&!$client->usesHighLevelApi())throw new GlpiApiException('GLPI High-Level local approval requires the High-Level API.',true);
                if (!$row->ticket_id) {
                    // If the API cannot link associated items, preserve the local
                    // apartment reference in the ticket instead of blocking it.
                    try{$canLink=$client->supportsTicketAssetLinks();}
                    catch(GlpiApiException $e){throw new GlpiApiException($e->getMessage(),true);}
                    $asset=null;
                    try{$asset=$row->apartment_id?GlpiSlots::ticketApartment($client,(int)$row->apartment_id,(int)config('minicrm.glpi_entity_id')):null;}
                    catch(GlpiApiException $e){if($canLink)throw new GlpiApiException($e->getMessage(),true);}
                    if($canLink&&$row->glpi_apartment_asset_id&&(int)$row->glpi_apartment_asset_id!==$asset)throw new GlpiApiException('GLPI apartment mapping changed.',true);
                    if($canLink&&$client->usesHighLevelApi()&&$row->apartment_id&&!$asset)throw new GlpiApiException('GLPI apartment mapping missing; sync apartments before creating ticket.',true);
                    try{$client->assertTicketCapabilities($apiUser,$canLink?$asset:null,!$localApproval&&in_array($row->kind,['verification','card_request'],true));}catch(GlpiApiException $e){throw new GlpiApiException($e->getMessage(),true);}
                    $row->glpi_apartment_asset_id=$asset;
                    $q->update(['glpi_apartment_asset_id'=>$asset]);

                    $category=$row->kind==='member_unlink'?(int)config('minicrm.glpi_unlink_category_id'):0;
                    if($row->kind!=='member_unlink'){
                        $details=json_decode($row->details,true)??[];
                        $kind=in_array($row->kind,['card_request','card_lost'],true)?(($details['type']??null)==='car'?'car_card':'resident_card'):'apartment';
                        $matches=array_values(array_filter(\App\Helpdesk\Categories::all($row->kind==='card_lost'?'incident':'request'),fn($c)=>$c['is_active']&&$c['asset_kind']===$kind&&!empty($c['glpi_id'])));
                        if(count($matches)===1)$category=(int)$matches[0]['glpi_id'];
                    }
                    $row->ticket_id = $client->createItem('Ticket',['name'=>self::title($row),'type'=>$row->kind==='card_lost'?1:2,'entities_id'=>config('minicrm.glpi_entity_id'),'content'=>self::content($row),'_users_id_requester'=>$apiUser]+($category?['itilcategories_id'=>$category]:[]));
                    $q->update(['ticket_id'=>$row->ticket_id]);
                }
                $stage='update';
                $localApproval=self::localApproval($row);
                if($row->glpi_apartment_asset_id&&!$row->glpi_apartment_linked_at&&$client->supportsTicketAssetLinks()){
                    $stage='update';
                    if(GlpiSlots::ticketApartment($client,(int)$row->apartment_id,(int)config('minicrm.glpi_entity_id'))!==(int)$row->glpi_apartment_asset_id)throw new GlpiApiException('GLPI apartment mapping changed.');
                    $client->ensureTicketApartment((int)$row->ticket_id,(int)$row->glpi_apartment_asset_id);
                    $q->update(['glpi_apartment_linked_at'=>now()]);
                    $row->glpi_apartment_linked_at=now();
                }
                if (!$localApproval && in_array($row->kind,['verification','card_request'],true) && !$row->approval_id) {
                    $stage = 'create_approval';
                    $row->approval_id = $client->createItem('TicketValidation',['tickets_id'=>$row->ticket_id,'itemtype_target'=>'User','items_id_target'=>$apiUser,'comment_submission'=>'MiniCRM '.$row->reference]);
                    $q->update(['approval_id'=>$row->approval_id]);
                }
                $stage = 'update';
                $input = ['content'=>self::content($row)];
                $decision = json_decode($row->decision ?? '{}',true);
                if (!$localApproval && $row->kind==='card_request' && ($decision['decision'] ?? null)==='checkout_cancelled') {
                    $client->decideTicketValidation((int)$row->approval_id,(int)$row->ticket_id,(int)config('minicrm.glpi_approver_id'),4,'MiniCRM | '.($decision['actor'] ?? 'system').' | Card request cancelled on checkout');
                }
                if (in_array($row->kind,['verification','card_request'],true)) {
                    if ($row->status==='rejected') $input['status']=6;
                    elseif ($row->status==='approved' && ($decision['link_status'] ?? null)!=='blocked') $input['status']=5;
                    elseif ($row->workflow_stage==='processing' || ($decision['link_status'] ?? null)==='blocked') $input['status']=2;
                    elseif ($row->workflow_stage==='received') $input['status']=3;
                } elseif ($row->workflow_stage!=='submitted') {
                    $input['status']=match($row->workflow_stage){'received'=>3,'processing'=>2,'done'=>5,'rejected'=>6,default=>1};
                }
                // Resident confirmation is separate from the business workflow. Never reopen it on a later content sync.
                if ($row->resident_closed_at && $row->workflow_stage==='done') $input['status']=6;
                if($client->usesHighLevelApi()){
                    $entity=(int)config('minicrm.glpi_entity_id');
                    $client->verifyServiceTicket((int)$row->ticket_id,self::title($row),$entity);
                    $client->updateItem('Ticket',$row->ticket_id,$input,$entity);
                    $client->verifyServiceTicket((int)$row->ticket_id,self::title($row),$entity,$input['status']??null);
                }else $client->updateItem('Ticket',$row->ticket_id,$input);
                $q->update(['sync_status'=>'synced','sync_error'=>null,'synced_revision'=>$row->revision,'updated_at'=>now()]);
                $count++;
            } catch (Throwable $e) {
                // An explicit rejection is distinct from a lost response. Never blindly replay an uncertain POST.
                $state = $stage === 'update' ? 'retry_update' :
                    (($e instanceof GlpiApiException && $e->createRejected) ? 'failed_' : 'uncertain_').$stage;
                $q->update(['sync_status'=>$state,'sync_error'=>self::diagnostic($e),'updated_at'=>now()]);
                report($e);
            }
        }
        return $count;
    }
}
