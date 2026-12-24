<?php
namespace App\MiniCrm\Services;

use Illuminate\Support\Facades\DB;

final class CardPolicy
{
    // Pending and locked physical cards reserve capacity. Lost/revoked/rejected
    // release the slot. An expired but not revoked physical card reserves it.
    public const RESERVED = ['pending','active','locked'];
    public static function limit(object $a): int { return (int)$a->bedrooms===2 ? 4 : 7; }
    public static function counts(int $apartment): array
    {
        $a=Crm::apartment($apartment);
        $n=Crm::cardRows()->where('apartment.id',$apartment)->whereIn('minicrm_cards.type',['resident','motorcycle'])
            ->whereIn('minicrm_cards.status',self::RESERVED)->count();
        return ['used'=>$n,'limit'=>self::limit($a),'available'=>max(0,self::limit($a)-$n)];
    }
    public static function parking(int $apartment): array
    {
        return Crm::table('parking_spaces')->where('apartment_id',$apartment)->orderBy('code')->get()->map(function($space){
            $used=Crm::table('cards')->where('parking_space_id',$space->id)->whereIn('status',self::RESERVED)->count();
            return (array)$space+['used'=>$used,'limit'=>2,'available'=>max(0,2-$used)];
        })->all();
    }
    // Must be called under the apartment write lock. Existing physical cards
    // may remain over quota; no new reservation can exceed the cap.
    public static function assertCapacity(object $a,string $type,?int $spaceId): ?object
    {
        if ($type!=='car') {
            abort_if(self::counts($a->id)['available']===0,409,'card_quota_reached');
            return null;
        }
        $space=Crm::table('parking_spaces')->where('id',$spaceId)->where('apartment_id',$a->id)->lockForUpdate()->first();
        abort_unless($space,422,'parking_space_required');
        abort_if(Crm::table('cards')->where('parking_space_id',$space->id)->whereIn('status',self::RESERVED)->count()>=2,409,'parking_card_quota_reached');
        return $space;
    }
}
