<?php

namespace App\MiniCrm\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class Crm
{
    public const ROLES = ['owner', 'co_owner', 'tenant_representative', 'resident'];

    public const MANAGERS = ['owner', 'co_owner', 'tenant_representative'];

    public const MEMBER_MANAGERS = self::MANAGERS;

    public const CARD_TYPES = ['resident', 'car'];
    public const RELATIONSHIPS = ['self', 'parent', 'child', 'spouse', 'tenant', 'other'];

    public static function table(string $name): Builder
    {
        return DB::table('minicrm_'.$name);
    }

    public static function systemActive(bool $lock = false): bool
    {
        $query = self::table('settings')->where('id', 1);
        return (bool) ($lock ? $query->sharedLock() : $query)->value('is_active');
    }

    public static function requireOperationalApartment(int $id): object
    {
        $a = self::table('apartments')->where('id', $id)->sharedLock()->first();
        abort_unless($a, 404);
        abort_unless(self::systemActive(true), 403, 'minicrm_inactive');
        abort_unless($a->is_active, 403, 'apartment_inactive');
        return $a;
    }

    /** Real resident permissions; admin uses active() for demo records. */
    public static function operationalMemberships(): Builder
    {
        $q = self::active(self::table('memberships'))->whereIn('apartment_id', self::table('apartments')->where('is_active', true)->select('id'));
        return self::systemActive() ? $q : $q->whereRaw('1 = 0');
    }

