<?php

namespace App\MiniCrm\Http;

use App\MiniCrm\Services\Crm;
use App\MiniCrm\Services\CardPolicy;
use App\MiniCrm\Services\GlpiSlots;
use App\MiniCrm\Services\ServiceRequests;
use App\Models\ExternalIdentity;
use App\MiniCrm\Services\Checkout;
use App\MiniCrm\Services\Voting;
use App\Services\GlpiClient;
use App\Services\GlpiApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ResidentController
{
    private function uid(Request $r): int
    {
        return $r->attributes->get('crm_user')->id;
    }

    private function ok($data, int $status = 200)
    {
        return response()->json(['data' => $data], $status);
    }

    // Private codes and recipient actions cannot select privileged roles.
    private function requireResidentRole(Request $r): void
    {
        abort_if($r->exists('role') && $r->input('role') !== 'resident', 422, 'member_role_not_allowed');
    }

    private function invitationRole($row, $inviter): string
    {
        $role = $row->invited_role ?? 'resident';
        abort_unless(in_array($role,['resident','co_owner','tenant_representative'],true),409,'invitation_unavailable');
        abort_if($role !== 'resident' && $inviter->role !== 'owner',409,'invitation_unavailable');
        abort_if($role === 'tenant_representative' && (!$row->invited_valid_until || now()->gte($row->invited_valid_until)),409,'invitation_unavailable');
        return $role;
    }

    public function me(Request $r)
    {
        $u = $r->attributes->get('crm_user');
        $systemActive = Crm::systemActive();
        if (! $systemActive) return $this->ok(['id' => $u->id, 'name' => $u->name, 'system_active' => false, 'tags' => ['visitor'], 'apartments' => [], 'groups' => []]);
        $members = Crm::operationalMemberships()->where('user_id', $u->id)->get();
        $apts = Crm::table('apartments')->whereIn('id', $members->pluck('apartment_id'))->get()->keyBy('id');
        $counts = Crm::residing(Crm::active(Crm::table('memberships')))->whereIn('apartment_id', $apts->keys())->selectRaw('apartment_id, count(*) as total')->groupBy('apartment_id')->pluck('total', 'apartment_id');
        $localCounts = Crm::table('household_members')->where('status','active')->whereIn('apartment_id',$apts->keys())->selectRaw('apartment_id, count(*) as total')->groupBy('apartment_id')->pluck('total','apartment_id');
        $phoneProfiles = Crm::table('household_members')->where('status','active')->whereIn('apartment_id',$apts->keys())
            ->where(fn ($q) => $q->whereNotNull('phone_lookup_hash')->orWhereNotNull('invitation_expires_at'));
        $reservedCounts = (clone $phoneProfiles)->selectRaw('apartment_id, count(*) as total')->groupBy('apartment_id')->pluck('total','apartment_id');
        $pendingCounts = (clone $phoneProfiles)->where(fn ($q) => $q->whereNull('invitation_expires_at')->orWhere('invitation_expires_at','>',now()))
            ->where(fn ($q) => $q->whereNull('invited_valid_until')->orWhere('invited_valid_until','>',now()))
            ->selectRaw('apartment_id, count(*) as total')->groupBy('apartment_id')->pluck('total','apartment_id');
        $nonResidentOwners = Crm::nonResidentOwners()->whereIn('apartment_id', $apts->keys())->selectRaw('apartment_id, count(*) as total')->groupBy('apartment_id')->pluck('total', 'apartment_id');

        return $this->ok(['id' => $u->id, 'name' => $u->name, 'system_active' => true, 'tags' => $members->pluck('role')->unique()->values()->all() ?: ['visitor'],
            'apartments' => $members->map(fn ($m) => ['membership' => array_diff_key((array) $m,['added_by'=>true]), 'apartment' => $apts->get($m->apartment_id), 'pending_invitation_count'=>(int)($pendingCounts[$m->apartment_id] ?? 0),
                'expired_invitation_count'=>(int)($reservedCounts[$m->apartment_id] ?? 0)-(int)($pendingCounts[$m->apartment_id] ?? 0),
                'linked_member_count'=>(int)($counts[$m->apartment_id] ?? 0)+(int)($nonResidentOwners[$m->apartment_id] ?? 0),
                'offline_member_count'=>(int)($localCounts[$m->apartment_id] ?? 0)-(int)($reservedCounts[$m->apartment_id] ?? 0), 'can_manage_members' => in_array($m->role, Crm::MEMBER_MANAGERS, true), 'can_manage_cards' => in_array($m->role, Crm::MANAGERS, true)] + Crm::capacityStats($apts->get($m->apartment_id), (int) ($counts[$m->apartment_id] ?? 0) + (int) ($localCounts[$m->apartment_id] ?? 0), (int) ($nonResidentOwners[$m->apartment_id] ?? 0))),
            'groups' => Crm::table('groups')->whereIn('id', Crm::table('group_users')->where('user_id', $u->id)->select('group_id'))->get()]);
    }

    private function mayManage($actor, $member): bool
    {
        return $actor->role !== 'tenant_representative' || (int) $member->added_by === (int) $actor->user_id;
    }

    private function visibleCard(object $card, int $user, ?string $viewerRole): object
    {
        $card = Crm::residentCardView($card);
        $card->is_own_card = $card->user_id !== null && (int) $card->user_id === $user;
        $card->can_manage_card = $card->is_own_card || ($card->household_member_id !== null && in_array($viewerRole, Crm::MANAGERS, true));
        // An authorized tenant sees all cards, without exposing hidden owner identities.
        if ($viewerRole === 'tenant_representative' && in_array($card->holder_role, ['owner','co_owner'], true)) {
            $card->user_name = null;
            $card->user_id = null;
            $card->membership_id = null;
        }
        return $card;
    }

    public function apartment(Request $r, int $apartment)
    {
        $m = Crm::member($apartment, $this->uid($r));
        $a = Crm::apartment($apartment);
        $manager = in_array($m->role, Crm::MEMBER_MANAGERS, true);
        $cardManager = in_array($m->role, Crm::MANAGERS, true);
        $members = Crm::active(Crm::table('memberships'))->where('apartment_id', $apartment)->orderBy('id')->get();
        $cardMembershipIds = $cardManager ? $members->pluck('id') : [$m->id];
        $hidden = $members->filter(fn ($row) => $m->role === 'tenant_representative' && in_array($row->role, ['owner','co_owner'], true));
        $members = $members->reject(fn ($row) => $hidden->contains('id', $row->id))->values();
        $names = DB::table('users')->whereIn('id', $members->pluck('user_id'))->pluck('name', 'id');
        // Viewing the household roster does not grant access to other members' cards or link history.

        $households = Crm::householdMembers($apartment)->get(['id','name','relationship','added_by','phone_lookup_hash','invitation_expires_at','invitation_message','invited_role','invited_valid_until']);
        $invites = $manager ? Crm::table('invitations as i')
            ->leftJoin('minicrm_memberships as im',function ($join) {
                $join->on('im.apartment_id','=','i.apartment_id')->on('im.user_id','=','i.inviter_id');
            })->where('i.apartment_id',$apartment)->whereIn('i.household_member_id',$households->pluck('id'))
            ->whereNull('i.accepted_by')->orderByDesc('i.id')
            ->get(['i.household_member_id','i.requires_owner_approval','i.revoked_at','i.expires_at','im.role','im.status','im.starts_at','im.valid_until'])->groupBy('household_member_id') : collect();
        $household = $households->map(function ($row) use ($manager,$m,$invites) {
            $canManage = $manager && $this->mayManage($m,$row);
            $isPhoneInvitation = $row->phone_lookup_hash !== null || $row->invitation_expires_at !== null;
            $expired = ($row->invitation_expires_at && now()->gte($row->invitation_expires_at)) || ($row->invited_valid_until && now()->gte($row->invited_valid_until));
            $status = $expired ? 'expired' : ($row->phone_lookup_hash !== null ? 'waiting_phone' : 'offline');
            if ($canManage) {
                $history = $invites->get($row->id,collect());
                $pending = $history->filter(fn ($v) => !$v->revoked_at && now()->lt($v->expires_at)
                    && $v->status === 'active' && in_array($v->role,Crm::MEMBER_MANAGERS,true)
                    && (!$v->starts_at || now()->gte($v->starts_at)) && (!$v->valid_until || now()->lt($v->valid_until)));
                if ($expired) $status = 'expired';
                elseif ($pending->contains(fn ($v) => (bool)$v->requires_owner_approval)) $status = 'waiting_approval';
                elseif ($pending->isNotEmpty()) $status = 'code_pending';
                elseif ($row->invitation_expires_at) $status = 'waiting_confirmation';
                elseif ($history->isNotEmpty()) $status = $history->first()->revoked_at ? 'revoked' : 'expired';
            }
            return ['id'=>$row->id,'name'=>$row->name,'relationship'=>$row->relationship,'phone_pending'=>$row->phone_lookup_hash !== null,'invitation_status'=>$status,'can_remove'=>$canManage,'phone_offer'=>$row->invitation_expires_at !== null,'is_phone_invitation'=>$isPhoneInvitation,'phone_invitation_expired'=>(bool)($isPhoneInvitation && $expired),'invitation_message'=>$canManage ? $row->invitation_message : null,'invited_role'=>$canManage ? $row->invited_role : 'resident','invited_valid_until'=>$canManage ? $row->invited_valid_until : null,'glpi_request'=>null];
        });
        $phoneProfiles = $household->where('is_phone_invitation',true);
        $expired = $phoneProfiles->where('phone_invitation_expired',true)->count();
        return $this->ok((array) $a + Crm::capacityStats($a, Crm::occupancy($apartment), Crm::nonResidentOwners()->where('apartment_id', $apartment)->count()) + ['glpi_apartment'=>GlpiSlots::apartmentSnapshot($a),'membership' => array_diff_key((array) $m,['added_by'=>true]), 'role_slots' => $manager ? Crm::roleSlots($apartment) : null, 'can_manage_members' => $manager, 'can_manage_cards'=>$cardManager, 'household_members'=>$household,'pending_invitation_count'=>$phoneProfiles->count()-$expired,'expired_invitation_count'=>$expired,
                'linked_member_count'=>$members->count()+$hidden->count(),'offline_member_count'=>$household->count()-$phoneProfiles->count(),'card_quota'=>CardPolicy::counts($apartment),'parking_spaces'=>CardPolicy::parking($apartment), 'hidden_role_counts'=>$hidden->groupBy('role')->map(fn ($rows) => $rows->count()),
            'members' => $members->map(fn ($member) => ($cardManager || $member->id === $m->id
                ? array_diff_key((array) $member, ['added_by'=>true]) : ['id' => $member->id, 'user_id' => $member->user_id, 'role' => $member->role, 'relationship'=>$member->relationship, 'is_residing'=>(bool) $member->is_residing]) + ['name' => $names[$member->user_id], 'can_remove'=>$manager && $member->role === 'resident' && $this->mayManage($m,$member)]),
            'cards' => Crm::cardRows()->where('apartment.id',$apartment)->where(fn ($q) => $q->whereIn('minicrm_cards.membership_id',$cardMembershipIds)->when($cardManager,fn ($q) => $q->orWhere('household.status','active')))->orderByDesc('minicrm_cards.id')->get()->map(fn ($card) => $this->visibleCard($card, $this->uid($r), $m->role))]);
    }

    public function saveHouseholdMember(Request $r, int $apartment)
    {
        $this->requireResidentRole($r);
        $d = $r->validate(['name'=>'required|string|max:200', 'relationship'=>'required|in:parent,child,spouse,tenant,other']);
        // Older clients let users paste a phone into the offline name field.
        // Treat a valid phone-shaped name as an intentional invitation, never
        // save it as a plain name or let an unauthenticated lookup claim it.
        if(preg_match('/\A(?:0|84)[0-9]{9}\z/',trim($d['name']))){
            $r->replace(['phone'=>trim($d['name']),'relationship'=>$d['relationship']]);
            return $this->phoneInvite($r,$apartment);
        }
        $id = DB::transaction(function () use ($r, $apartment, $d) {
            $a = Crm::apartment($apartment, true);
            $actor = Crm::member($apartment, $this->uid($r), true);
            abort_if(Crm::occupancy($apartment) >= Crm::limit($a), 409, 'apartment_capacity_reached');
            $id = Crm::table('household_members')->insertGetId($d + ['apartment_id'=>$apartment, 'added_by'=>$actor->user_id, 'status'=>'active', 'created_at'=>now(), 'updated_at'=>now()]);
            Crm::auditHousehold($r, 'household.saved', $id, $apartment, null, ['source'=>'resident_manager','actor_apartment_role'=>$actor->role]);
            return $id;
        }, 3);
        return $this->ok(Crm::householdView(Crm::table('household_members')->find($id)), 201);
    }

    public function removeHouseholdMember(Request $r, int $apartment, int $household)
    {
        $d = $r->validate(['reason'=>'nullable|string|max:1000']);
        $history = DB::transaction(function () use ($r, $apartment, $household, $d) {
            Crm::apartment($apartment, true);
            $actor = Crm::member($apartment, $this->uid($r), true);
            $r->attributes->set('crm_actor_apartment_role', $actor->role);
            $row = Crm::householdMembers($apartment)->where('id',$household)->first();
            abort_unless($row,404);
            abort_unless($this->mayManage($actor,$row),403);
            if ($row->invitation_expires_at) {
                Crm::table('household_members')->where('id',$household)->update(['status'=>'revoked','phone_lookup_hash'=>null,'updated_at'=>now()]);
                Crm::table('invitations')->where('household_member_id',$household)->whereNull('accepted_by')->update(['revoked_at'=>now(),'updated_at'=>now()]);
                Crm::auditHousehold($r,'invitation.revoked',$household,$apartment,$row);
                return null;
            }
            return Checkout::household($r, $apartment, $household, $d['reason'] ?? null);
        }, 3);
        return $this->ok(['id'=>$household, 'status'=>'revoked', 'history_id'=>$history]);
    }

    public function invite(Request $r, int $apartment)
    {
        $this->requireResidentRole($r);
        $d = $r->validate(['household_member_id'=>'nullable|integer']);
        $householdId = $d['household_member_id'] ?? null;
        $uid = $this->uid($r);
        $token = Str::random(64);
        $id = DB::transaction(function () use ($r, $apartment, $uid, $token, $householdId) {
            $a = Crm::apartment($apartment, true);
            $actor = Crm::member($apartment, $uid, true);
            if ($householdId !== null) {
                $row = Crm::householdMembers($apartment)->where('id', $householdId)->first();
                abort_unless($row,404);
                abort_unless($this->mayManage($actor,$row),403);
                abort_if($row->invitation_expires_at || $row->invited_role !== 'resident',409,'phone_invitation_required');
                // A replacement invitation invalidates all previous unused codes for this profile.
                Crm::table('invitations')->where('apartment_id', $apartment)->where('household_member_id', $householdId)->whereNull('accepted_by')->whereNull('revoked_at')->update(['revoked_at'=>now(), 'updated_at'=>now()]);
            } else {
                abort_if(Crm::occupancy($apartment) >= Crm::limit($a), 409, 'apartment_capacity_reached');
            }
            $id = Crm::table('invitations')->insertGetId(['household_member_id'=>$householdId, 'apartment_id' => $apartment, 'inviter_id' => $uid, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
            Crm::audit($r, 'invitation.created', 'invitation', $id, ['apartment_id'=>$apartment,'apartment_code'=>$a->code,'household_member_id'=>$householdId,'actor_apartment_role'=>$actor->role,'member_name'=>$householdId ? Crm::table('household_members')->where('id',$householdId)->value('name') : null]);

            return $id;
        }, 3);

        return $this->ok(['id' => $id, 'token' => $token, 'expires_in' => 86400], 201);
    }

    public function phoneInvite(Request $r, int $apartment)
    {
        $d = $r->validate([
            'phone'=>'required|string|max:11',
            'phone_confirmation'=>'sometimes|required|string|max:11',
            'role'=>'sometimes|string',
            'valid_until'=>'nullable|date|required_if:role,tenant_representative',
            'name'=>'sometimes|required|string|max:200',
            'relationship'=>'sometimes|required|in:parent,child,spouse,tenant,other',
            'message'=>'nullable|string|max:1000',
            'household_member_id'=>'nullable|integer|min:1',
        ]);
        abort_unless(preg_match('/\A(?:0|84)([0-9]{9})\z/', $d['phone'], $match), 422, 'invalid_phone');
        abort_if(isset($d['phone_confirmation']) && $d['phone'] !== $d['phone_confirmation'], 422, 'phone_confirmation_mismatch');
        $hashes = array_map(fn ($prefix) => hash_hmac('sha256', $prefix.$match[1], (string) config('app.key')), ['0','84']);
        $role = $d['role'] ?? 'resident';
        abort_unless(in_array($role,['resident','co_owner','tenant_representative'],true),422,'member_role_not_allowed');
        $until = $role === 'tenant_representative' ? Carbon::parse($d['valid_until'])->utc()->toDateTimeString() : null;
        abort_if($until && now()->gte($until),422,'invitation_expiry_invalid');
        $result = DB::transaction(function () use ($r,$apartment,$d,$hashes,$role,$until) {
            $a = Crm::apartment($apartment,true);
            $actor = Crm::member($apartment,$this->uid($r),true);
            abort_if($role !== 'resident' && $actor->role !== 'owner',403,'member_role_not_allowed');
            // Convert an existing offline slot explicitly, or recover a legacy
            // profile whose name was exactly this phone. Only its manager can do so.
            $row=null;
            if(!empty($d['household_member_id'])){
                $row=Crm::householdMembers($apartment)->where('id',$d['household_member_id'])->lockForUpdate()->first();
                abort_unless($row,404);
            }else{
                $digits=substr($d['phone'],-9);
                $legacyRows=Crm::householdMembers($apartment)->whereNull('phone_lookup_hash')->whereNull('invitation_expires_at')
                    ->whereIn('name',['0'.$digits,'84'.$digits])->limit(2)->lockForUpdate()->get();
                abort_if($legacyRows->count()>1,409,'phone_profile_exists');
                $row=$legacyRows->first();
            }
            if($row){
                abort_unless($this->mayManage($actor,$row),403);
                abort_if($row->phone_lookup_hash||$row->invitation_expires_at,409,'phone_profile_exists');
            }else abort_if(Crm::occupancy($apartment) >= Crm::limit($a),409,'apartment_capacity_reached');
            Crm::requireUniqueRoleSlot($apartment,$role,null,$row?->id);
            // Reserve a household slot without requiring an existing Zalo account.
            $knownUsers = ExternalIdentity::query()->where('provider','zalo')->whereIn('app_scope',[config('bridge.zalo.web_app_scope'),config('bridge.zalo.miniapp_app_scope')])->whereNotNull('phone_verified_at')->whereIn('phone_lookup_hash',$hashes)->distinct()->pluck('user_id');
            abort_if($knownUsers->count() === 1 && Crm::active(Crm::table('memberships'))->where('apartment_id',$apartment)->where('user_id',$knownUsers->first())->exists(),409,'already_member');
            // Keep backwards compatibility for older clients sending a full offline profile.
            $legacy = isset($d['name']);
            $duplicates = $legacy ? Crm::table('household_members')->where('status','active') : Crm::householdMembers($apartment);
            abort_if($duplicates->whereIn('phone_lookup_hash',$hashes)->exists(),409,'phone_profile_exists');
            $masked='••••'.substr($d['phone'],-4);
            if($row){
                $name=preg_match('/\A(?:0|84)[0-9]{9}\z/',$row->name)?$masked:$row->name;
                $before=clone $row;$before->name=$name;
                Crm::table('household_members')->where('id',$row->id)->update([
                    'name'=>$name,'phone_lookup_hash'=>$hashes[1],'added_by'=>$actor->user_id,
                    'invitation_message'=>$d['message']??null,'invited_role'=>$role,'invited_valid_until'=>$until,'updated_at'=>now(),
                ]);
                // Existing offline profiles keep their slot and any cards; their
                // individual owner-approval requests expire after 24 hours.
                Crm::table('invitations')->where('household_member_id',$row->id)->whereNull('accepted_by')->whereNull('revoked_at')->update(['revoked_at'=>now(),'updated_at'=>now()]);
                Crm::auditHousehold($r,'household.saved',$row->id,$apartment,$before,['source'=>'phone_reissued','actor_apartment_role'=>$actor->role]);
                return ['id'=>$row->id,'status'=>'pending'];
            }
            $id = Crm::table('household_members')->insertGetId([
                'apartment_id'=>$apartment,'name'=>isset($d['name'])&&!preg_match('/\A(?:0|84)[0-9]{9}\z/',$d['name'])?$d['name']:$masked,'relationship'=>$d['relationship'] ?? 'other',
                'phone_lookup_hash'=>$hashes[1],'added_by'=>$actor->user_id,'status'=>'active',
                'invitation_message'=>$d['message'] ?? null,'invitation_expires_at'=>$legacy && $role === 'resident' ? null : now()->addDays(7),
                'invited_role'=>$role,'invited_valid_until'=>$until,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            Crm::auditHousehold($r,'household.saved',$id,$apartment,null,['source'=>'phone','actor_apartment_role'=>$actor->role]);
            return ['id'=>$id,'status'=>$legacy && $role === 'resident' ? 'offline' : 'pending','invited_role'=>$role,'invited_valid_until'=>$until];
        },3);
        return $this->ok($result,201);
    }

    // Phone numbers are not secret invite codes. Only the authenticated account
    // with a unique verified match can discover or claim the reserved profiles.
    private function verifiedPhoneHash(Request $r): string
    {
        $d = $r->validate(['phone'=>'required|string|max:11']);
        abort_unless(preg_match('/\A(?:0|84)([0-9]{9})\z/', $d['phone'], $match),422,'invalid_phone');
        $hashes = array_map(fn ($prefix) => hash_hmac('sha256',$prefix.$match[1],(string)config('app.key')),['0','84']);
        $targets = ExternalIdentity::query()->where('provider','zalo')
            ->whereIn('app_scope',[config('bridge.zalo.web_app_scope'),config('bridge.zalo.miniapp_app_scope')])
            ->whereNotNull('phone_verified_at')->whereIn('phone_lookup_hash',$hashes)->distinct()->limit(2)->pluck('user_id');
        abort_unless($targets->count() === 1 && (int)$targets->first() === $this->uid($r),403,'phone_verification_required');
        return $hashes[1];
    }

    public function phoneLookup(Request $r)
    {
        $this->requireResidentRole($r);
        $hash = $this->verifiedPhoneHash($r);
        $uid = $this->uid($r);
        $rows = Crm::table('household_members')->join('minicrm_apartments as a','a.id','=','minicrm_household_members.apartment_id')
            ->where('minicrm_household_members.status','active')->where('a.is_active',true)->where('phone_lookup_hash',$hash)
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('minicrm_memberships as im')->whereColumn('im.apartment_id','minicrm_household_members.apartment_id')->whereColumn('im.user_id','minicrm_household_members.added_by')
                    ->where('im.status','active')->whereIn('im.role',Crm::MEMBER_MANAGERS)->where(fn ($q) => $q->whereNull('im.starts_at')->orWhere('im.starts_at','<=',now()))->where(fn ($q) => $q->whereNull('im.valid_until')->orWhere('im.valid_until','>',now()));
            })->whereNotExists(function ($q) use ($uid) {
                $q->selectRaw('1')->from('minicrm_memberships as existing_member')->whereColumn('existing_member.apartment_id','minicrm_household_members.apartment_id')->where('existing_member.user_id',$uid)
                    ->where('existing_member.status','active')->where(fn ($q) => $q->whereNull('existing_member.starts_at')->orWhere('existing_member.starts_at','<=',now()))->where(fn ($q) => $q->whereNull('existing_member.valid_until')->orWhere('existing_member.valid_until','>',now()));
            })->select('minicrm_household_members.id','a.code as apartment_code','minicrm_household_members.relationship')->orderBy('minicrm_household_members.id')->get();
        return $this->ok($rows);
    }

    // Legacy phone-claim endpoint now queues an approval instead of granting access.
    public function phoneClaim(Request $r)
    {
        return $this->phoneRequest($r);
    }

    public function phoneRequest(Request $r)
    {
        $this->requireResidentRole($r);
        $d = $r->validate(['phone'=>'required|string|max:11','household_member_id'=>'sometimes|required|integer|min:1']);
        abort_unless(preg_match('/\A(?:0|84)([0-9]{9})\z/', $d['phone'], $match),422,'invalid_phone');
        $hash = hash_hmac('sha256','84'.$match[1],(string)config('app.key'));
        $uid = $this->uid($r);
        $hashes = [$hash, hash_hmac('sha256','0'.$match[1],(string) config('app.key'))];
        $targets = ExternalIdentity::query()->where('provider','zalo')->whereIn('app_scope',[config('bridge.zalo.web_app_scope'),config('bridge.zalo.miniapp_app_scope')])->whereNotNull('phone_verified_at')->whereIn('phone_lookup_hash',$hashes)->distinct()->pluck('user_id');
        abort_if($targets->isNotEmpty() && ($targets->count() !== 1 || (int)$targets->first() !== $uid),409,'phone_request_unavailable');
        $result = DB::transaction(function () use ($r,$d,$uid,$hashes) {
            // Only effective reservations qualify. Public apartment codes must never
            // be used to select a reservation; ambiguous matches require owner/BQL assistance.
            $rows = Crm::table('household_members as h')->join('minicrm_apartments as a','a.id','=','h.apartment_id')
                ->where('h.status','active')->where('a.is_active',true)->whereIn('h.phone_lookup_hash',$hashes)
                ->where(fn($q)=>$q->whereNull('h.invitation_expires_at')->orWhere('h.invitation_expires_at','>',now()))
                ->whereExists(function($q){$q->selectRaw('1')->from('minicrm_memberships as im')->whereColumn('im.apartment_id','h.apartment_id')->whereColumn('im.user_id','h.added_by')->where('im.status','active')->whereIn('im.role',Crm::MEMBER_MANAGERS)->where(fn($q)=>$q->whereNull('im.starts_at')->orWhere('im.starts_at','<=',now()))->where(fn($q)=>$q->whereNull('im.valid_until')->orWhere('im.valid_until','>',now()));})
                ->limit(2)->get(['h.*']);
            if ($rows->count() !== 1 || (isset($d['household_member_id']) && (int)$d['household_member_id'] !== (int)$rows->first()?->id)) {
                Crm::audit($r,'phone_request.denied','invitation',0,['reason'=>$rows->isEmpty()?'missing_reservation':($rows->count()>1?'ambiguous_reservation':'reservation_mismatch'),'user_id'=>$uid]);
                return ['error'=>'phone_request_unavailable'];
            }
            $row = $rows->first();
            $a = Crm::apartment($row->apartment_id,true);
            $row = Crm::householdMembers($a->id)->where('id',$row->id)->whereIn('phone_lookup_hash',$hashes)->lockForUpdate()->first();
            abort_unless($row && $row->added_by && (!$row->invitation_expires_at || now()->lt($row->invitation_expires_at)),409,'phone_request_unavailable');
            $role = $this->invitationRole($row,Crm::member($a->id,$row->added_by,true));
            Crm::requireUniqueRoleSlot($a->id,$role,null,$row->id);
            abort_if(Crm::active(Crm::table('memberships'))->where('apartment_id',$a->id)->where('user_id',$uid)->exists(),409,'already_member');
            $pending = Crm::table('invitations')->where('household_member_id',$row->id)->where('requires_owner_approval',true)
                ->whereNull('accepted_by')->whereNull('revoked_at')->where('expires_at','>',now())->lockForUpdate()->first();
            if ($pending) {
                if ((int)$pending->target_user_id === $uid) return ['id'=>$pending->id,'status'=>'pending'];
                Crm::audit($r,'phone_request.denied','invitation',$pending->id,['reason'=>'other_request_pending','user_id'=>$uid,'apartment_id'=>$a->id,'household_member_id'=>$row->id]);
                return ['error'=>'phone_request_unavailable'];
            }
            $id = Crm::table('invitations')->insertGetId([
                'apartment_id'=>$a->id,'household_member_id'=>$row->id,'inviter_id'=>$row->added_by,'target_user_id'=>$uid,'requires_owner_approval'=>true,
                'relationship'=>$row->relationship,'invited_role'=>$role,'invited_valid_until'=>$row->invited_valid_until,'token_hash'=>hash('sha256',Str::random(64)),
                'expires_at'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now(),
            ]);
            Crm::audit($r,'phone_request.created','invitation',$id,['user_id'=>$uid,'apartment_id'=>$a->id,'apartment_code'=>$a->code,'household_member_id'=>$row->id,'inviter_id'=>$row->added_by,'after'=>['status'=>'pending','role'=>$role]]);
            return ['id'=>$id,'status'=>'pending'];
        },3);
        abort_if(isset($result['error']),409,$result['error'] ?? '');
        return $this->ok($result,202);
    }

    public function myPhoneRequests(Request $r)
    {
        $rows = Crm::table('invitations')->where('requires_owner_approval',true)->where('target_user_id',$this->uid($r))
            ->orderByDesc('id')->limit(20)->get(['id','accepted_by','revoked_at','expires_at','created_at','invited_role','invited_valid_until']);
        return $this->ok($rows->map(fn ($v) => ['id'=>$v->id,'created_at'=>$v->created_at,'invited_role'=>$v->invited_role,'invited_valid_until'=>$v->invited_valid_until,'status'=>$v->accepted_by?'accepted':($v->revoked_at?'revoked':(now()->gte($v->expires_at)?'expired':'pending'))]));
    }

    public function ownerPhoneRequests(Request $r, int $apartment)
    {
        $actor = Crm::member($apartment,$this->uid($r),true);
        abort_unless($actor->role === 'owner',403);
        $rows = Crm::table('invitations')->join('users as u','u.id','=','minicrm_invitations.target_user_id')
            ->join('minicrm_household_members as h','h.id','=','minicrm_invitations.household_member_id')
            ->where('minicrm_invitations.apartment_id',$apartment)->where('requires_owner_approval',true)
            ->where('h.status','active')->whereNull('accepted_by')->whereNull('revoked_at')->where('expires_at','>',now())
            ->orderByDesc('minicrm_invitations.id')->get(['minicrm_invitations.id','minicrm_invitations.household_member_id','h.name as household_name','u.name as requester_name','minicrm_invitations.target_user_id','minicrm_invitations.created_at','minicrm_invitations.expires_at','minicrm_invitations.invited_role','minicrm_invitations.invited_valid_until']);
        return $this->ok($rows);
    }

    public function decidePhoneRequest(Request $r, int $apartment, int $invitation)
    {
        $d = $r->validate(['decision'=>'required|in:approve,reject']);
        return DB::transaction(function () use ($r,$apartment,$invitation,$d) {
            Crm::apartment($apartment,true);
            $actor = Crm::member($apartment,$this->uid($r),true);
            abort_unless($actor->role === 'owner',403);
            $v = Crm::table('invitations')->where('id',$invitation)->where('apartment_id',$apartment)
                ->where('requires_owner_approval',true)->lockForUpdate()->first();
            abort_unless($v,404);
            abort_if($v->accepted_by || $v->revoked_at || now()->gte($v->expires_at),409,'invitation_unavailable');
            $r->attributes->set('crm_actor_apartment_role',$actor->role);
            if ($d['decision'] === 'reject') {
                $household = Crm::householdMembers($apartment)->where('id',$v->household_member_id)->first();
                if ($household?->invitation_expires_at) {
                    Crm::table('household_members')->where('id',$household->id)->update(['status'=>'revoked','phone_lookup_hash'=>null,'updated_at'=>now()]);
                    Crm::auditHousehold($r,'invitation.revoked',$household->id,$apartment,$household,['recipient_id'=>$v->target_user_id,'decision'=>'rejected']);
                }
                Crm::table('invitations')->where('id',$v->id)->update(['revoked_at'=>now(),'updated_at'=>now()]);
                Crm::audit($r,'phone_request.rejected','invitation',$v->id,['apartment_id'=>$apartment,'user_id'=>$v->target_user_id,'household_member_id'=>$v->household_member_id,'before'=>['status'=>'pending'],'after'=>['status'=>'revoked']]);
                return $this->ok(['id'=>$v->id,'status'=>'revoked']);
            }
            return $this->acceptInvitation($r,$v,(int)$v->target_user_id);
        },3);
    }

    public function incoming(Request $r)
    {
        if (!Crm::systemActive()) return $this->ok([]);
        $rows = Crm::table('invitations')->join('minicrm_apartments as a','a.id','=','minicrm_invitations.apartment_id')
            ->where('a.is_active',true)->whereExists(function ($q) {
                $q->selectRaw('1')->from('minicrm_memberships as im')->whereColumn('im.apartment_id','minicrm_invitations.apartment_id')->whereColumn('im.user_id','minicrm_invitations.inviter_id')
                    ->where('im.status','active')->whereIn('im.role',Crm::MEMBER_MANAGERS)->where(fn ($q) => $q->whereNull('im.starts_at')->orWhere('im.starts_at','<=',now()))->where(fn ($q) => $q->whereNull('im.valid_until')->orWhere('im.valid_until','>',now()));
            })->where('target_user_id',$this->uid($r))->where('requires_owner_approval',false)->whereNull('accepted_by')->whereNull('revoked_at')->where('expires_at','>',now())
            ->select('minicrm_invitations.id','minicrm_invitations.apartment_id','a.code as apartment_code','expires_at','relationship')->orderByDesc('minicrm_invitations.id')->get();
        $offers = $this->phoneOffers($this->uid($r))->whereNotExists(function ($q) {
            $q->selectRaw('1')->from('minicrm_invitations as pi')->whereColumn('pi.household_member_id','h.id')->where('pi.requires_owner_approval',true)->whereNull('pi.accepted_by')->whereNull('pi.revoked_at')->where('pi.expires_at','>',now());
        })->get(['h.invited_role','h.invited_valid_until','h.id as offer_id','h.apartment_id','a.code as apartment_code','h.invitation_expires_at as expires_at','h.invitation_message as message'])->map(function ($offer) {
            $offer->id = 'phone-'.$offer->offer_id;
            $offer->glpi_pending = false;
            return $offer;
        });
        return $this->ok($rows->concat($offers)->values());
    }

    private function verifiedHashes(int $uid): array
    {
        $query = ExternalIdentity::query()->where('provider','zalo')
            ->whereIn('app_scope',[config('bridge.zalo.web_app_scope'),config('bridge.zalo.miniapp_app_scope')])
            ->whereNotNull('phone_verified_at')->whereNotNull('phone_lookup_hash');
        $matched = [];
        foreach ((clone $query)->where('user_id',$uid)->get() as $identity) {
            // The identity bridge may have stored either local or international digits.
            try { $phone = $identity->phone_encrypted; } catch (\Throwable) { continue; }
            if (!$phone || !preg_match('/\A(?:0|84)([0-9]{9})\z/',$phone,$match)) continue;
            $hashes = array_map(fn ($prefix)=>hash_hmac('sha256',$prefix.$match[1],(string) config('app.key')),['0','84']);
            $users = (clone $query)->whereIn('phone_lookup_hash',$hashes)->distinct()->pluck('user_id');
            if ($users->count() === 1 && (int)$users->first() === $uid) $matched[] = $hashes[1];
        }
        return array_values(array_unique($matched));
    }

    private function phoneOffers(int $uid)
    {
        return Crm::table('household_members as h')->join('minicrm_apartments as a','a.id','=','h.apartment_id')
            ->where('a.is_active',true)->where('h.status','active')->where('h.invitation_expires_at','>',now())
            ->whereIn('h.phone_lookup_hash',$this->verifiedHashes($uid))
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('minicrm_memberships as im')->whereColumn('im.apartment_id','h.apartment_id')->whereColumn('im.user_id','h.added_by')
                    ->where('im.status','active')->whereIn('im.role',Crm::MEMBER_MANAGERS)->where(fn ($q)=>$q->whereNull('im.starts_at')->orWhere('im.starts_at','<=',now()))->where(fn ($q)=>$q->whereNull('im.valid_until')->orWhere('im.valid_until','>',now()));
            })->whereNotExists(function ($q) use ($uid) {
                $q->selectRaw('1')->from('minicrm_memberships as m')->whereColumn('m.apartment_id','h.apartment_id')->where('m.user_id',$uid)->where('m.status','active')->where(fn ($q)=>$q->whereNull('m.starts_at')->orWhere('m.starts_at','<=',now()))->where(fn ($q)=>$q->whereNull('m.valid_until')->orWhere('m.valid_until','>',now()));
            });
    }

    public function decidePhoneOffer(Request $r, int $household)
    {
        $d = $r->validate(['decision'=>'required|in:accept,reject']);
        $this->requireResidentRole($r);
        $uid = $this->uid($r);
        return DB::transaction(function () use ($r,$household,$d,$uid) {
            $offer = $this->phoneOffers($uid)->where('h.id',$household)->first(['h.*']);
            abort_unless($offer,404);
            Crm::apartment($offer->apartment_id,true);
            $offer = $this->phoneOffers($uid)->where('h.id',$household)->first(['h.*']);
            abort_unless($offer,409,'invitation_unavailable');
            if ($d['decision'] === 'reject') {
                Crm::table('household_members')->where('id',$household)->update(['status'=>'revoked','phone_lookup_hash'=>null,'updated_at'=>now()]);
                Crm::table('invitations')->where('household_member_id',$household)->whereNull('accepted_by')->update(['revoked_at'=>now(),'updated_at'=>now()]);
                Crm::auditHousehold($r,'invitation.revoked',$household,$offer->apartment_id,$offer,['recipient_id'=>$uid,'decision'=>'rejected']);
                return $this->ok(['status'=>'rejected']);
            }
            $role = $this->invitationRole($offer,Crm::member($offer->apartment_id,$offer->added_by,true));
            Crm::requireUniqueRoleSlot($offer->apartment_id,$role,null,$household);
            if ($role !== 'resident') {
                $pending = Crm::table('invitations')->where('household_member_id',$household)->where('requires_owner_approval',true)->whereNull('accepted_by')->whereNull('revoked_at')->where('expires_at','>',now())->lockForUpdate()->first();
                if ($pending) {
                    abort_unless((int)$pending->target_user_id === $uid,409,'invitation_unavailable');
                    return $this->ok(['id'=>$pending->id,'status'=>'pending'],202);
                }
                $id = Crm::table('invitations')->insertGetId(['apartment_id'=>$offer->apartment_id,'household_member_id'=>$household,'inviter_id'=>$offer->added_by,'target_user_id'=>$uid,'requires_owner_approval'=>true,'relationship'=>$offer->relationship,'invited_role'=>$role,'invited_valid_until'=>$offer->invited_valid_until,'token_hash'=>hash('sha256',Str::random(64)),'expires_at'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);
                Crm::audit($r,'phone_request.created','invitation',$id,['user_id'=>$uid,'apartment_id'=>$offer->apartment_id,'household_member_id'=>$household,'inviter_id'=>$offer->added_by,'after'=>['status'=>'pending','role'=>$role]]);
                return $this->ok(['id'=>$id,'status'=>'pending'],202);
            }
            $id = Crm::table('invitations')->insertGetId(['apartment_id'=>$offer->apartment_id,'household_member_id'=>$household,'inviter_id'=>$offer->added_by,'target_user_id'=>$uid,'token_hash'=>hash('sha256',Str::random(64)),'expires_at'=>$offer->invitation_expires_at,'created_at'=>now(),'updated_at'=>now()]);
            return $this->acceptInvitation($r,Crm::table('invitations')->find($id));
        },3);
    }

    public function acceptPhone(Request $r, int $invitation)
    {
        $this->requireResidentRole($r);
        return $this->acceptInvitation($r, Crm::table('invitations')->where('id',$invitation)->where('target_user_id',$this->uid($r))->where('requires_owner_approval',false)->first());
    }

    /** Mini App managers may read workflow progress, never GLPI credentials or internal request content. */
    public function serviceRequests(Request $r, int $apartment)
    {
        $actor = Crm::member($apartment,$this->uid($r),true);
        $q = Crm::table('service_requests')->where('apartment_id',$apartment)->where('sync_status','!=','trashed');
        // A tenant representative may only see requests they initiated, not the owner's verification/history.
        if ($actor->role === 'tenant_representative') {
            $expression = match (DB::connection()->getDriverName()) {
                'pgsql' => "(CAST(details AS jsonb)->>'actor')",
                'sqlite' => "json_extract(details, '$.actor')",
                default => "JSON_UNQUOTE(JSON_EXTRACT(details, '$.actor'))",
            };
            $q->whereRaw($expression.' = ?', ['user:'.$actor->user_id]);
        }
        return $q->orderByDesc('id')
            ->select('id','kind','status','workflow_stage','ticket_id','approval_id','sync_status','created_at','updated_at')
            ->paginate(20);
    }

    private function myServiceRequestQuery(Request $r)
    {
        $uid=$this->uid($r);
        $actor=match(DB::connection()->getDriverName()){
            'pgsql'=>"(CAST(sr.details AS jsonb)->>'actor')",
            'sqlite'=>"json_extract(sr.details, '$.actor')",
            default=>"JSON_UNQUOTE(JSON_EXTRACT(sr.details, '$.actor'))",
        };
        $subject=match(DB::connection()->getDriverName()){
            'pgsql'=>"(CAST(sr.details AS jsonb)->>'user_id')",
            'sqlite'=>"CAST(json_extract(sr.details, '$.user_id') AS TEXT)",
            default=>"JSON_UNQUOTE(JSON_EXTRACT(sr.details, '$.user_id'))",
        };
        return Crm::table('service_requests as sr')->leftJoin('minicrm_apartments as apt','apt.id','=','sr.apartment_id')
            ->where('sr.sync_status','!=','trashed')
            ->where(fn ($q)=>$q->whereRaw($actor.' = ?',['user:'.$uid])->orWhere(fn ($q)=>$q->whereRaw($subject.' = ?',[(string)$uid])
                ->where(fn ($q)=>$q->whereIn('sr.kind',['verification','card_request'])->orWhere(fn ($q)=>$q->where('sr.kind','member_change')->where('sr.details','like','%"action":"membership.updated"%')))))
            ->where('sr.kind','!=','member_invitation')
            ->where(fn ($q)=>$q->where('sr.kind','!=','member_change')->orWhere(fn ($q)=>$q->where('sr.details','not like','%"action":"membership.assigned"%')->where('sr.details','not like','%"action":"household.saved"%')));
    }

    public function myServiceRequests(Request $r)
    {
        $filters=$r->validate(['apartment_id'=>'nullable|integer|min:1']);
        return $this->myServiceRequestQuery($r)
            ->when(isset($filters['apartment_id']),fn ($q)=>$q->where('sr.apartment_id',$filters['apartment_id']))
            ->select('sr.id','sr.kind','sr.workflow_stage','sr.ticket_id','sr.sync_status','sr.created_at','sr.updated_at','sr.resident_closed_at','apt.code as apartment_code')
            ->selectRaw("CASE WHEN sr.workflow_stage='done' AND sr.ticket_id IS NOT NULL AND sr.sync_status='synced' AND sr.revision=sr.synced_revision AND sr.resident_closed_at IS NULL THEN 1 ELSE 0 END as ticket_ready_to_close")
            ->orderByDesc('sr.id')->paginate(20);
    }

    public function closeServiceRequest(Request $r,int $serviceRequest)
    {
        // Only the resident's own request, not arbitrary tickets in their apartment.
        abort_unless($this->myServiceRequestQuery($r)->where('sr.id',$serviceRequest)->exists(),404);
        return $this->ok(DB::transaction(function () use ($r,$serviceRequest) {
            $q=Crm::table('service_requests')->where('id',$serviceRequest);
            $row=(clone $q)->lockForUpdate()->first();
            abort_unless($row,404);
            if ($row->resident_closed_at) return ['id'=>$row->id,'resident_closed_at'=>$row->resident_closed_at];
            abort_unless(ServiceRequests::enabled(),409,'glpi_workflow_disabled');
            abort_unless($row->workflow_stage==='done' && $row->ticket_id && $row->sync_status==='synced' && (int)$row->revision===(int)$row->synced_revision,409,'ticket_not_ready_to_close');
            $client=GlpiClient::configured();
            $matches=fn ($ticket)=>($ticket['name']??null)===ServiceRequests::title($row) && isset($ticket['entities_id']) && (int)$ticket['entities_id']===(int)config('minicrm.glpi_entity_id') && (int)($ticket['is_deleted']??0)===0 && (int)($ticket['global_validation']??0)!==4;
            try {
                $ticket=$client->getItem('Ticket',(int)$row->ticket_id);
                abort_unless($matches($ticket) && in_array((int)($ticket['status']??0),[5,6],true),409,'ticket_not_ready_to_close');
                if ((int)$ticket['status']===5) {
                    try { $client->updateItem('Ticket',(int)$row->ticket_id,['status'=>6]); }
                    catch (GlpiApiException) { /* Verify even if the write response was lost. */ }
                    $ticket=$client->getItem('Ticket',(int)$row->ticket_id);
                    abort_unless($matches($ticket) && (int)($ticket['status']??0)===6,409,'helpdesk_close_unconfirmed');
                }
            } catch (GlpiApiException) { abort(409,'helpdesk_close_unconfirmed'); }
            $at=now();
            $q->update(['resident_closed_at'=>$at,'resident_closed_by'=>$this->uid($r),'updated_at'=>$at]);
            return ['id'=>$row->id,'resident_closed_at'=>$at->toISOString()];
        }));
    }

    public function invitations(Request $r, int $apartment)
    {
        $actor = Crm::member($apartment, $this->uid($r), true);

        // The share token is returned once during creation, never in a list.
        return Crm::table('invitations')->where('minicrm_invitations.apartment_id', $apartment)->where('requires_owner_approval',false)
            ->when($actor->role === 'tenant_representative', fn ($q) => $q->where('inviter_id', $actor->user_id))
            ->join('users as inviter', 'inviter.id', '=', 'minicrm_invitations.inviter_id')
            ->leftJoin('users as recipient', 'recipient.id', '=', 'minicrm_invitations.accepted_by')
            ->leftJoin('minicrm_household_members as household', 'household.id', '=', 'minicrm_invitations.household_member_id')
            ->leftJoin('minicrm_memberships as inviter_member', function ($join) {
                $join->on('inviter_member.user_id', '=', 'minicrm_invitations.inviter_id')
                    ->on('inviter_member.apartment_id', '=', 'minicrm_invitations.apartment_id');
            })
            ->select('minicrm_invitations.id', 'minicrm_invitations.apartment_id', 'inviter_id', 'accepted_by', 'expires_at', 'revoked_at',
                'minicrm_invitations.created_at', 'minicrm_invitations.updated_at', 'minicrm_invitations.household_member_id', 'household.name as household_name', 'inviter.name as inviter_name', 'recipient.name as recipient_name',
                'inviter_member.role as inviter_role', 'inviter_member.status as inviter_status', 'inviter_member.valid_until as inviter_valid_until')
            ->selectRaw('CASE WHEN minicrm_invitations.target_user_id IS NULL THEN 0 ELSE 1 END AS is_phone_invitation')
            ->orderByDesc('minicrm_invitations.id')->paginate(25)->through(function ($invitation) use ($actor) {
                $invitation->status = $invitation->revoked_at ? 'revoked' : ($invitation->accepted_by ? 'accepted' : (now()->gte($invitation->expires_at) ? 'expired' : 'pending'));
                if ($invitation->status === 'pending' && ($invitation->inviter_status !== 'active'
                    || ! in_array($invitation->inviter_role, Crm::MEMBER_MANAGERS, true)
                    || ($invitation->inviter_valid_until && now()->gte($invitation->inviter_valid_until)))) {
                    $invitation->status = 'expired';
                }
                if ($actor->role === 'tenant_representative') { unset($invitation->accepted_by, $invitation->recipient_name); }
                unset($invitation->inviter_role, $invitation->inviter_status, $invitation->inviter_valid_until);

                return $invitation;
            });
    }

    public function accept(Request $r)
    {
        $this->requireResidentRole($r);
        $d = $r->validate(['token' => 'required|string|size:64']);
        return $this->acceptInvitation($r, Crm::table('invitations')->where('token_hash', hash('sha256', $d['token']))->whereNull('target_user_id')->first());
    }

    private function acceptInvitation(Request $r, $v, ?int $approvedRecipient = null)
    {
        $uid = $approvedRecipient ?? $this->uid($r);
        $id = DB::transaction(function () use ($r, $v, $uid, $approvedRecipient) {
            abort_unless($v, 404);
            Crm::apartment($v->apartment_id, true);
            $v = Crm::table('invitations')->where('id', $v->id)->lockForUpdate()->first();
            abort_unless($v && (!$v->target_user_id || (int) $v->target_user_id === $uid), 409, 'invitation_unavailable');
            abort_if((bool)$v->requires_owner_approval !== ($approvedRecipient !== null),403,'phone_owner_approval_required');
            abort_if($v->revoked_at || $v->accepted_by || now()->gte($v->expires_at), 409, 'invitation_unavailable');
            $inviter = Crm::member($v->apartment_id, $v->inviter_id, true);
            $role = $this->invitationRole($v,$inviter);
            abort_if($role !== 'resident' && ($approvedRecipient === null || !$v->household_member_id),403,'phone_owner_approval_required');
            $before = Crm::membershipSnapshot($v->apartment_id, $uid);
            abort_if(Crm::active(Crm::table('memberships'))->where('apartment_id', $v->apartment_id)->where('user_id', $uid)->exists(), 409, 'already_member');
            $household = null;
            if ($v->household_member_id !== null) {
                $household = Crm::householdMembers($v->apartment_id)->where('id', $v->household_member_id)->first();
                abort_unless($household && $this->mayManage($inviter,$household), 409, 'invitation_unavailable');
                if ($household->invitation_expires_at) {
                    abort_if(now()->gte($household->invitation_expires_at),409,'invitation_unavailable');
                }
                abort_unless($household->invited_role === $role && $household->invited_valid_until === $v->invited_valid_until,409,'invitation_unavailable');
                // Replace the reserved resident slot, inside the same apartment transaction.
                Crm::table('household_members')->where('id', $household->id)->update(['status'=>'linked', 'phone_lookup_hash'=>null, 'updated_at'=>now()]);
            }
            $id = Crm::assign($v->apartment_id, $uid, $role, $v->invited_valid_until);
            Crm::table('memberships')->where('id',$id)->update(['added_by'=> $household ? $household->added_by : $v->inviter_id, 'relationship'=>$v->relationship ?? 'other','updated_at'=>now()]);
            if ($household) {
                Crm::table('memberships')->where('id', $id)->update(['relationship'=>$household->relationship, 'starts_at'=>$household->invitation_expires_at || $role !== 'resident' ? now() : $household->created_at, 'updated_at'=>now()]);
                Crm::table('household_members')->where('id', $household->id)->update(['linked_membership_id'=>$id, 'updated_at'=>now()]);
                Crm::table('invitations')->where('household_member_id',$household->id)->where('id','!=',$v->id)->whereNull('accepted_by')->whereNull('revoked_at')->update(['revoked_at'=>now(),'updated_at'=>now()]);
                $transferredCards = Crm::table('cards')->where('household_member_id',$household->id)->update(['membership_id'=>$id,'household_member_id'=>null,'updated_at'=>now()]);
                Crm::auditHousehold($r, 'household.linked', $household->id, $v->apartment_id, $household, ['membership_id'=>$id,'user_id'=>$uid,'inviter_id'=>$v->inviter_id,'cards_transferred'=>$transferredCards]);
            }
            Crm::table('invitations')->where('id', $v->id)->update(['accepted_by' => $uid, 'updated_at' => now()]);
            Crm::auditMembership($r, 'invitation.accepted', $id, $v->apartment_id, $uid, $before, ['invitation_id'=>$v->id,'inviter_id'=>$v->inviter_id,'inviter_name'=>DB::table('users')->where('id',$v->inviter_id)->value('name'),'inviter_role'=>$inviter->role] + ($approvedRecipient !== null ? ['source'=>'phone_owner_approval','approved_by'=>$this->uid($r)] : []));
            if ($approvedRecipient !== null) Crm::audit($r,'phone_request.approved','invitation',$v->id,['apartment_id'=>$v->apartment_id,'user_id'=>$uid,'household_member_id'=>$v->household_member_id,'membership_id'=>$id,'before'=>['status'=>'pending'],'after'=>['status'=>'accepted','role'=>$role]]);

            return $id;
        }, 3);

        return $this->ok(Crm::table('memberships')->find($id), 201);
    }

    public function cancelInvite(Request $r, int $apartment, int $invitation)
    {
        DB::transaction(function () use ($r, $apartment, $invitation) {
            Crm::apartment($apartment, true);
            $actor = Crm::member($apartment, $this->uid($r), true);
            $r->attributes->set('crm_actor_apartment_role', $actor->role);
            $q = Crm::table('invitations')->where('id', $invitation)->where('apartment_id', $apartment)->where('requires_owner_approval',false)->whereNull('accepted_by')->whereNull('revoked_at');
            if ($actor->role === 'tenant_representative') $q->where('inviter_id',$actor->user_id);
            $before = $q->first();
            abort_unless($before && $q->update(['revoked_at' => now(), 'updated_at' => now()]), 404);
            Crm::audit($r, 'invitation.revoked', 'invitation', $invitation, ['apartment_id'=>$apartment,'apartment_code'=>Crm::table('apartments')->where('id',$apartment)->value('code'),'inviter_id'=>$before->inviter_id,'user_id'=>$before->target_user_id,'before'=>['status'=>'pending'],'after'=>['status'=>'revoked']]);
        });

        return $this->ok(['id' => $invitation, 'status' => 'revoked']);
    }

    public function unlink(Request $r,int $apartment)
    {
        $d=$r->validate(['reason'=>'required|string|min:3|max:1000','confirmed'=>'required|accepted']);
        $history=DB::transaction(function()use($r,$apartment,$d){
            Crm::apartment($apartment,true);
            Crm::requireOperationalApartment($apartment);
            $actor=Crm::member($apartment,$this->uid($r));
            abort_if($actor->role==='owner',409,'apartment_owner_required');
            $r->attributes->set('crm_actor_apartment_role',$actor->role);
            return Checkout::membership($r,$apartment,$actor->id,false,trim($d['reason']),true);
        },3);
        return $this->ok(['history_id'=>$history,'status'=>'revoked','glpi_sync_status'=>'queued']);
    }

    public function remove(Request $r, int $apartment, int $membership)
    {
        $d = $r->validate(['reason'=>'nullable|string|max:1000']);
        $history = DB::transaction(function () use ($r, $apartment, $membership,$d) {
            Crm::apartment($apartment, true);
            $actor = Crm::member($apartment, $this->uid($r), true);
            $r->attributes->set('crm_actor_apartment_role', $actor->role);
            $row = Crm::table('memberships')->where('apartment_id',$apartment)->where('id',$membership)->first();
            abort_unless($row,404);
            abort_unless($this->mayManage($actor,$row),403);
            return Checkout::membership($r,$apartment,$membership,true,$d['reason'] ?? null);
        }, 3);

        return $this->ok(['id' => $membership, 'status' => 'revoked','history_id'=>$history]);
    }

    // A resident cannot enumerate or request verification for arbitrary apartments.
    // Existing active membership, or an owner-issued invitation bound to this
    // account (directly or via a uniquely verified Zalo phone), is required.
    private function verificationCandidates(int $uid): \Illuminate\Database\Query\Builder
    {
        $ownerIds = Crm::active(Crm::table('memberships'))->where('role','owner');
        $direct = Crm::table('invitations as i')->where('i.target_user_id',$uid)
            ->where('i.requires_owner_approval',false)->whereNull('i.accepted_by')->whereNull('i.revoked_at')->where('i.expires_at','>',now())
            ->whereExists((clone $ownerIds)->whereColumn('apartment_id','i.apartment_id')->whereColumn('user_id','i.inviter_id')->selectRaw('1'))
            ->where(fn ($q) => $q->whereNull('i.household_member_id')->orWhereExists(Crm::table('household_members as h')->where('h.status','active')->whereColumn('h.id','i.household_member_id')->whereColumn('h.apartment_id','i.apartment_id')->selectRaw('1')));
        $phone = $this->phoneOffers($uid)->whereExists((clone $ownerIds)->whereColumn('apartment_id','h.apartment_id')->whereColumn('user_id','h.added_by')->selectRaw('1'));
        // Pre-assigned memberships may request activation even though they cannot manage the apartment yet.
        return Crm::table('apartments')->whereNull('archived_at')->where(fn ($q) => $q
            ->whereIn('id',Crm::active(Crm::table('memberships'))->where('user_id',$uid)->select('apartment_id'))
            ->orWhereIn('id',$direct->select('i.apartment_id'))
            ->orWhereIn('id',$phone->select('h.apartment_id')));
    }

    public function verificationApartments(Request $r)
    {
        $uid = $this->uid($r);
        $filters = $r->validate(['apartment_id'=>'nullable|integer|min:1']);
        $apartments = $this->verificationCandidates($uid)->when(isset($filters['apartment_id']),fn ($q) => $q->where('id',$filters['apartment_id']))->orderBy('code')->get(['id','code','is_active']);
        $assigned=Crm::active(Crm::table('memberships'))->where('user_id',$uid)->whereIn('role',Crm::MANAGERS)->whereIn('apartment_id',$apartments->pluck('id'))->pluck('role','apartment_id');
        $open = Crm::table('verifications')->where('user_id',$uid)->whereIn('apartment_id',$apartments->pluck('id'))
            ->where(fn ($q) => $q->where('status','pending')->orWhere(fn ($q) => $q->where('status','approved')->where('link_status','blocked')))
            ->get(['id','apartment_id','status','link_status'])->groupBy('apartment_id');
        return $this->ok($apartments->map(function ($a) use ($open,$assigned) {
            $rows = $open->get($a->id,collect());
            $a->assigned_role=$assigned->get($a->id);
            $a->is_active = (bool)$a->is_active;
            $a->verification_state = $rows->contains('link_status','blocked') ? 'link_blocked' : ($rows->isNotEmpty() ? 'pending' : 'available');
            return $a;
        }));
    }

    public function verify(Request $r)
    {
        $d = $r->validate(['apartment_id'=>'required_without:apartment_code|prohibits:apartment_code|integer|min:1', 'apartment_code' => 'required_without:apartment_id|prohibits:apartment_id|string|max:64', 'role' => 'sometimes|required|in:'.implode(',', Crm::MANAGERS), 'valid_until' => 'nullable|prohibited_if:role,owner|date|after:now', 'note' => 'nullable|string|max:1000'], [
            'valid_until.date'=>'Ngày và giờ hết hạn đại diện không hợp lệ.',
            'valid_until.after'=>'Hạn đại diện phải sau thời điểm hiện tại. Vui lòng chọn lại ngày và giờ.',
            'valid_until.prohibited_if'=>'Chủ hộ không cần nhập hạn đại diện.',
        ]);
        $uid = $this->uid($r);
        $candidates = $this->verificationCandidates($uid);
        if (isset($d['apartment_id'])) {
            $apt = $candidates->where('id',$d['apartment_id'])->first(['id','code']);
        } else {
            // Legacy builds are restricted to the same authorized list.
            $code = trim($d['apartment_code']);
            $matches = $candidates->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])->limit(2)->get(['id','code']);
            abort_if($matches->count() > 1,409,'apartment_code_ambiguous');
            $apt = $matches->first();
        }
        abort_unless($apt, 403, 'apartment_verification_not_allowed');
        $id = DB::transaction(function () use ($r, $d, $uid, $apt) {
            Crm::apartment($apt->id, true);
            abort_unless(Crm::systemActive(true),403,'minicrm_inactive');
            abort_unless($this->verificationCandidates($uid)->where('id',$apt->id)->exists(),403,'apartment_verification_not_allowed');
            // New builds send no selectable role. Resolve the existing administrator-assigned role here.
            // Older requests naming a role remain requests for BQL approval, never a role grant.
            if (!isset($d['role'])) {
                $assigned=Crm::active(Crm::table('memberships'))->where('user_id',$uid)->where('apartment_id',$apt->id)->whereIn('role',Crm::MANAGERS)->lockForUpdate()->first(['role','valid_until']);
                abort_unless($assigned,403,'verification_role_unassigned');
                $d['role']=$assigned->role;
                $d['valid_until']=$assigned->role==='owner' ? null : $assigned->valid_until;
            }
            $previous = Crm::table('verifications')->where('apartment_id', $apt->id)->where('user_id', $uid);
            abort_if((clone $previous)->where('status','approved')->where('link_status','blocked')->exists(),409,'verification_link_blocked');
            abort_if((clone $previous)->where('status','pending')->exists(),409,'verification_pending');
            $id = Crm::table('verifications')->insertGetId(['apartment_id' => $apt->id, 'user_id' => $uid, 'role' => $d['role'], 'valid_until' => isset($d['valid_until']) ? Carbon::parse($d['valid_until'])->utc()->toDateTimeString() : null, 'note' => $d['note'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            Crm::audit($r, 'verification.requested', 'verification', $id, ['user_id'=>$uid,'user_name'=>$r->attributes->get('crm_actor_name'),'apartment_id'=>$apt->id,'apartment_code'=>$apt->code,'before'=>null,'after'=>['status'=>'pending','role'=>$d['role']],'requested_at'=>Crm::table('verifications')->where('id',$id)->value('created_at'),'valid_until'=>$d['valid_until'] ?? null,'note'=>$d['note'] ?? null]);

            return $id;
        }, 3);

        // The verification and its durable service-request row are already committed.
        // Attempt this request immediately; scheduler/reconciliation remain the fallback.
        if (ServiceRequests::enabled()) {
            try {
                ServiceRequests::sync('verification:'.$id);
            } catch (\Throwable $error) {
                report($error);
            }
        }

        return $this->ok(Crm::verificationRows()->where('minicrm_verifications.id',$id)->first(), 201);
    }

    public function verifications(Request $r)
    {
        $filters = $r->validate(['apartment_id'=>'nullable|integer|min:1']);
        return Crm::verificationRows()->where('minicrm_verifications.user_id', $this->uid($r))
            ->when(isset($filters['apartment_id']),fn ($q) => $q->where('minicrm_verifications.apartment_id',$filters['apartment_id']))
            ->orderByDesc('minicrm_verifications.id')->paginate(25);
    }

    public function cards(Request $r)
    {
        $user = $this->uid($r);
        $roles = Crm::operationalMemberships()->where('user_id',$user)->pluck('role','apartment_id');
        $managed = $roles->filter(fn ($role) => in_array($role, Crm::MANAGERS, true))->keys();
        return Crm::cardRows()->where('apartment.is_active', true)
            ->where(fn ($q) => $q->where(fn ($own) => $own->where('membership.user_id',$user)->where('membership.status','!=','revoked'))
                ->orWhere(fn ($all) => $all->whereIn('apartment.id',$managed)->where(fn ($holders) => $holders
                    ->whereIn('minicrm_cards.membership_id',Crm::active(Crm::table('memberships'))->whereIn('apartment_id',$managed)->select('id'))
                    ->orWhere('household.status','active'))))
            ->orderByDesc('minicrm_cards.id')->paginate(25)->through(fn ($card) => $this->visibleCard($card,$user,$roles->get($card->apartment_id)));
    }

    public function requestCard(Request $r, int $apartment, bool $staff = false)
    {
        $d = $r->validate(['membership_id' => 'nullable|required_without:household_member_id|prohibits:household_member_id|integer', 'household_member_id'=>'nullable|required_without:membership_id|prohibits:membership_id|integer', 'type' => 'required|in:'.implode(',', Crm::CARD_TYPES), 'plate' => 'nullable|required_unless:type,resident|required_if:motorcycle_integrated,1,true|string|max:32', 'brand' => 'nullable|string|max:100', 'model' => 'nullable|string|max:100', 'color' => 'nullable|string|max:64', 'parking_position' => 'nullable|string|max:64','parking_space_id'=>'nullable|integer|min:1','motorcycle_integrated'=>'sometimes|boolean','motorcycle_type'=>'nullable|string|max:100','replaces_card_id'=>'nullable|integer|min:1']);
        $id = DB::transaction(function () use ($r, $apartment, $d, $staff) {
            $a = Crm::apartment($apartment, true);
            if (! $staff) Crm::requireOperationalApartment($apartment);
            $m = isset($d['membership_id']) ? Crm::active(Crm::table('memberships'))->where('apartment_id', $apartment)->where('id', $d['membership_id'])->first() : null;
            $h = isset($d['household_member_id']) ? Crm::householdMembers($apartment)->where('id',$d['household_member_id'])->first() : null;
            abort_unless($m || $h, 404);
            abort_if($h?->invitation_expires_at,409,'invitation_pending');
            if (! $staff) {
                $actor = Crm::member($apartment, $this->uid($r));
                abort_if($m && $actor->role === 'tenant_representative' && in_array($m->role,['owner','co_owner'],true),403);
                abort_unless(($m && $actor->id === $m->id) || in_array($actor->role, Crm::MANAGERS, true), 403);
            }
            if(!empty($d['replaces_card_id'])){
                $old=Crm::table('cards')->where('id',$d['replaces_card_id'])->where('membership_id',$m?->id)->where('household_member_id',$h?->id)->lockForUpdate()->first();
                abort_unless($old,404);
                abort_unless($old->status==='lost'&&($old->type==='motorcycle'?'resident':$old->type)===$d['type'],409,'card_replacement_invalid');
                abort_if(Crm::table('cards')->where('replaces_card_id',$old->id)->where(fn($q)=>$q->where('status','pending')->orWhereNotNull('issued_at'))->exists(),409,'card_replacement_exists');
            }
            $integrated = $d['type']==='resident' && (bool)($d['motorcycle_integrated'] ?? false);
            if ($integrated || $d['type']==='motorcycle') {
                abort_unless(filled($d['motorcycle_type'] ?? null) && filled($d['plate'] ?? null),422,'motorcycle_details_required');
            }
            $d['motorcycle_integrated']=$integrated;
            if (!$integrated && $d['type']!=='motorcycle') unset($d['motorcycle_type']);
            if ($d['type']==='resident' && !$integrated) {
                foreach (['plate','brand','model','color'] as $key) unset($d[$key]);
            }
            $space=CardPolicy::assertCapacity($a,$d['type'],isset($d['parking_space_id'])?(int)$d['parking_space_id']:null);
            unset($d['parking_position'],$d['parking_space_id']);
            if ($space) {
                $d['parking_space_id']=$space->id;
                $d['parking_position']=$space->code;
            }
            $id = Crm::table('cards')->insertGetId($d + ['created_at' => now(), 'updated_at' => now()]);
            Crm::audit($r, 'card.requested', 'card', $id, ['apartment_id'=>$apartment,'user_id'=>$m->user_id ?? null,'household_member_id'=>$h->id ?? null,'member_name'=>$h->name ?? ($m ? DB::table('users')->where('id',$m->user_id)->value('name') : null),'type'=>$d['type'],'replaces_card_id'=>$d['replaces_card_id']??null]);

            return $id;
        }, 3);

        if (ServiceRequests::enabled() && Crm::table('service_requests')->where('reference','card:'.$id)->exists()) {
            try { ServiceRequests::sync('card:'.$id); } catch (\Throwable $error) { report($error); }
        }
        return $this->ok(($staff?Crm::cardView(Crm::cardRows()->where('minicrm_cards.id',$id)->first()):Crm::residentCardView(Crm::cardRows()->where('minicrm_cards.id',$id)->first())), 201);
    }

    public function reportLost(Request $r, int $card)
    {
        DB::transaction(function () use ($r, $card) {
            $c = Crm::table('cards')->find($card);
            abort_unless($c, 404);
            $m = $c->membership_id ? Crm::table('memberships')->find($c->membership_id) : null;
            $h = $c->household_member_id ? Crm::table('household_members')->find($c->household_member_id) : null;
            abort_unless($m || $h,404);
            $apartment = $m->apartment_id ?? $h->apartment_id;
            Crm::apartment($apartment, true);
            $c = Crm::table('cards')->where('id',$card)->lockForUpdate()->first();
            abort_unless($c,404);
            $m = $c->membership_id ? Crm::table('memberships')->where('id',$c->membership_id)->lockForUpdate()->first() : null;
            $h = $c->household_member_id ? Crm::table('household_members')->where('id',$c->household_member_id)->lockForUpdate()->first() : null;
            $actor = Crm::member($apartment, $this->uid($r));
            abort_unless(($m && $m->user_id === $this->uid($r)) || ($h && $h->status==='active' && in_array($actor->role,Crm::MANAGERS,true)),403);
            abort_unless(Crm::table('cards')->where('id', $card)->whereIn('status', ['active', 'locked'])->update(['status' => 'lost', 'updated_at' => now()]), 409);
            Crm::table('card_faces')->where('card_id',$card)->delete();
            ServiceRequests::record($r,'card_lost:'.$card,'card_lost',$apartment,[
                'card_id'=>$card,'type'=>$c->type,'code'=>$c->code,'user_id'=>$m->user_id ?? null,
                'membership_id'=>$m->id ?? null,'household_member_id'=>$h->id ?? null,
                'apartment_code'=>Crm::table('apartments')->where('id',$apartment)->value('code'),
                'note'=>'Báo mất thẻ '.($c->code ?? ''),
            ]);
            Crm::audit($r, 'card.lost', 'card', $card, [
                'apartment_id'=>$apartment,
                'apartment_code'=>Crm::table('apartments')->where('id',$apartment)->value('code'),
                'user_id'=>$m->user_id ?? null, 'household_member_id'=>$h->id ?? null,
                'member_name'=>$h->name ?? ($m ? DB::table('users')->where('id',$m->user_id)->value('name') : null),
                'actor_apartment_role'=>$actor->role,
                'before'=>['status'=>$c->status], 'after'=>['status'=>'lost'],
            ]);
        });

        if (ServiceRequests::enabled()) {
            try { ServiceRequests::sync('card_lost:'.$card); } catch (\Throwable $error) { report($error); }
        }
        return $this->ok(Crm::table('cards')->find($card));
    }

    public function voting(Request $r)
    {
        $uid = $this->uid($r);
        $members = Crm::operationalMemberships()->where('user_id', $uid);
        $eligible = (clone $members)->whereIn('role', Crm::ROLES)->exists();
        return Crm::table('voting_sessions')->where('opens_at', '<=', now())
            ->where(fn ($q) => $q->whereNotNull('type')->orWhereNull('closes_at')->orWhere('closes_at', '>', now()))
            ->when(! $eligible, fn ($q) => $q->where('vote_unit','user')->whereNotNull('type'))
            ->orderByDesc('id')->paginate(25)->through(fn ($v) => Voting::residentView($v, $uid));
    }

    public function castVote(Request $r, int $session)
    {
        $d = $r->validate(['option_id' => 'required|integer|min:1', 'apartment_id' => 'nullable|integer|min:1']);
        $uid = $this->uid($r);
        DB::transaction(function () use ($session, $uid, $d) {
            $v = Crm::table('voting_sessions')->where('id', $session)->lockForUpdate()->first();
            abort_unless($v, 404);
            abort_unless($v->type && Voting::open($v), 409, 'voting_not_open');
            $apartmentVote = $v->vote_unit === 'apartment';
            if ($apartmentVote) {
                abort_unless(isset($d['apartment_id']), 422, 'voting_apartment_required');
                Crm::requireOperationalApartment($d['apartment_id']);
                abort_unless(Crm::active(Crm::table('memberships'))->where('apartment_id', $d['apartment_id'])->where('user_id', $uid)->whereIn('role', Crm::MANAGERS)->sharedLock()->first(), 403);
                $voter = $d['apartment_id'];
            } else {
                abort_if(isset($d['apartment_id']), 422, 'voting_user_unit');
                // The resident middleware verifies a real Zalo token and locks global activation.
                abort_unless(Crm::systemActive(true),403,'minicrm_inactive');
                $voter = $uid;
            }
            abort_unless(Crm::table('voting_options')->where('session_id', $session)->where('id', $d['option_id'])->exists(), 422, 'voting_option_invalid');
            abort_if(Voting::participants($session)->where('voter_id', $voter)->exists(), 409, 'voting_already_cast');
            Crm::table('voting_participations')->insert(['session_id' => $session, 'voter_id' => $voter]);
            Crm::table('voting_ballots')->insert(['id' => (string) Str::uuid(), 'session_id' => $session, 'option_id' => $d['option_id']]);
            // No per-voter choice or timestamp is written to the audit log.
        }, 3);
        return $this->ok(['submitted' => true], 201);
    }
}
