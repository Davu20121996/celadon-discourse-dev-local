<?php

namespace App\MiniCrm\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Checkout
{
    /** Called within a transaction. Apartment lock serializes member, vehicle and invitation writes. */
    public static function membership(Request $r, int $apartment, int $membership, bool $residentOnly, ?string $reason, bool $selfUnlink=false): int
    {
        $a = Crm::apartment($apartment,true);
        $query = Crm::table('memberships')->where('apartment_id',$apartment)->where('id',$membership);
        $m = (clone $query)->first();
        abort_unless($m,404);
        abort_if($residentOnly && $m->role !== 'resident',403);
        abort_if($m->status === 'revoked',409,'already_checked_out');
        abort_if($a->is_active && $m->role === 'owner',409,'apartment_owner_required');
        $cards = Crm::table('cards')->where('membership_id',$membership)->get();
        $history = self::record($r,$a,'membership',$m,DB::table('users')->where('id',$m->user_id)->value('name'),$cards,$reason);
        self::cancelCardRequests($r,$apartment,$cards,$reason);

        // Retain only a revoked membership tombstone for compatibility/legacy voting FK.
        $query->update(['status'=>'revoked','updated_at'=>now()]);
        Crm::table('cards')->where('membership_id',$membership)->delete();
        Crm::table('invitations')->where('apartment_id',$apartment)->where(fn ($q) => $q->where('inviter_id',$m->user_id)->orWhere('accepted_by',$m->user_id)->orWhere('target_user_id',$m->user_id))->delete();
        Crm::table('verifications')->where('apartment_id',$apartment)->where('user_id',$m->user_id)->delete();
        // Do not touch voting participation, ballots, or old voting eligibility records.
        Crm::auditMembership($r,$selfUnlink?'membership.self_unlinked':'membership.checked_out',$membership,$apartment,$m->user_id,(object) array_intersect_key((array) $m,array_flip(['id','role','status','relationship','is_residing','starts_at','valid_until'])),['history_id'=>$history,'cards_removed'=>$cards->count(),'reason'=>$reason]);
        if ($selfUnlink) ServiceRequests::record($r,'unlink:'.$history,'member_unlink',$apartment,[
            'history_id'=>$history,'user_id'=>$m->user_id,'role'=>$m->role,'reason'=>$reason,'apartment_code'=>$a->code,
        ],'approved');
        return $history;
    }

    public static function household(Request $r, int $apartment, int $id, ?string $reason): int
    {
        $a = Crm::apartment($apartment,true);
        $m = Crm::householdMembers($apartment)->where('id',$id)->first();
        abort_unless($m,404);
        $cards = Crm::table('cards')->where('household_member_id',$id)->get();
        $history = self::record($r,$a,'household',$m,$m->name,$cards,$reason);
        self::cancelCardRequests($r,$apartment,$cards,$reason);
        Crm::table('cards')->where('household_member_id',$id)->delete();
        Crm::table('household_members')->where('id',$id)->update(['status'=>'revoked','phone_lookup_hash'=>null,'updated_at'=>now()]);
        Crm::table('invitations')->where('apartment_id',$apartment)->where('household_member_id',$id)->whereNull('accepted_by')->whereNull('revoked_at')->update(['revoked_at'=>now(),'updated_at'=>now()]);
        Crm::auditHousehold($r,$m->invitation_expires_at ? 'invitation.revoked' : 'household.checked_out',$id,$apartment,$m,['history_id'=>$history,'reason'=>$reason]);
        return $history;
    }

    private static function record(Request $r, object $a, string $kind, object $m, string $name, $cards, ?string $reason): int
    {
        return Crm::table('checkout_history')->insertGetId(['apartment_id'=>$a->id,'apartment_code'=>$a->code,'source_kind'=>$kind,'source_id'=>$m->id,'user_id'=>$m->user_id ?? null,'member_name'=>mb_substr($name,0,200),'role'=>$m->role ?? null,'relationship'=>$m->relationship ?? null,'starts_at'=>$m->starts_at ?? $m->created_at,'valid_until'=>$m->valid_until ?? null,'checked_out_at'=>now(),'actor'=>$r->attributes->get('crm_actor'),'reason'=>$reason,'cards'=>json_encode($cards,JSON_THROW_ON_ERROR)]);
    }

    private static function cancelCardRequests(Request $r,int $apartment,$cards,?string $reason): void
    {
        foreach ($cards as $card) {
            if ($card->status==='pending' && Crm::table('service_requests')->where('reference','card:'.$card->id)->exists()) {
                ServiceRequests::record($r,'card:'.$card->id,'card_request',$apartment,['decision'=>'checkout_cancelled','reason'=>$reason],'rejected');
            }
        }
    }

    public static function view(object $row): object
    {
        $row->cards = json_decode($row->cards,true,512,JSON_THROW_ON_ERROR);
        $row->legacy = (bool) $row->legacy;
        return $row;
    }
}
