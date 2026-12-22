<?php

namespace App\MiniCrm\Services;

use Illuminate\Support\Facades\DB;

final class Voting
{
    public static function open(object $session): bool
    {
        return now()->gte($session->opens_at) && (! $session->closes_at || now()->lt($session->closes_at));
    }

    public static function members(object $session)
    {
        return Crm::operationalMemberships()->whereIn('role', $session->vote_unit === 'apartment' ? Crm::MANAGERS : Crm::ROLES);
    }

    public static function participants(int $session)
    {
        return Crm::table('voting_participations')->where('session_id', $session);
    }

    public static function zaloUsers()
    {
        $q = DB::table('external_identities')->where('provider','zalo')->where('app_scope',config('bridge.zalo.miniapp_app_scope'))->select('user_id')->distinct();
        return Crm::systemActive() ? $q : $q->whereRaw('1 = 0');
    }

    public static function stats(object $session, bool $results = false): array
    {
        $voted = self::participants($session->id)->count();
        $column = $session->vote_unit === 'apartment' ? 'apartment_id' : 'user_id';
        $eligibleUnits = $session->type && $session->vote_unit === 'user' ? self::zaloUsers() : self::members($session);
        // Keep previously valid ballots counted even if a membership is later revoked.
        $eligible = $session->eligible_at_close ?? ($voted + $eligibleUnits
            ->whereNotIn($column, self::participants($session->id)->select('voter_id'))->distinct()->count($column));
        $data = ['eligible_count' => (int) $eligible, 'voted_count' => $voted, 'remaining_count' => max(0, $eligible - $voted)];
        if ($results) {
            $counts = Crm::table('voting_ballots')->where('session_id', $session->id)->select('option_id')
                ->selectRaw('count(*) as total')->groupBy('option_id')->pluck('total', 'option_id');
            $data['options'] = self::options($session->id)->map(fn ($o) => (array) $o + ['votes' => (int) ($counts[$o->id] ?? 0)]);
        }
        return $data;
    }

    public static function options(int $session)
    {
        return Crm::table('voting_options')->where('session_id', $session)->orderBy('position')->get(['id', 'label', 'description']);
    }

    public static function residentView(object $session, int $user): array
    {
        $members = self::members($session)->where('user_id', $user);
        $voted = self::participants($session->id);
        $units = $session->vote_unit === 'apartment'
            ? Crm::table('apartments')->whereIn('id', $members->select('apartment_id'))->orderBy('code')->get(['id', 'code'])
            : (($session->type || $members->exists()) ? collect([(object) ['id' => $user, 'code' => null]]) : collect());
        $submitted = $voted->whereIn('voter_id', $units->pluck('id'))->pluck('voter_id')->all();
        $view = (array) $session + ['options' => self::options($session->id), 'is_open' => self::open($session),
            'units' => $units->map(fn ($unit) => ['id' => $unit->id, 'code' => $unit->code, 'has_voted' => in_array((int) $unit->id, array_map('intval', $submitted), true)])];
        if ($session->published_at) $view['results'] = self::stats($session, true);
        return $view;
    }
}
