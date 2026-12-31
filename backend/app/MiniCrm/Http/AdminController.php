<?php

namespace App\MiniCrm\Http;

use App\MiniCrm\Services\AdminUserDirectory;
use App\MiniCrm\Services\Crm;
use App\MiniCrm\Services\CardPolicy;
use App\MiniCrm\Services\Checkout;
use App\MiniCrm\Services\Voting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AdminController
{
    public function __construct(private readonly AdminUserDirectory $directory) {}

    private function page(Request $r, $q)
    {
        return $q->paginate(min(100, max(1, (int) $r->query('per_page', 25))));
    }

    private function ok($data, int $status = 200)
    {
        return response()->json(['data' => $data], $status);
    }

    public function me(Request $r)
    {
        return $this->ok(['actor' => $r->attributes->get('crm_actor'), 'roles' => $r->attributes->get('crm_roles'), 'system_active' => Crm::systemActive()]);
    }

    public function setActivation(Request $r)
    {
        Crm::allow($r);
        $d = $r->validate(['is_active' => 'required|boolean']);
        DB::transaction(function () use ($r, $d) {
            Crm::table('settings')->where('id', 1)->lockForUpdate()->first();
            Crm::table('settings')->where('id', 1)->update(['is_active' => (bool) $d['is_active'], 'updated_at' => now()]);
            Crm::audit($r, 'system.activation', 'settings', 1, ['is_active' => (bool) $d['is_active']]);
        });
        return $this->ok(['system_active' => Crm::systemActive()]);
    }

    public function setApartmentActivation(Request $r, int $apartment)
    {
        Crm::allow($r);
        $d = $r->validate(['is_active' => 'required|boolean']);
        DB::transaction(function () use ($r, $apartment, $d) {
            $a=Crm::apartment($apartment, true);
            abort_if($a->archived_at,409,'apartment_archived');
            if ($d['is_active']) Crm::requireApartmentManagement($apartment);
            Crm::table('apartments')->where('id', $apartment)->update(['is_active' => (bool) $d['is_active'], 'updated_at' => now()]);
            Crm::audit($r, 'apartment.activation', 'apartment', $apartment, ['is_active' => (bool) $d['is_active']]);
        });
        return $this->ok(Crm::apartment($apartment));
    }

    public function setApartmentManagement(Request $r, int $apartment)
    {
        Crm::allow($r); // Same Super Admin authority as activation.
        $d=$r->validate(['bqt_managed'=>'required|boolean','is_shophouse'=>'required|boolean']);
        $flags=['bqt_managed'=>(bool)$d['bqt_managed'],'is_shophouse'=>(bool)$d['is_shophouse']];
        DB::transaction(function () use ($r,$apartment,$flags) {
            $a=Crm::apartment($apartment,true);
            $owners=Crm::owners($apartment)->get();
            abort_if($flags['bqt_managed'] && $owners->isNotEmpty(),409,'apartment_owner_exists');
            $next=(object)array_replace((array)$a,$flags);
            // Do not leave an active apartment with neither an owner nor an approved exception.
            abort_if($a->is_active && !Crm::managementReady($next,$owners),409,'apartment_owner_required');
            Crm::table('apartments')->where('id',$apartment)->update($flags+['updated_at'=>now()]);
            Crm::audit($r,'apartment.management_updated','apartment',$apartment,['apartment_id'=>$apartment,'before'=>['bqt_managed'=>(bool)$a->bqt_managed,'is_shophouse'=>(bool)$a->is_shophouse],'after'=>$flags]);
        },3);
        return $this->ok(Crm::apartment($apartment));
    }

    public function dashboard(Request $r)
    {
        Crm::allow($r, 'bql', 'bqt');

        return $this->ok(['system_active' => Crm::systemActive(), 'users' => $this->directory->activeUsers()->count(), 'apartments' => Crm::table('apartments')->count(), 'active_memberships' => Crm::active(Crm::table('memberships'))->count(), 'effective_memberships' => Crm::operationalMemberships()->count(), 'pending_verifications' => Crm::table('verifications')->where('status', 'pending')->count(), 'pending_cards' => Crm::table('cards')->where('status', 'pending')->count()]);
    }

    public function users(Request $r)
    {
        Crm::allow($r, 'bql', 'bqt');
        $q = $this->directory->activeUsers()->select('id', 'name', 'email_verified_at')->orderBy('id');
        if ($s = $r->query('search')) {
            $q->where('name', 'like', '%'.substr((string) $s, 0, 100).'%');
        }
        if ($role = $r->query('role')) {
            $active = Crm::active(Crm::table('memberships'))->select('user_id');
            if ($role === 'visitor') {
                $q->whereNotIn('id', $active);
            } else {
                abort_unless(in_array($role, Crm::ROLES, true), 422);
                $q->whereIn('id', $active->where('role', $role));
            }
        }
        if ($a = $r->query('apartment_id')) {
            $q->whereIn('id', Crm::active(Crm::table('memberships'))->where('apartment_id', $a)->select('user_id'));
        }
        if ($g = $r->query('group_id')) {
            $q->whereIn('id', Crm::table('group_users')->where('group_id', $g)->select('user_id'));
        }
        $page = $this->page($r, $q);
        $members = Crm::active(Crm::table('memberships'))->whereIn('user_id', $page->pluck('id'))->get()->groupBy('user_id');
        $avatars = $this->directory->avatars($page->pluck('id')->all());
        $page->through(function ($u) use ($members, $avatars) {
            $links = $members->get($u->id, collect());

            return ['id' => $u->id, 'name' => $u->name, 'avatar_url' => $avatars[$u->id] ?? null, 'tags' => $links->pluck('role')->unique()->values()->all() ?: ['visitor'], 'apartment_count' => $links->count()];
        });

        return $page;
    }

    public function user(Request $r, int $user)
    {
        Crm::allow($r, 'bql', 'bqt');
        $u = User::findOrFail($user);
        $links = Crm::table('memberships')->where('user_id', $user)->where('status','!=','revoked')->get();
        $active = Crm::active(Crm::table('memberships'))->where('user_id', $user)->get();
        $apts = Crm::table('apartments')->whereIn('id', $links->pluck('apartment_id'))->get()->keyBy('id');
        $systemActive = Crm::systemActive();

        return $this->ok(['id' => $u->id, 'name' => $u->name, 'avatar_url' => $this->directory->avatars([$u->id])[$u->id] ?? null, 'tags' => $active->pluck('role')->unique()->values()->all() ?: ['visitor'],
            'apartments' => $links->map(fn ($m) => ['membership' => $m, 'apartment' => $apts->get($m->apartment_id), 'record_active' => $active->contains('id', $m->id), 'effective' => $systemActive && (bool) $apts->get($m->apartment_id)?->is_active && $active->contains('id', $m->id)]),
            'groups' => Crm::table('groups')->whereIn('id', Crm::table('group_users')->where('user_id', $user)->select('group_id'))->get(),
            'staff_roles' => Crm::table('staff')->where('user_id', $user)->pluck('role'),
            'identities' => $u->externalIdentities()->select('provider', 'app_scope', 'phone_verified_at')->get(),
            'service_accounts' => $u->serviceAccountLinks()->select('service', 'remote_username', 'verified_at')->get(),
            'cards' => array_intersect(['super_admin', 'bql'], $r->attributes->get('crm_roles')) ? Crm::cardRows()->whereIn('membership_id', $links->pluck('id'))->get()->map([Crm::class, 'cardView']) : []]);
    }

    public function apartments(Request $r)
    {
        Crm::allow($r, 'bql', 'bqt');
        $q = Crm::table('apartments')->orderBy('code');
        $r->boolean('archived')?$q->whereNotNull('archived_at'):$q->whereNull('archived_at');
        if($r->boolean('bedrooms_defaulted'))$q->where(fn($q)=>$q->where('bedrooms_defaulted',true)->orWhere('building_defaulted',true)->orWhere('floor_defaulted',true));
        if ($s = $r->query('search')) {
            $q->where('code', 'like', '%'.substr((string) $s, 0, 100).'%');
        }
        $p = $this->page($r, $q);
        $counts = Crm::residing(Crm::active(Crm::table('memberships')))->whereIn('apartment_id', $p->pluck('id'))->selectRaw('apartment_id, count(*) as total')->groupBy('apartment_id')->pluck('total', 'apartment_id');
        $localCounts = Crm::table('household_members')->where('status','active')->whereIn('apartment_id', $p->pluck('id'))->selectRaw('apartment_id, count(*) as total')->groupBy('apartment_id')->pluck('total','apartment_id');
        $nonResidentOwners = Crm::nonResidentOwners()->whereIn('apartment_id', $p->pluck('id'))->selectRaw('apartment_id, count(*) as total')->groupBy('apartment_id')->pluck('total', 'apartment_id');

        $glpi = Crm::table('glpi_apartment_snapshots')->whereIn('apartment_id',$p->pluck('id'))->where('entity_id',(int)config('minicrm.glpi_entity_id'))->get()->keyBy('apartment_id');
        return $p->through(fn ($a) => array_replace((array) $a, ['is_active' => (bool) $a->is_active, 'bqt_managed'=>(bool)$a->bqt_managed,'is_shophouse'=>(bool)$a->is_shophouse, 'glpi_bedrooms_label'=>isset($glpi[$a->id])?(json_decode($glpi[$a->id]->fields,true)['so_phong_ngu']??null):null, 'glpi_asset_id' => isset($glpi[$a->id]) && $glpi[$a->id]->code===$a->code && $glpi[$a->id]->building===$a->building && $glpi[$a->id]->remote_code===\App\MiniCrm\Services\GlpiAssetSchema::apartmentCode($a) ? (int)$glpi[$a->id]->glpi_asset_id : null] + Crm::capacityStats($a, (int) ($counts[$a->id] ?? 0) + (int) ($localCounts[$a->id] ?? 0), (int) ($nonResidentOwners[$a->id] ?? 0))));
    }

    public function apartmentOptions(Request $r)
    {
        Crm::allow($r, 'bql', 'bqt');
        return $this->ok(Crm::table('apartments')->whereNull('archived_at')->orderBy('code')->get(['id', 'code']));
    }

    public function apartment(Request $r, int $apartment)
    {
        Crm::allow($r, 'bql', 'bqt');
        $a = Crm::apartment($apartment);
        $members = Crm::table('memberships')->where('apartment_id', $apartment)->where('status','!=','revoked')->get();
        $names = User::whereIn('id', $members->pluck('user_id'))->pluck('name', 'id');
        $active = Crm::active(Crm::table('memberships'))->where('apartment_id', $apartment)->pluck('id');
        $operational = Crm::systemActive() && (bool) $a->is_active;

        $household = Crm::householdMembers($apartment)->orderBy('id')->get()->map([Crm::class,'householdView']);
        $owners=Crm::owners($apartment)->get();
        return $this->ok((array) $a + Crm::capacityStats($a, Crm::occupancy($apartment), Crm::nonResidentOwners()->where('apartment_id', $apartment)->count()) + ['role_slots' => Crm::roleSlots($apartment), 'owner_count' => $owners->count(), 'owner_ready' => Crm::ownerReady($owners),'management_ready'=>Crm::managementReady($a,$owners), 'household_members' => $household,'card_quota'=>CardPolicy::counts($apartment),'parking_spaces'=>CardPolicy::parking($apartment),
            'members' => $members->map(fn ($m) => (array) $m + ['name' => $names[$m->user_id], 'record_active' => $active->contains($m->id), 'effective' => $operational && $active->contains($m->id)]),
            'cards' => array_intersect(['super_admin', 'bql'], $r->attributes->get('crm_roles')) ? Crm::cardRows()->where('apartment.id',$apartment)->where(fn ($q) => $q->whereIn('minicrm_cards.membership_id',$members->pluck('id'))->orWhere('household.status','active'))->get()->map([Crm::class, 'cardView']) : []]);
    }

    public function saveApartment(Request $r, ?int $apartment = null)
    {
        Crm::allow($r, 'bql');
        $d = $r->validate(['code' => ['required', 'string', 'max:64', Rule::unique('minicrm_apartments')->ignore($apartment)], 'building' => 'required|string|max:64', 'floor' => 'required|string|max:32', 'bedrooms' => 'required|integer|in:2,3','confirm_bedrooms'=>'sometimes|boolean','confirm_location'=>'sometimes|boolean']);
        $confirm=(bool)($d['confirm_bedrooms']??false);$confirmLocation=(bool)($d['confirm_location']??false);unset($d['confirm_bedrooms'],$d['confirm_location']);
        $id = DB::transaction(function () use ($r, $d, $apartment,$confirm,$confirmLocation) {
            if ($apartment) {
                $a=Crm::apartment($apartment, true);
                abort_if($a->archived_at,409,'apartment_archived');
                abort_if(Crm::occupancy($apartment) > ($d['bedrooms'] == 2 ? 7 : 10), 409, 'apartment_capacity_reached');
                abort_if(CardPolicy::counts($apartment)['used'] > ($d['bedrooms']==2?4:7),409,'glpi_asset_capacity_conflict');
                $locationFlags=[];
                foreach(['building','floor'] as $key){
                    $flag=$key.'_defaulted';
                    $unknown=trim($d[$key])===\App\MiniCrm\Services\GlpiSlots::UNKNOWN_LOCATION;
                    $locationFlags[$flag]=$unknown||($a->$flag&&!$confirmLocation&&strcasecmp((string)$a->$key,(string)$d[$key])===0);
                }
                Crm::table('apartments')->where('id', $apartment)->update($d + $locationFlags + ['bedrooms_defaulted'=>$a->bedrooms_defaulted&&!$confirm&&(int)$d['bedrooms']===(int)$a->bedrooms,'updated_at' => now()]);
                $id = $apartment;
            } else {
                $id = Crm::table('apartments')->insertGetId($d + ['created_at' => now(), 'updated_at' => now()]);
            }
            Crm::audit($r, 'apartment.saved', 'apartment', $id);

            return $id;
        });

        return $this->ok(Crm::apartment($id), $apartment ? 200 : 201);
    }

    /** Explicit test apartments only; keep all references/history, never delete the GLPI asset. */
    public function archiveDevApartment(Request $r,int $apartment)
    {
        Crm::allow($r);
        $d=$r->validate(['archived'=>'required|boolean']);
        DB::transaction(function()use($r,$apartment,$d){
            $a=Crm::table('apartments')->where('id',$apartment)->lockForUpdate()->first();
            abort_unless($a,404);
            abort_unless(in_array(strtolower($a->code),['a6dev-1501','a6dev-1502','a6dev-1503','s2-0-28-dev'],true),409,'apartment_not_dev');
            if((bool)$a->archived_at===(bool)$d['archived'])return;
            Crm::table('apartments')->where('id',$apartment)->update(['archived_at'=>$d['archived']?now():null,'is_active'=>false,'updated_at'=>now()]);
            Crm::audit($r,$d['archived']?'apartment.dev_archived':'apartment.dev_restored','apartment',$apartment,['code'=>$a->code]);
        });
        return $this->ok(Crm::apartment($apartment));
    }

    public function assign(Request $r, int $apartment)
    {
        Crm::allow($r, 'bql');
        $d = $r->validate(['user_id' => 'required|integer|exists:users,id', 'role' => 'required|in:'.implode(',', Crm::ROLES), 'is_residing' => 'sometimes|boolean', 'relationship' => 'nullable|in:'.implode(',', Crm::RELATIONSHIPS), 'starts_at' => 'nullable|date|before_or_equal:now', 'valid_until' => 'nullable|required_if:role,tenant_representative|date']);
        $id = DB::transaction(function () use ($r, $d, $apartment) {
            Crm::apartment($apartment, true);
            $before = Crm::membershipSnapshot($apartment, $d['user_id']);
            $id = Crm::assign($apartment, $d['user_id'], $d['role'], isset($d['valid_until']) ? Carbon::parse($d['valid_until'])->utc()->toDateTimeString() : null, isset($d['starts_at']) ? Carbon::parse($d['starts_at'])->utc()->toDateTimeString() : null, isset($d['is_residing']) ? (bool) $d['is_residing'] : null);
            if (array_key_exists('relationship',$d)) Crm::table('memberships')->where('id',$id)->update(['relationship'=>$d['relationship']]);
            Crm::auditMembership($r, 'membership.assigned', $id, $apartment, $d['user_id'], $before);
            Crm::clearTemporaryManagementIfOwned($r,$apartment);

            return $id;
        }, 3);

        $membership = Crm::table('memberships')->find($id);
        $membership->effective = Crm::operationalMemberships()->where('id', $id)->exists();
        return $this->ok($membership);
    }

    public function revoke(Request $r, int $apartment, int $membership)
    {
        Crm::allow($r, 'bql');
        $d = $r->validate(['reason'=>'nullable|string|max:1000']);
        $history = DB::transaction(fn () => Checkout::membership($r,$apartment,$membership,false,$d['reason'] ?? null),3);
        return $this->ok(['id' => $membership, 'status' => 'revoked','history_id'=>$history]);
    }

    public function apartmentHistory(Request $r, int $apartment)
    {
        Crm::allow($r,'bql');
        Crm::apartment($apartment);
        return $this->checkoutHistory($r, Crm::table('checkout_history')->where('apartment_id',$apartment));
    }

    public function userHistory(Request $r, int $user)
    {
        Crm::allow($r,'bql');
        return $this->checkoutHistory($r, Crm::table('checkout_history')->where('user_id',$user));
    }

    private function checkoutHistory(Request $r, $q)
    {
        if ($term = $r->query('search')) {
            $term = '%'.substr((string) $term,0,100).'%';
            $q->where(fn ($q) => $q->where('member_name','like',$term)->orWhere('apartment_code','like',$term)->orWhere('cards','like',$term));
        }
        return $this->page($r,$q->orderByDesc('checked_out_at')->orderByDesc('id'))->through([Checkout::class,'view']);
    }

    public function updateMembership(Request $r, int $apartment, int $membership)
    {
        Crm::allow($r, 'bql');
        $d = $r->validate(['role' => 'required|in:'.implode(',', Crm::ROLES), 'is_residing' => 'sometimes|boolean', 'relationship' => 'nullable|in:'.implode(',', Crm::RELATIONSHIPS), 'starts_at' => 'nullable|date|before_or_equal:now', 'valid_until' => 'present|nullable|required_if:role,tenant_representative|date', 'replacement_owner_user_id'=>'nullable|integer|exists:users,id', 'replacement_owner_is_residing'=>'required_with:replacement_owner_user_id|boolean']);
        $id = DB::transaction(function () use ($r, $d, $apartment, $membership) {
            $a = Crm::apartment($apartment, true);
            $old = Crm::table('memberships')->where('apartment_id', $apartment)->where('id', $membership)->first();
            abort_unless($old, 404);
            abort_unless($old->status === 'active', 409, 'membership_revoked');
            $before = Crm::membershipSnapshot($apartment, $old->user_id);
            $replacement = $d['replacement_owner_user_id'] ?? null;
            $isOwnerChange = $old->role === 'owner' && $d['role'] !== 'owner';
            abort_if($replacement !== null && ! $isOwnerChange, 422, 'owner_transfer_invalid');
            abort_if($replacement && (int) $replacement === (int) $old->user_id, 422, 'owner_transfer_invalid');
            // During a transfer, defer capacity and last-owner checks until BOTH changes are made under the apartment lock.
            $id = Crm::assign($apartment, $old->user_id, $d['role'], isset($d['valid_until']) ? Carbon::parse($d['valid_until'])->utc()->toDateTimeString() : null, isset($d['starts_at']) ? Carbon::parse($d['starts_at'])->utc()->toDateTimeString() : ($old->starts_at ?? $old->created_at), isset($d['is_residing']) ? (bool) $d['is_residing'] : null, $replacement !== null);
            if (array_key_exists('relationship',$d)) Crm::table('memberships')->where('id',$id)->update(['relationship'=>$d['relationship']]);
            if ($replacement !== null) {
                $replacementBefore = Crm::membershipSnapshot($apartment, (int) $replacement);
                $newId = Crm::assign($apartment, (int) $replacement, 'owner', null, null, (bool) $d['replacement_owner_is_residing'], true);
                Crm::table('memberships')->where('id', $newId)->update(['relationship'=>'self', 'updated_at'=>now()]);
                Crm::requirePrimaryOwner($apartment);
                if (empty($d['valid_until']) || now()->lt(Carbon::parse($d['valid_until']))) Crm::requireUniqueRoleSlot($apartment,$d['role'],$old->user_id);
                abort_if(Crm::occupancy($apartment) > Crm::limit($a), 409, 'apartment_capacity_reached');
                Crm::auditMembership($r, 'membership.updated', $newId, $apartment, (int) $replacement, $replacementBefore, ['source'=>'owner_transfer','previous_owner_user_id'=>$old->user_id]);
                Crm::audit($r, 'apartment.owner_transferred', 'apartment', $apartment, ['apartment_id'=>$apartment,'apartment_code'=>$a->code,'previous_membership_id'=>$id,'new_membership_id'=>$newId,'previous_owner_user_id'=>$old->user_id,'new_owner_user_id'=>(int) $replacement,'new_owner_is_residing'=>(bool) $d['replacement_owner_is_residing']]);
            }
            Crm::auditMembership($r, 'membership.updated', $id, $apartment, $old->user_id, $before, $replacement ? ['source'=>'owner_transfer','new_owner_user_id'=>(int) $replacement] : []);
            Crm::clearTemporaryManagementIfOwned($r,$apartment);
            return $id;
        }, 3);
        $row = Crm::table('memberships')->find($id);
        $row->effective = Crm::operationalMemberships()->where('id', $id)->exists();
        return $this->ok($row);
    }

    public function saveHouseholdMember(Request $r, int $apartment, ?int $household = null)
    {
        Crm::allow($r, 'bql');
        $d = $r->validate(['name'=>'required|string|max:200', 'relationship'=>'required|in:parent,child,spouse,tenant,other','phone'=>'nullable|required_with:phone_confirmation|string|max:11','phone_confirmation'=>'nullable|required_with:phone|string|same:phone|max:11']);
        $phone=$d['phone']??null;unset($d['phone'],$d['phone_confirmation']);
        // A phone entered as the whole name is an invitation, not a resident name.
        if($phone===null&&preg_match('/\A(?:0|84)[0-9]{9}\z/',trim($d['name'])))$phone=trim($d['name']);
        if($phone!==null){
            abort_unless(preg_match('/\A(?:0|84)([0-9]{9})\z/',$phone),422,'invalid_phone');
            if(preg_match('/\A(?:0|84)[0-9]{9}\z/',trim($d['name'])))$d['name']='••••'.substr($phone,-4);
        }
        $id = DB::transaction(function () use ($r,$apartment,$household,$d,$phone) {
            $a = Crm::apartment($apartment,true);
            $row = null;
            if ($household) {
                $row = Crm::householdMembers($apartment)->where('id',$household)->lockForUpdate()->first();
                abort_unless($row,404);
                $renew=[];
                if($phone!==null){
                    $owners=Crm::active(Crm::table('memberships'))->where('apartment_id',$apartment)->where('role','owner')->pluck('user_id');
                    abort_unless($owners->count()===1,409,'apartment_owner_required');
                    $inviter=$row->added_by?:$owners->first();
                    Crm::member($apartment,(int)$inviter,true);
                    preg_match('/\A(?:0|84)([0-9]{9})\z/',$phone,$match);
                    $hashes=array_map(fn($prefix)=>hash_hmac('sha256',$prefix.$match[1],(string)config('app.key')),['0','84']);
                    abort_if(Crm::householdMembers($apartment)->where('id','!=',$household)->whereIn('phone_lookup_hash',$hashes)->where(fn($q)=>$q->whereNull('invitation_expires_at')->orWhere('invitation_expires_at','>',now()))->exists(),409,'phone_profile_exists');
                    if (!$row->invited_valid_until || now()->lt($row->invited_valid_until)) Crm::requireUniqueRoleSlot($apartment,$row->invited_role,null,$household);
                    $renew=['phone_lookup_hash'=>$hashes[1],'added_by'=>$inviter,'invitation_expires_at'=>$row->invitation_expires_at?now()->addDays(7):null];
                    if(preg_match('/\A\x{2022}{4}[0-9]{4}\z/u',$d['name']))$d['name']="\u{2022}\u{2022}\u{2022}\u{2022}".substr($phone,-4);
                    // Explicit reissue invalidates pending requests/codes but preserves the slot and its cards.
                    Crm::table('invitations')->where('household_member_id',$household)->whereNull('accepted_by')->whereNull('revoked_at')->update(['revoked_at'=>now(),'updated_at'=>now()]);
                }
                Crm::table('household_members')->where('id',$household)->update($d + $renew + ['updated_at'=>now()]);
                $id = $household;
            } else {
                abort_if(Crm::occupancy($apartment) >= Crm::limit($a),409,'apartment_capacity_reached');
                $offer=[];
                if($phone!==null){
                    Crm::requireOperationalApartment($apartment);
                    $owners=Crm::active(Crm::table('memberships'))->where('apartment_id',$apartment)->where('role','owner')->pluck('user_id');
                    abort_unless($owners->count()===1,409,'apartment_owner_required');
                    preg_match('/\A(?:0|84)([0-9]{9})\z/',$phone,$match);
                    $hashes=array_map(fn($prefix)=>hash_hmac('sha256',$prefix.$match[1],(string)config('app.key')),['0','84']);
                    abort_if(Crm::householdMembers($apartment)->whereIn('phone_lookup_hash',$hashes)->exists(),409,'phone_profile_exists');
                    $offer=['phone_lookup_hash'=>$hashes[1],'added_by'=>$owners->first(),'invitation_expires_at'=>now()->addDays(7)];
                }
                $id = Crm::table('household_members')->insertGetId($d + $offer + ['apartment_id'=>$apartment,'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
            }
            if($phone!==null&&$row&&preg_match('/\A(?:0|84)[0-9]{9}\z/',$row->name))$row->name='••••'.substr($row->name,-4);
            Crm::auditHousehold($r,'household.saved',$id,$apartment,$row,$phone!==null?['source'=>'phone_reissued']:[]);
            return $id;
        },3);
        return $this->ok(Crm::householdView(Crm::table('household_members')->find($id)),$household ? 200 : 201);
    }

    public function revokeHouseholdMember(Request $r, int $apartment, int $household)
    {
        Crm::allow($r,'bql');
        $d = $r->validate(['reason'=>'nullable|string|max:1000']);
        $history = DB::transaction(fn () => Checkout::household($r,$apartment,$household,$d['reason'] ?? null),3);
        return $this->ok(['id'=>$household,'status'=>'revoked','history_id'=>$history]);
    }

    public function staff(Request $r, int $user)
    {
        Crm::allow($r);
        User::findOrFail($user);
        $d = $r->validate(['roles' => 'present|array', 'roles.*' => 'distinct|in:bql,bqt']);
        DB::transaction(function () use ($r, $user, $d) {
            User::where('id',$user)->lockForUpdate()->firstOrFail();
            $before = Crm::table('staff')->where('user_id',$user)->orderBy('role')->pluck('role')->all();
            Crm::table('staff')->where('user_id', $user)->delete();
            foreach ($d['roles'] as $role) {
                Crm::table('staff')->insert(['user_id' => $user, 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
            }
            Crm::audit($r, 'staff.updated', 'user', $user, ['user_id'=>$user,'user_name'=>User::where('id',$user)->value('name'),'before'=>['roles'=>$before],'after'=>['roles'=>$d['roles']]]);
        });

        return $this->ok($d);
    }

    public function groups(Request $r)
    {
        Crm::allow($r, 'bql', 'bqt');

        return $this->page($r, Crm::table('groups')->orderBy('id'));
    }

    public function groupOptions(Request $r)
    {
        Crm::allow($r, 'bql', 'bqt');
        return $this->ok(Crm::table('groups')->orderBy('name')->get(['id', 'slug', 'name']));
    }

    public function saveGroup(Request $r, ?int $group = null)
    {
        Crm::allow($r, 'bqt');
        $d = $r->validate(['name' => 'required|string|max:128', 'slug' => ['required', 'alpha_dash', 'max:64', Rule::unique('minicrm_groups')->ignore($group)]]);
        $id = DB::transaction(function () use ($r, $d, $group) {
            if ($group) {
                abort_unless(Crm::table('groups')->find($group), 404);
                Crm::table('groups')->where('id', $group)->update($d + ['updated_at' => now()]);
                $id = $group;
            } else {
                $id = Crm::table('groups')->insertGetId($d + ['created_at' => now(), 'updated_at' => now()]);
            }
            Crm::audit($r, 'group.saved', 'group', $id);

            return $id;
        });

        return $this->ok(Crm::table('groups')->find($id), $group ? 200 : 201);
    }

    public function groupUser(Request $r, int $group, int $user)
    {
        Crm::allow($r, 'bqt');
        User::findOrFail($user);
        abort_unless(Crm::table('groups')->find($group), 404);
        DB::transaction(function () use ($r, $group, $user) {
            Crm::table('groups')->where('id',$group)->lockForUpdate()->first();
            $q = Crm::table('group_users')->where('group_id', $group)->where('user_id', $user);
            $before = (clone $q)->exists();
            if ($r->isMethod('DELETE')) {
                $q->delete();
            } else {
                Crm::table('group_users')->insertOrIgnore(['group_id' => $group, 'user_id' => $user]);
            }
            Crm::audit($r, 'group.user.'.$r->method(), 'group', $group, ['user_id'=>$user,'user_name'=>User::where('id',$user)->value('name'),'group_name'=>Crm::table('groups')->where('id',$group)->value('name'),'before'=>['assigned'=>$before],'after'=>['assigned'=>! $r->isMethod('DELETE')]]);
        });

        return $this->ok(['group_id' => $group, 'user_id' => $user, 'assigned' => ! $r->isMethod('DELETE')]);
    }

    public function serviceRequests(Request $r, int $apartment)
    {
        Crm::allow($r,'bql');
        Crm::apartment($apartment);
        return $this->page($r,Crm::table('service_requests')->where('apartment_id',$apartment)->orderByDesc('id')
            ->select('id','kind','reference','status','workflow_stage','ticket_id','approval_id','sync_status','sync_error','created_at','updated_at','details'))
            ->through(function ($row) {
                if (\App\MiniCrm\Services\ServiceRequests::isLocalMembershipRequest($row)) {
                    $row->sync_status = 'local_only';
                    $row->sync_error = null;
                }
                unset($row->details);
                return $row;
            });
    }

    public function retryBusinessTicket(Request $r,int $serviceRequest)
    {
        Crm::allow($r,'bql');
        $row=\App\MiniCrm\Services\ServiceRequests::retryBusiness($serviceRequest);
        return $this->ok(['ticket_id'=>$row->ticket_id,'sync_status'=>$row->sync_status,'sync_error'=>$row->sync_error]);
    }

    public function serviceRequestProgress(Request $r,int $serviceRequest)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['stage'=>'required|in:received,processing,done,rejected','note'=>'nullable|required_if:stage,rejected|string|max:1000']);
        return $this->ok(DB::transaction(function () use ($r,$serviceRequest,$d) {
            $q=Crm::table('service_requests')->where('id',$serviceRequest);
            $row=(clone $q)->lockForUpdate()->first();
            abort_unless($row,404);
            abort_if(in_array($row->kind,['verification','card_request'],true) || \App\MiniCrm\Services\ServiceRequests::isLocalMembershipRequest($row),409,'ticket_use_business_workflow');
            if ($row->workflow_stage===$d['stage']) return ['workflow_stage'=>$row->workflow_stage];
            $next=['submitted'=>'received','received'=>'processing','processing'=>'done'];
            abort_unless(isset($next[$row->workflow_stage]) && ($next[$row->workflow_stage]===$d['stage'] || $d['stage']==='rejected'),409,'ticket_progress_invalid');
            $decision=json_decode($row->decision ?? '{}',true) ?: [];
            $decision['workflow_update']=['stage'=>$d['stage'],'actor'=>$r->attributes->get('crm_actor'),'actor_name'=>$r->attributes->get('crm_actor_name'),'note'=>$d['note'] ?? null,'at'=>now()->toISOString()];
            $q->update(['workflow_stage'=>$d['stage'],'decision'=>json_encode($decision,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),'revision'=>$row->revision+1,'updated_at'=>now()]);
            return ['workflow_stage'=>$d['stage']];
        },3));
    }

    public function verifications(Request $r)
    {
        Crm::allow($r, 'bql');

        return $this->page($r, Crm::verificationRows()->orderByDesc('minicrm_verifications.id'))->toArray() + ['glpi_enabled'=>\App\MiniCrm\Services\ServiceRequests::enabled()];
    }

    public function createVerificationTicket(Request $r, int $verification)
    {
        Crm::allow($r,'bql');
        $row = \App\MiniCrm\Services\ServiceRequests::ensureVerificationTicket($verification);
        abort_unless(\App\MiniCrm\Services\ServiceRequests::approvalReady($row),409,
            str_starts_with($row->sync_status,'uncertain_') || $row->sync_status === 'working' ? 'glpi_sync_review' : 'glpi_ticket_not_ready');
        return $this->ok(['ticket_id'=>$row->ticket_id,'approval_id'=>$row->approval_id,'approval_mode'=>$row->glpi_approval_mode,'sync_status'=>$row->sync_status]);
    }

    public function verificationProgress(Request $r, int $verification)
    {
        return $this->updateRequestProgress($r,'verification',$verification);
    }

    public function cardProgress(Request $r, int $card)
    {
        return $this->updateRequestProgress($r,'card',$card);
    }

    private function updateRequestProgress(Request $r, string $kind, int $id)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['stage'=>'required|in:received,processing']);
        $table=$kind==='verification'?'verifications':'cards';
        $row=DB::transaction(function () use ($r,$kind,$id,$d,$table) {
            if ($kind==='card') {
                $candidate=Crm::cardRows()->where('minicrm_cards.id',$id)->first();
                abort_unless($candidate,404);
                Crm::apartment($candidate->apartment_id,true);
            }
            $row=Crm::table($table)->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404);
            abort_unless($row->status==='pending',409,'ticket_not_pending');
            if ($row->workflow_stage===$d['stage']) return $row;
            abort_unless(($row->workflow_stage==='submitted' && $d['stage']==='received') || ($row->workflow_stage==='received' && $d['stage']==='processing'),409,'ticket_progress_invalid');
            $apartment=$kind==='verification'?$row->apartment_id:$candidate->apartment_id;
            Crm::table($table)->where('id',$id)->update(['workflow_stage'=>$d['stage'],'updated_at'=>now()]);
            $context=['apartment_id'=>$apartment,'workflow_stage'=>$d['stage'],'before'=>['status'=>'pending','workflow_stage'=>$row->workflow_stage],'after'=>['status'=>'pending','workflow_stage'=>$d['stage']]];
            if ($kind==='verification') $context+=['user_id'=>$row->user_id,'role'=>$row->role,'note'=>$row->note];
            Crm::audit($r,$kind.'.'.$d['stage'],$kind,$id,$context);
            return Crm::table($table)->find($id);
        },3);
        return $this->ok($row);
    }

    public function decideVerification(Request $r, int $verification)
    {
        Crm::allow($r, 'bql');
        $d = $r->validate(['status' => 'required|in:approved,rejected', 'decision_note' => 'required|string|max:1000','is_residing'=>'sometimes|boolean','relationship'=>'nullable|in:'.implode(',',Crm::RELATIONSHIPS),'valid_until'=>'nullable|date|after:now','confirmed_bedrooms'=>'nullable|integer|in:2,3|prohibited_if:status,rejected'],[
            'valid_until.after'=>'Hạn đại diện phải sau thời điểm hiện tại.',
            'valid_until.date'=>'Hạn đại diện không hợp lệ.',
        ]);
        DB::transaction(function () use ($r, $d, $verification) {
            $v = Crm::table('verifications')->where('id', $verification)->lockForUpdate()->first();
            abort_unless($v, 404);
            abort_unless($v->status === 'pending', 409);
            if (\App\MiniCrm\Services\ServiceRequests::enabled()) {
                abort_unless(Crm::systemActive(true),403,'minicrm_inactive');
                Crm::apartment($v->apartment_id,true);
            }
            if(isset($d['confirmed_bedrooms'])){
                $a=Crm::apartment($v->apartment_id,true);$bedrooms=(int)$d['confirmed_bedrooms'];
                // Do not overwrite a different count that another administrator has already verified.
                abort_unless($a->bedrooms_defaulted||(int)$a->bedrooms===$bedrooms,409,'apartment_bedrooms_already_verified');
                if($a->bedrooms_defaulted){
                    abort_if(Crm::occupancy($a->id)>($bedrooms===2?7:10)||CardPolicy::counts($a->id)['used']>($bedrooms===2?4:7),409,'glpi_asset_capacity_conflict');
                    Crm::table('apartments')->where('id',$a->id)->update(['bedrooms'=>$bedrooms,'bedrooms_defaulted'=>false,'updated_at'=>now()]);
                    Crm::audit($r,'apartment.bedrooms_verified','apartment',$a->id,['previous_bedrooms'=>(int)$a->bedrooms,'bedrooms'=>$bedrooms,'verification_id'=>$verification]);
                }
            }
            $options = array_intersect_key($d,array_flip(['is_residing','relationship','valid_until']));
            $link = $d['status'] === 'approved' ? $this->attemptVerificationLink($r,$v,$options) : ['link_status'=>'not_required','link_error'=>null,'valid_until'=>$v->valid_until];
            \App\MiniCrm\Services\ServiceRequests::decideVerification($r,$verification,$d['status'],$d['decision_note']);
            Crm::table('verifications')->where('id', $verification)->update($link + ['status'=>$d['status'],'decision_note'=>$d['decision_note'],'link_options'=>$link['link_status']==='blocked' ? json_encode($options,JSON_THROW_ON_ERROR) : null,'updated_at' => now()]);
            Crm::audit($r, 'verification.'.$d['status'], 'verification', $verification, ['user_id'=>$v->user_id,'user_name'=>User::where('id',$v->user_id)->value('name'),'apartment_id'=>$v->apartment_id,'apartment_code'=>Crm::table('apartments')->where('id',$v->apartment_id)->value('code'),'before'=>['status'=>$v->status],'after'=>['status'=>$d['status'],'role'=>$v->role],'decision_note'=>$d['decision_note']] + $link);
        }, 3);

        return $this->ok(Crm::table('verifications')->find($verification));
    }

    /** Business-rule conflicts defer only membership changes, not the ticket approval. */
    private function attemptVerificationLink(Request $r, object $v, array $options, bool $retry = false): array
    {
        try {
            // Savepoint: a blocked link cannot leave any partial membership change.
            return DB::transaction(function () use ($r,$v,$options,$retry) {
                $apartment = Crm::apartment($v->apartment_id,true);
                $before = Crm::membershipSnapshot($v->apartment_id,$v->user_id);
                // BQL may already have completed the role change in apartment management.
                if ($retry && $before && $before->role === $v->role && $before->status === 'active'
                    && (!$before->starts_at || now()->gte($before->starts_at)) && (!$before->valid_until || now()->lt($before->valid_until))) {
                    $this->activateVerifiedApartment($r,$apartment);
                    return ['link_status'=>'linked','link_error'=>null,'valid_until'=>$before->valid_until];
                }
                $until = $v->valid_until;
                if ($v->role === 'tenant_representative') {
                    $until = isset($options['valid_until']) ? Carbon::parse($options['valid_until'])->utc()->toDateTimeString() : $until;
                    if (!$until && $before?->role === 'tenant_representative' && $before->status === 'active') $until=$before->valid_until;
                }
                abort_if($until && now()->gte($until),409,'verification_expired');
                $id=Crm::assign($v->apartment_id,$v->user_id,$v->role,$until,null,isset($options['is_residing']) ? (bool)$options['is_residing'] : null);
                if (array_key_exists('relationship',$options)) Crm::table('memberships')->where('id',$id)->update(['relationship'=>$options['relationship']]);
                $this->activateVerifiedApartment($r,$apartment);
                Crm::auditMembership($r,'membership.verified',$id,$v->apartment_id,$v->user_id,$before,['verification_id'=>$v->id]);
                return ['link_status'=>'linked','link_error'=>null,'valid_until'=>$until];
            });
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 409 || !in_array($error->getMessage(),['apartment_owner_required','apartment_owner_exists','apartment_capacity_reached','co_owner_slot_full','tenant_representative_slot_full','verification_expired','apartment_activation_required'],true)) throw $error;
            return ['link_status'=>'blocked','link_error'=>$error->getMessage(),'valid_until'=>$v->valid_until];
        }
    }

    private function activateVerifiedApartment(Request $r, object $apartment): void
    {
        abort_if($apartment->archived_at,409,'apartment_archived');
        Crm::clearTemporaryManagementIfOwned($r,$apartment->id);
        if ($apartment->is_active) return;
        // Preserve Super Admin activation permission; explicit ownerless exceptions are local metadata.
        abort_unless(Crm::systemActive(true) && in_array('super_admin',$r->attributes->get('crm_roles',[]),true),409,'apartment_activation_required');
        Crm::requireApartmentManagement($apartment->id);
        Crm::table('apartments')->where('id',$apartment->id)->update(['is_active'=>true,'updated_at'=>now()]);
        Crm::audit($r,'apartment.activation','apartment',$apartment->id,['is_active'=>true,'source'=>'verification']);
    }

    public function retryVerificationLink(Request $r, int $verification)
    {
        Crm::allow($r,'bql');
        DB::transaction(function () use ($r,$verification) {
            $v=Crm::table('verifications')->where('id',$verification)->lockForUpdate()->first();
            abort_unless($v,404);
            abort_unless($v->status==='approved' && in_array($v->link_status,['blocked','linked'],true),409,'verification_not_approved');
            if ($v->link_status==='linked') return;
            abort_unless(Crm::systemActive(true),403,'minicrm_inactive');
            $link=$this->attemptVerificationLink($r,$v,json_decode($v->link_options ?? '{}',true,512,JSON_THROW_ON_ERROR),true);
            Crm::table('verifications')->where('id',$verification)->update($link + ['link_options'=>$link['link_status']==='linked' ? null : $v->link_options,'updated_at'=>now()]);
            if ($link['link_status']==='linked') Crm::audit($r,'verification.linked','verification',$verification,['user_id'=>$v->user_id,'apartment_id'=>$v->apartment_id,'decision_note'=>$v->decision_note,'before'=>['link_status'=>$v->link_status],'after'=>['status'=>'approved','role'=>$v->role]] + $link);
        },3);
        return $this->ok(Crm::table('verifications')->find($verification));
    }

    public function cards(Request $r)
    {
        Crm::allow($r, 'bql');
        $q = Crm::cardRows()->whereRaw("COALESCE(membership.status, household.status) != 'revoked'")->orderByDesc('minicrm_cards.id');
        if ($a = $r->query('apartment_id')) {
            $q->where('apartment.id',$a);
        }
        if ($search = $r->query('search')) {
            $term = '%'.substr((string) $search,0,100).'%';
            $q->where(fn ($q) => $q->where('card_user.name','like',$term)->orWhere('household.name','like',$term)->orWhere('minicrm_cards.code','like',$term)->orWhere('minicrm_cards.plate','like',$term));
        }
        if ($t = $r->query('type')) {
            $t==='resident' ? $q->whereIn('minicrm_cards.type',['resident','motorcycle']) : $q->where('minicrm_cards.type',$t);
        }
        if ($s = $r->query('status')) {
            abort_unless(in_array($s, ['pending', 'active', 'inactive', 'locked', 'lost', 'revoked', 'rejected', 'expired'], true), 422);
            Crm::filterCardStatus($q, $s);
        }

        if ($face = $r->query('face_status')) {
            abort_unless(in_array($face,['pending','approved','rejected','missing'],true),422);
            $q->where('minicrm_cards.type','resident');
            $face==='missing' ? $q->whereNull('face.status') : $q->where('face.status',$face);
        }

        return $this->page($r, $q)->through([Crm::class, 'cardView']);
    }

    public function createCard(Request $r, int $apartment)
    {
        Crm::allow($r, 'bql');

        return app(ResidentController::class)->requestCard($r, $apartment, true);
    }

    public function createCardTicket(Request $r, int $card)
    {
        Crm::allow($r,'bql');
        $row=\App\MiniCrm\Services\ServiceRequests::ensureCardTicket($r,$card);
        abort_unless(\App\MiniCrm\Services\ServiceRequests::approvalReady($row),409,
            str_starts_with($row->sync_status,'uncertain_') || $row->sync_status === 'working' ? 'glpi_sync_review' : 'glpi_ticket_not_ready');
        return $this->ok(['ticket_id'=>$row->ticket_id,'approval_id'=>$row->approval_id,'approval_mode'=>$row->glpi_approval_mode,'sync_status'=>$row->sync_status]);
    }

    public function updateCard(Request $r, int $card)
    {
        Crm::allow($r, 'bql');
        $d = $r->validate(['status' => 'required|in:active,locked,lost,revoked,rejected', 'code' => ['nullable', 'string', 'max:128', Rule::unique('minicrm_cards')->ignore($card)], 'issued_at' => 'nullable|date|before_or_equal:now', 'valid_until' => 'nullable|date|after:now','decision_note'=>'nullable|string|max:1000']);
        $note = $d['decision_note'] ?? null;
        unset($d['decision_note']);
        DB::transaction(function () use ($r, $d, $card,$note) {
            $c = Crm::table('cards')->find($card);
            abort_unless($c, 404);
            $m = $c->membership_id ? Crm::table('memberships')->find($c->membership_id) : null;
            $h = $c->household_member_id ? Crm::table('household_members')->find($c->household_member_id) : null;
            abort_unless($m || $h,404);
            $apartment = $m->apartment_id ?? $h->apartment_id;
            Crm::apartment($apartment, true);
            $c = Crm::table('cards')->where('id', $card)->lockForUpdate()->first();
            abort_unless($c,404);
            $m = $c->membership_id ? Crm::table('memberships')->where('id',$c->membership_id)->lockForUpdate()->first() : null;
            abort_unless($m || $c->household_member_id,404);
            abort_if(in_array($c->status, ['revoked', 'rejected'], true), 409);
            if ($d['status'] === 'active') {
                abort_if($c->status==='pending' && $c->type==='car' && !$c->parking_space_id,422,'parking_space_required');
                if ($m) Crm::member($m->apartment_id, $m->user_id, operational: false);
                else abort_unless(Crm::householdMembers($apartment)->where('id',$c->household_member_id)->exists(),403);
                abort_unless(($d['code'] ?? $c->code), 422, 'card_code_required');
                abort_if($c->status === 'lost', 409, 'replace_lost_card');
                abort_if(! array_key_exists('valid_until', $d) && $c->valid_until && now()->gte($c->valid_until), 409, 'card_expired');
                $d['issued_at'] = $c->issued_at ?? (isset($d['issued_at']) ? Carbon::parse($d['issued_at'])->utc()->toDateTimeString() : now());
            } else {
                unset($d['issued_at']);
            }
            if (isset($d['valid_until'])) {
                $d['valid_until'] = Carbon::parse($d['valid_until'])->utc()->toDateTimeString();
            }
            if ($c->issued_at && array_key_exists('code', $d)) {
                abort_unless($d['code'] === $c->code, 409, 'card_code_immutable');
            }
            if ($c->status==='pending' && (Crm::table('service_requests')->where('reference','card:'.$card)->exists() || (\App\MiniCrm\Services\ServiceRequests::enabled() && Crm::systemActive() && Crm::table('apartments')->where('id',$apartment)->where('is_active',true)->exists()))) {
                abort_unless(\App\MiniCrm\Services\ServiceRequests::enabled(),409,'glpi_workflow_disabled');
                Crm::requireOperationalApartment($apartment);
                abort_unless(in_array($d['status'],['active','revoked','rejected'],true),409,'card_not_pending');
                \App\MiniCrm\Services\ServiceRequests::decideApproval($r,'card:'.$card,$d['status']==='active'?'approved':'rejected',$note ?? ($d['status']==='active'?'Card issued':'Card request rejected'));
            }
            if (in_array($d['status'],['lost','revoked','rejected'],true)) Crm::table('card_faces')->where('card_id',$card)->delete();
            Crm::table('cards')->where('id', $card)->update($d + ['updated_at' => now()]);
            Crm::audit($r, 'card.'.$d['status'], 'card', $card, ['apartment_id'=>$apartment,'user_id'=>$m->user_id ?? null,'household_member_id'=>$c->household_member_id,'before'=>['status'=>$c->status],'after'=>['status'=>$d['status']],'decision_note'=>$note]);
        }, 3);

        if(Crm::table('service_requests')->where('reference','card:'.$card)->where('glpi_approval_mode','local_status')->exists()){
            try{\App\MiniCrm\Services\ServiceRequests::sync('card:'.$card);}catch(\Throwable $e){report($e);}
        }
        return $this->ok(Crm::cardView(Crm::cardRows()->where('minicrm_cards.id', $card)->first()));
    }

    public function voting(Request $r)
    {
        Crm::allow($r, 'bqt');
        $count = Crm::operationalMemberships()->whereIn('role', Crm::ROLES)->distinct()->count('user_id');
        return $this->page($r, Crm::table('voting_sessions')->orderByDesc('id'))->through(function ($v) use ($count) {
            $v->eligible_user_count = now()->gte($v->opens_at) && (! $v->closes_at || now()->lt($v->closes_at)) ? $count : 0;
            if ($v->type) $v->stats = Voting::stats($v, false);
            return $v;
        });
    }

    public function createVoting(Request $r)
    {
        Crm::allow($r, 'bqt');
        $d = $r->validate(['title' => 'required|string|max:200', 'description' => 'nullable|string|max:5000', 'opens_at' => 'nullable|date|after:now', 'closes_at' => 'nullable|date|after:'.($r->filled('opens_at') ? 'opens_at' : 'now'),
            'type' => 'nullable|in:agreement,election', 'vote_unit' => 'nullable|in:user,apartment',
            'options' => 'required_if:type,election|prohibited_unless:type,election|array|min:2|max:50', 'options.*.label' => 'required|string|max:200|distinct:ignore_case', 'options.*.description' => 'nullable|string|max:2000']);
        $options = $d['options'] ?? [];
        unset($d['options']);
        $d['vote_unit'] = $d['vote_unit'] ?? 'user';
        if (($d['type'] ?? null) === 'agreement') $options = [['label' => 'Đồng ý'], ['label' => 'Không đồng ý']];
        // New admin UI publishes immediately, with no scheduled closing time.
        $d['opens_at'] = isset($d['opens_at']) ? Carbon::parse($d['opens_at'])->utc()->toDateTimeString() : now();
        $d['closes_at'] = isset($d['closes_at']) ? Carbon::parse($d['closes_at'])->utc()->toDateTimeString() : null;
        if (!empty($d['type'])) { $d['opens_at'] = now(); $d['closes_at'] = null; }
        $id = DB::transaction(function () use ($r, $d, $options) {
            $id = Crm::table('voting_sessions')->insertGetId($d + ['created_at' => now(), 'updated_at' => now()]);
            foreach (array_values($options) as $i => $option) Crm::table('voting_options')->insert(['session_id' => $id, 'label' => $option['label'], 'description' => $option['description'] ?? null, 'position' => $i]);
            Crm::audit($r, 'voting.created', 'session', $id);

            return $id;
        });

        return $this->ok((array) Crm::table('voting_sessions')->find($id) + ['options' => Voting::options($id)], 201);
    }

    public function eligible(Request $r, int $session)
    {
        Crm::allow($r, 'bqt');
        $v = Crm::table('voting_sessions')->find($session);
        abort_unless($v, 404);
        abort_unless($r->isMethod('GET'), 409, 'voting_eligibility_automatic');
        $members = Voting::members($v)->select('user_id')->selectRaw('count(*) as apartment_count')->groupBy('user_id');
        $users = $v->type && $v->vote_unit === 'user'
            ? DB::table('users')->whereIn('users.id', Voting::zaloUsers())->leftJoinSub($members,'eligible','eligible.user_id','=','users.id')->select('users.id as user_id','users.name as user_name')->selectRaw('COALESCE(eligible.apartment_count,0) as apartment_count')->orderBy('users.id')
            : DB::query()->fromSub($members, 'eligible')->join('users', 'users.id', '=', 'eligible.user_id')->select('eligible.user_id', 'users.name as user_name', 'eligible.apartment_count')->orderBy('eligible.user_id');
        if (! Crm::openVotingSessions()->where('id', $session)->exists()) $users->whereRaw('1 = 0');
        return $this->page($r, $users);
    }

    public function closeVoting(Request $r, int $session)
    {
        Crm::allow($r, 'bqt');
        DB::transaction(function () use ($r, $session) {
            $v = Crm::table('voting_sessions')->where('id', $session)->lockForUpdate()->first();
            abort_unless($v, 404);
            abort_if(now()->lt($v->opens_at) || ($v->closes_at && now()->gte($v->closes_at)), 409, 'voting_not_open');
            Crm::table('voting_sessions')->where('id', $session)->update(['closes_at' => now(), 'updated_at' => now(), 'eligible_at_close' => $v->type ? Voting::stats($v)['eligible_count'] : null]);
            Crm::audit($r, 'voting.closed', 'session', $session);
        });
        return $this->ok(Crm::table('voting_sessions')->find($session));
    }

    public function votingResults(Request $r, int $session)
    {
        Crm::allow($r, 'bqt');
        $v = Crm::table('voting_sessions')->find($session);
        abort_unless($v, 404);
        return $this->ok((array) $v + ['stats' => Voting::stats($v, !Voting::open($v)), 'options' => Voting::options($session)]);
    }

    public function publishVoting(Request $r, int $session)
    {
        Crm::allow($r, 'bqt');
        DB::transaction(function () use ($r, $session) {
            $v = Crm::table('voting_sessions')->where('id', $session)->lockForUpdate()->first();
            abort_unless($v, 404);
            abort_unless($v->type && $v->closes_at && now()->gte($v->closes_at), 409, 'voting_not_closed');
            if (!$v->published_at) {
                Crm::table('voting_sessions')->where('id', $session)->update(['published_at' => now(), 'updated_at' => now()]);
                Crm::audit($r, 'voting.published', 'session', $session);
            }
        });
        return $this->ok(Crm::table('voting_sessions')->find($session));
    }

    public function deleteVoting(Request $r, int $session)
    {
        Crm::allow($r, 'bqt');

        $deleted = DB::transaction(function () use ($r, $session) {
            // Same lock as eligibility edits so no confirmation can be added
            // concurrently after the dependent rows have been removed.
            $v = Crm::table('voting_sessions')->where('id', $session)->lockForUpdate()->first();
            abort_unless($v, 404);
            abort_if(Voting::participants($session)->exists(), 409, 'voting_has_ballots');
            $count = Crm::table('voting_eligibilities')->where('session_id', $session)->delete();
            Crm::table('voting_sessions')->where('id', $session)->delete();
            Crm::audit($r, 'voting.deleted', 'session', $session, ['deleted_eligibilities' => $count]);
            return $count;
        }, 3);

        return $this->ok(['id' => $session, 'deleted' => true, 'deleted_eligibilities' => $deleted]);
    }

    public function audit(Request $r)
    {
        Crm::allow($r);

        $d = $r->validate(['category'=>'nullable|in:classification', 'user_id'=>'nullable|integer|min:1','apartment_id'=>'nullable|integer|min:1','actor'=>'nullable|string|max:100']);
        $q = Crm::table('audit_logs')->orderByDesc('id');
        if (($d['category'] ?? null) === 'classification') {
            $q->where(fn ($q) => $q->whereIn('entity',['membership','household_member','invitation','verification'])->orWhereIn('action',['staff.updated','group.user.PUT','group.user.DELETE','apartment.owner_transferred']));
        }
        // Audit context is stored as JSON-encoded TEXT, not a native JSON
        // column. PostgreSQL requires an explicit cast; ->> returns text.
        // SQLite's JSON extraction works directly on the existing column.
        $postgres = $q->getConnection()->getDriverName() === 'pgsql';
        if (isset($d['user_id'])) $q->where(function ($q) use ($d, $postgres) {
            if ($postgres) $q->whereRaw("(NULLIF(btrim(context), '')::jsonb ->> 'user_id') = ?", [(string) (int) $d['user_id']]);
            else $q->where('context->user_id', (int) $d['user_id']);
            $q->orWhere(fn ($q) => $q->where('entity','user')->where('entity_id',$d['user_id']));
        });
        if (isset($d['apartment_id'])) $q->where(function ($q) use ($d, $postgres) {
            if ($postgres) $q->whereRaw("(NULLIF(btrim(context), '')::jsonb ->> 'apartment_id') = ?", [(string) (int) $d['apartment_id']]);
            else $q->where('context->apartment_id', (int) $d['apartment_id']);
            $q->orWhere(fn ($q) => $q->where('entity','apartment')->where('entity_id',$d['apartment_id']));
        });
        if (!empty($d['actor'])) $q->where(function ($q) use ($d, $postgres) {
            $term = '%'.$d['actor'].'%';
            $q->where('actor','like',$term);
            if ($postgres) $q->orWhereRaw("(NULLIF(btrim(context), '')::jsonb ->> 'actor_name') LIKE ?", [$term]);
            else $q->orWhere('context->actor_name','like',$term);
        });
        return $this->page($r, $q);
    }
}