    public static function openVotingSessions(): Builder
    {
        return self::table('voting_sessions')->where('opens_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('closes_at')->orWhere('closes_at', '>', now()));
    }

    /** One eligible user regardless of how many active apartments are linked. */
    public static function votingUsers(): Builder
    {
        return self::operationalMemberships()->whereIn('role', self::ROLES)
            ->select('user_id')->selectRaw('count(*) as apartment_count')->groupBy('user_id');
    }

    public static function cardRows(): Builder
    {
        return self::table('cards')->leftJoin('minicrm_memberships as membership', 'membership.id', '=', 'minicrm_cards.membership_id')
            ->leftJoin('minicrm_household_members as household', 'household.id', '=', 'minicrm_cards.household_member_id')
            ->join('minicrm_apartments as apartment', 'apartment.id', '=', DB::raw('COALESCE(membership.apartment_id, household.apartment_id)'))
            ->leftJoin('users as card_user', 'card_user.id', '=', 'membership.user_id')
            ->leftJoin('minicrm_card_faces as face','face.card_id','=','minicrm_cards.id')
            ->join('minicrm_settings as settings', 'settings.id', '=', DB::raw('1'))
            ->leftJoin('minicrm_service_requests as card_request', function ($join) {
                $join->on('card_request.reference','=',DB::raw("'card:' || minicrm_cards.id"));
            })
            ->select('minicrm_cards.*','face.status as face_status','face.revision as face_revision', 'membership.user_id', 'membership.role as holder_role', 'apartment.id as apartment_id', 'apartment.code as apartment_code',
                'membership.starts_at as membership_starts_at', 'membership.valid_until as membership_valid_until', 'apartment.is_active as apartment_active', 'settings.is_active as system_active',
                'card_request.ticket_id as glpi_ticket_id','card_request.approval_id as glpi_approval_id','card_request.glpi_approval_mode','card_request.glpi_apartment_asset_id','card_request.glpi_apartment_linked_at','card_request.sync_error as glpi_sync_error','card_request.sync_status as glpi_sync_status','card_request.id as service_request_id','card_request.resident_closed_at')
            ->selectRaw("CASE WHEN card_request.workflow_stage='done' AND card_request.ticket_id IS NOT NULL AND card_request.sync_status='synced' AND card_request.revision=card_request.synced_revision AND card_request.resident_closed_at IS NULL THEN 1 ELSE 0 END as ticket_ready_to_close")
            ->selectRaw("CASE WHEN EXISTS (SELECT 1 FROM minicrm_cards AS replacement WHERE replacement.replaces_card_id=minicrm_cards.id AND replacement.issued_at IS NOT NULL) THEN 'issued' WHEN EXISTS (SELECT 1 FROM minicrm_cards AS replacement WHERE replacement.replaces_card_id=minicrm_cards.id AND replacement.status='pending') THEN 'pending' ELSE NULL END as replacement_state")
            ->selectRaw('COALESCE(membership.status, household.status) as membership_status, COALESCE(card_user.name, household.name) as user_name');
    }

    public static function verificationRows(): Builder
    {
        return self::table('verifications')
            ->join('minicrm_apartments as apartment', 'apartment.id', '=', 'minicrm_verifications.apartment_id')
            ->join('users as applicant', 'applicant.id', '=', 'minicrm_verifications.user_id')
            ->leftJoin('minicrm_service_requests as service_request', function ($join) {
                $join->on('service_request.reference','=',\Illuminate\Support\Facades\DB::raw("'verification:' || minicrm_verifications.id"));
            })
            ->select('minicrm_verifications.*', 'apartment.code as apartment_code', 'applicant.name as user_name','service_request.ticket_id as glpi_ticket_id','service_request.approval_id as glpi_approval_id','service_request.sync_status as glpi_sync_status','service_request.sync_error as glpi_sync_error','service_request.id as service_request_id','service_request.resident_closed_at')
            ->selectRaw("CASE WHEN service_request.workflow_stage='done' AND service_request.ticket_id IS NOT NULL AND service_request.sync_status='synced' AND service_request.revision=service_request.synced_revision AND service_request.resident_closed_at IS NULL THEN 1 ELSE 0 END as ticket_ready_to_close");
    }

    public static function eligibilityRows(): Builder
    {
        return self::table('voting_eligibilities')
            ->join('minicrm_memberships as member', 'member.id', '=', 'minicrm_voting_eligibilities.membership_id')
            ->join('users as eligible_user', 'eligible_user.id', '=', 'member.user_id')
            ->join('minicrm_apartments as apartment', 'apartment.id', '=', 'member.apartment_id')
            ->select('minicrm_voting_eligibilities.*', 'member.user_id', 'member.apartment_id', 'member.role', 'eligible_user.name as user_name', 'apartment.code as apartment_code');
    }

    public static function cardView(object $card): object
    {
        $card->has_face_image = $card->face_status !== null;
        $card->effective_status = $card->status;
        if ($card->status === 'active' && ($card->membership_status !== 'active'
            || ($card->membership_valid_until && now()->gte($card->membership_valid_until))
            || ($card->valid_until && now()->gte($card->valid_until)))) {
            $card->effective_status = 'expired';
        }
        if ($card->effective_status === 'active' && (! $card->system_active || ! $card->apartment_active || ($card->membership_starts_at && now()->lt($card->membership_starts_at)))) {
            $card->effective_status = 'inactive';
        }
        $card->effective_active = $card->effective_status === 'active';
        $card->glpi_required = $card->glpi_sync_status !== null || (ServiceRequests::enabled() && $card->status==='pending' && $card->system_active && $card->apartment_active);

        return $card;
    }

    public static function residentCardView(object $card): object
    {
        $card=self::cardView($card);
        unset($card->face_revision);
        return $card;
    }

    public static function filterCardStatus(Builder $query, string $status): Builder
    {
        if (! in_array($status, ['active', 'expired', 'inactive'], true)) {
            return $query->where('minicrm_cards.status', $status);
        }
        $query->where('minicrm_cards.status', 'active');

        if ($status === 'inactive') {
            return $query->whereRaw("COALESCE(membership.status, household.status) = 'active'")->where(fn ($q) => $q->whereNull('membership.valid_until')->orWhere('membership.valid_until', '>', now()))
                ->where(fn ($q) => $q->whereNull('minicrm_cards.valid_until')->orWhere('minicrm_cards.valid_until', '>', now()))
                ->where(fn ($q) => $q->where('settings.is_active', false)->orWhere('apartment.is_active', false)->orWhere('membership.starts_at', '>', now()));
        }
        return $status === 'expired'
            ? $query->where(fn ($q) => $q->whereRaw("COALESCE(membership.status, household.status) != 'active'")
                ->orWhere('membership.valid_until', '<=', now())->orWhere('minicrm_cards.valid_until', '<=', now()))
            : $query->whereRaw("COALESCE(membership.status, household.status) = 'active'")->where('settings.is_active', true)->where('apartment.is_active', true)
                ->where(fn ($q) => $q->whereNull('membership.starts_at')->orWhere('membership.starts_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('membership.valid_until')->orWhere('membership.valid_until', '>', now()))
                ->where(fn ($q) => $q->whereNull('minicrm_cards.valid_until')->orWhere('minicrm_cards.valid_until', '>', now()));
    }

    public static function active(Builder $q): Builder
    {
        return $q->where('status', 'active')->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()));
    }

    public static function limit(object $apt): int
    {
        return (int) $apt->bedrooms === 2 ? 7 : 10;
    }

    public static function householdMembers(int $apt): Builder
    {
        return self::table('household_members')->where('apartment_id', $apt)->where('status', 'active');
    }

    public static function owners(int $apt): Builder
    {
        return self::table('memberships')->where('apartment_id', $apt)->where('role', 'owner')->where('status', 'active');
    }

    public static function requirePrimaryOwner(int $apt): void
    {
        $owners = self::owners($apt)->get();
        abort_unless(self::ownerReady($owners), 409, 'apartment_owner_required');
    }

    public static function ownerReady($owners): bool
    {
        return $owners->count() === 1 && $owners->first()->valid_until === null && (! $owners->first()->starts_at || now()->gte($owners->first()->starts_at));
    }

    /** No placeholder membership: only an empty owner slot may use the approved exception. */
    public static function managementReady(object $apartment, $owners): bool
    {
        return self::ownerReady($owners) || ($owners->isEmpty() && ($apartment->bqt_managed || $apartment->is_shophouse));
    }

    public static function requireApartmentManagement(int $apt): void
    {
        abort_unless(self::managementReady(self::apartment($apt),self::owners($apt)->get()),409,'apartment_owner_required');
    }

    public static function clearTemporaryManagementIfOwned(Request $r, int $apt): void
    {
        if (self::ownerReady(self::owners($apt)->get()) && self::table('apartments')->where('id',$apt)->where('bqt_managed',true)->update(['bqt_managed'=>false,'updated_at'=>now()])) {
            self::audit($r,'apartment.management_updated','apartment',$apt,['apartment_id'=>$apt,'before'=>['bqt_managed'=>true],'after'=>['bqt_managed'=>false],'reason'=>'primary_owner_assigned']);
        }
    }

    public static function residing(Builder $q): Builder
    {
        return $q->where(fn ($q) => $q->where('role', '!=', 'owner')->orWhere('is_residing', true));
    }

    public static function nonResidentOwners(): Builder
    {
        return self::active(self::table('memberships'))->where('role', 'owner')->where('is_residing', false);
    }

    /** Capacity remains the number of actual residents; the primary owner may live elsewhere. */
    public static function capacityStats(object $apt, int $occupancy, int $nonResidentOwners): array
    {
        return [
            'capacity' => self::limit($apt),
            'member_count' => $occupancy,
            'total_member_count' => $occupancy + $nonResidentOwners,
            'total_member_capacity' => self::limit($apt) + min(1, $nonResidentOwners),
            'non_resident_owner_count' => $nonResidentOwners,
        ];
    }

    public static function occupancy(int $apt, ?int $exceptUser = null): int
    {
        return self::residing(self::active(self::table('memberships')))->where('apartment_id', $apt)
            ->when($exceptUser !== null, fn ($q) => $q->where('user_id', '!=', $exceptUser))->count()
            + self::householdMembers($apt)->count();
    }

    public static function apartment(int $id, bool $lock = false): object
    {
        $q = self::table('apartments')->where('id', $id);
        $apt = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($apt, 404);
        if($lock)abort_if($apt->archived_at,409,'apartment_archived');
        $apt->is_active = (bool) $apt->is_active;
        $apt->bqt_managed = (bool) $apt->bqt_managed;
        $apt->is_shophouse = (bool) $apt->is_shophouse;

        return $apt;
    }

    public static function member(int $apt, int $user, bool $manager = false, bool $operational = true): object
    {
        if ($operational) self::requireOperationalApartment($apt);
        $m = self::active(self::table('memberships'))->where('apartment_id', $apt)->where('user_id', $user)->first();
        abort_unless($m && (! $manager || in_array($m->role, self::MEMBER_MANAGERS, true)), 403);

        return $m;
    }

    /** A pending phone offer reserves the same unique role as a linked member. */
    public static function uniqueRoleTaken(int $apt, string $role, ?int $exceptUser = null, ?int $exceptHousehold = null): bool
    {
        if (!in_array($role, ['co_owner', 'tenant_representative'], true)) return false;

        // Future-dated links reserve the role too; expired/revoked links do not.
        return self::table('memberships')->where('apartment_id', $apt)->where('role', $role)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->when($exceptUser !== null, fn ($q) => $q->where('user_id', '!=', $exceptUser))->exists()
            || self::householdMembers($apt)->where('invited_role', $role)->whereNotNull('phone_lookup_hash')
                ->where(fn ($q) => $q->whereNull('invitation_expires_at')->orWhere('invitation_expires_at', '>', now()))
                ->where(fn ($q) => $q->whereNull('invited_valid_until')->orWhere('invited_valid_until', '>', now()))
                ->when($exceptHousehold !== null, fn ($q) => $q->where('id', '!=', $exceptHousehold))->exists();
    }

    public static function requireUniqueRoleSlot(int $apt, string $role, ?int $exceptUser = null, ?int $exceptHousehold = null): void
    {
        abort_if(self::uniqueRoleTaken($apt, $role, $exceptUser, $exceptHousehold), 409, $role.'_slot_full');
    }

    public static function roleSlots(int $apt): array
    {
        return [
            'co_owner' => self::uniqueRoleTaken($apt, 'co_owner') ? 0 : 1,
            'tenant_representative' => self::uniqueRoleTaken($apt, 'tenant_representative') ? 0 : 1,
        ];
    }

    public static function assign(int $apt, int $user, string $role, ?string $until = null, ?string $starts = null, ?bool $isResiding = null, bool $ownerTransfer = false): int
    {
        // Caller must be inside a transaction. All membership writes serialize on apartment.
        $a = self::apartment($apt, true);
        $q = self::table('memberships')->where('apartment_id', $apt)->where('user_id', $user);
        $old = (clone $q)->first();
        $residing = $role !== 'owner' || ($isResiding ?? ($old && $old->role === 'owner' && $old->status === 'active' ? (bool) $old->is_residing : true));
        if ($role === 'owner') {
            abort_if($until !== null, 422, 'owner_no_expiry');
            abort_if(self::owners($apt)->where('user_id', '!=', $user)->exists(), 409, 'apartment_owner_exists');
        }
        abort_if(! $ownerTransfer && $a->is_active && $old && $old->role === 'owner' && $old->status === 'active' && $role !== 'owner', 409, 'apartment_owner_required');
        $start = $starts ?? ($old && $old->status === 'active' && (! $old->valid_until || now()->lt($old->valid_until)) ? ($old->starts_at ?? $old->created_at) : now());
        if ($until !== null && Carbon::parse($until)->lte(Carbon::parse($start))) {
            throw ValidationException::withMessages(['valid_until' => 'Hạn liên kết phải sau ngày bắt đầu liên kết.']);
        }
        // Historical, expired memberships may be recorded even when the apartment is full.
        // They never count towards occupancy or grant operational access.
        $effective = $until === null || now()->lt($until);
        if ($effective && !$ownerTransfer) self::requireUniqueRoleSlot($apt, $role, $user);
        $count = self::occupancy($apt, $user);
        abort_if(! $ownerTransfer && $effective && $residing && $count >= self::limit($a), 409, 'apartment_capacity_reached');
        $values = ['is_residing' => $residing, 'role' => $role, 'status' => 'active', 'valid_until' => $until, 'starts_at' => $start, 'updated_at' => now()];
        if ($old) {
            if ($old->status === 'revoked') {
                // Legacy revoked cards were archived by checkout migration; do not revive them on re-entry.
                self::table('cards')->where('membership_id',$old->id)->delete();
                $values['relationship'] = null;
                $values['added_by'] = null;
            }
            if ($old->status !== 'active' || ($old->valid_until && now()->gte($old->valid_until))) {
                $values['added_by'] = null;
                self::table('cards')->where('membership_id', $old->id)->whereIn('status', ['pending', 'active', 'locked', 'lost'])->update(['status' => 'revoked', 'updated_at' => now()]);
                self::table('voting_eligibilities')->where('membership_id', $old->id)->delete();
            }
            if ($old->role !== $role || $old->valid_until !== $until) {
                if ($old->role !== $role) $values['added_by'] = null;
                self::table('voting_eligibilities')->where('membership_id', $old->id)->delete();
                self::table('invitations')->where('apartment_id', $apt)->where('inviter_id', $user)
                    ->whereNull('accepted_by')->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            }
            $q->update($values);

            return $old->id;
        }

        return self::table('memberships')->insertGetId($values + ['apartment_id' => $apt, 'user_id' => $user, 'created_at' => now()]);
    }

    public static function allow(Request $r, string ...$roles): void
    {
        abort_unless(array_intersect(['super_admin', ...$roles], $r->attributes->get('crm_roles', [])), 403);
    }

    public static function membershipSnapshot(int $apartment, int $user): ?object
    {
        return self::table('memberships')->where('apartment_id', $apartment)->where('user_id', $user)
            ->first(['id','role','status','relationship','is_residing','starts_at','valid_until','added_by']);
    }

    public static function auditMembership(Request $r, string $action, int $id, int $apartment, int $user, ?object $before, array $extra = []): void
    {
        self::audit($r, $action, 'membership', $id, [
            'user_id'=>$user, 'user_name'=>DB::table('users')->where('id',$user)->value('name'),
            'apartment_id'=>$apartment, 'apartment_code'=>self::table('apartments')->where('id',$apartment)->value('code'),
            'before'=>$before, 'after'=>self::membershipSnapshot($apartment,$user),
        ] + $extra);
    }

    public static function householdView(?object $row): ?object
    {
        if ($row === null) return null;
        $copy = clone $row;
        unset($copy->phone_lookup_hash);
        return $copy;
    }

    public static function auditHousehold(Request $r, string $action, int $id, int $apartment, ?object $before, array $extra = []): void
    {
        $after = self::table('household_members')->find($id);
        self::audit($r, $action, 'household_member', $id, [
            'member_name'=>$after->name ?? $before?->name, 'apartment_id'=>$apartment,
            'apartment_code'=>self::table('apartments')->where('id',$apartment)->value('code'), 'before'=>self::householdView($before), 'after'=>self::householdView($after),
        ] + $extra);
    }

    public static function audit(Request $r, string $action, string $entity, int $id, array $context = []): void
    {
        if (ServiceRequests::enabled()) {
            $apartment = (int) ($context['apartment_id'] ?? 0);
            if ($apartment && $entity==='card' && $action==='card.requested' && self::systemActive() && self::table('apartments')->where('id',$apartment)->where('is_active',true)->exists()) {
                ServiceRequests::recordCard($r,self::cardRows()->where('minicrm_cards.id',$id)->first());
                return;
            }
            if ($apartment && $entity==='card' && in_array($action,['card.received','card.processing'],true) && self::systemActive() && self::table('apartments')->where('id',$apartment)->where('is_active',true)->exists()) {
                if (!self::table('service_requests')->where('reference','card:'.$id)->exists()) ServiceRequests::recordCard($r,self::cardRows()->where('minicrm_cards.id',$id)->first());
                ServiceRequests::record($r,'card:'.$id,'card_request',$apartment,$context+['action'=>$action]);
                return;
            }
            if ($apartment && $entity==='card' && ($context['before']['status'] ?? null)==='pending' && in_array($action,['card.active','card.rejected','card.revoked'],true)
                && self::table('service_requests')->where('reference','card:'.$id)->exists()) {
                ServiceRequests::record($r,'card:'.$id,'card_request',$apartment,$context + ['action'=>$action],$action==='card.active'?'approved':'rejected');
                return;
            }
            if ($apartment && $entity === 'verification' && str_starts_with($action,'verification.')) {
                ServiceRequests::record($r,'verification:'.$id,'verification',$apartment,$context + ['action'=>$action],match ($action) {
                    'verification.approved','verification.linked'=>'approved','verification.rejected'=>'rejected',default=>'pending',
                });
                return;
            }
            if ($apartment && $action === 'membership.updated'
                && self::systemActive() && self::table('apartments')->where('id',$apartment)->where('is_active',true)->exists()) {
                ServiceRequests::record($r,'change:'.\Illuminate\Support\Str::uuid(),'member_change',$apartment,$context + ['action'=>$action,'entity_id'=>$id], 'approved');
                return;
            }
            if ($apartment && $action === 'membership.verified' && isset($context['verification_id'])) {
                // The verification request owns the decision; avoid a duplicate audit entry.
                return;
            }
            if ($apartment && in_array($action,['membership.checked_out','household.checked_out'],true)) {
                $history = (int) ($context['history_id'] ?? 0);
                ServiceRequests::record($r,'checkout:'.$history,'member_removal',$apartment,$context + ['action'=>$action], 'approved');
                return;
            }
        }
        $context += ['actor_name'=>$r->attributes->get('crm_actor_name'), 'actor_roles'=>$r->attributes->get('crm_roles', []), 'actor_apartment_role'=>$r->attributes->get('crm_actor_apartment_role')];
        self::table('audit_logs')->insert(['actor' => $r->attributes->get('crm_actor'), 'action' => $action, 'entity' => $entity, 'entity_id' => $id, 'context' => json_encode($context, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    // Prevent existing identity reconciliation from moving login away from CRM data.
    public static function protectsUser(int $id): bool
    {
        if (! Schema::hasTable('minicrm_memberships')) {
            return false;
        }
        foreach (['memberships', 'staff', 'group_users', 'verifications'] as $table) {
            if (self::table($table)->where('user_id', $id)->exists()) {
                return true;
            }
        }
        if (Schema::hasTable('minicrm_voting_participations') && self::table('voting_participations')->where('voter_id',$id)
            ->whereIn('session_id',self::table('voting_sessions')->where('vote_unit','user')->select('id'))->exists()) return true;

        return false;
    }
}
