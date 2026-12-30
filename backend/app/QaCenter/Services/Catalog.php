<?php

namespace App\QaCenter\Services;

final class Catalog
{
    public static function all(): array
    {
        return array_merge(
            json_decode(file_get_contents(__DIR__.'/../Data/cases.json'), true, 512, JSON_THROW_ON_ERROR),
            json_decode(file_get_contents(__DIR__.'/../Data/release.json'), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public static function screens(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Data/screens.json'),true,512,JSON_THROW_ON_ERROR);
    }

    public static function screenCoverage(iterable $runCases): array
    {
        $byKey = collect($runCases)->keyBy('case_key');
        return array_map(function ($screen) use ($byKey) {
            $selected = collect($screen['cases'])->map(fn($id)=>$byKey->get($id))->filter()->values();
            return $screen+['selected'=>$selected,'missing'=>count($screen['cases'])-$selected->count(),
                'pass'=>$selected->where('status','pass')->count(),'fail'=>$selected->where('status','fail')->count(),
                'untested'=>$selected->where('status','untested')->count(), 'blocked'=>$selected->where('status','blocked')->count(),
                'na'=>$selected->where('status','na')->count()];
        },self::screens());
    }

    public static function selected(string $scope, array $modules = []): array
    {
        return array_values(array_filter(self::all(), fn (array $case) =>
            (match ($scope) {
                'all' => true,
                'legacy' => $case['legacy'],
                'ui' => str_starts_with($case['key'], 'UI-'),
                'release-miniapp' => str_starts_with($case['key'], 'REL-M-'),
                'release-admin' => str_starts_with($case['key'], 'REL-A-'),
                'current' => !$case['legacy'],
                default => false,
            })
            && (! $modules || in_array($case['module'], $modules, true))));
    }

    public static function releasePlans(): array
    {
        return array_map(function ($scope) {
            $cases = self::selected($scope);
            return ['scope'=>$scope,'count'=>count($cases),'minutes'=>array_sum(array_column($cases,'minutes')),'cases'=>$cases];
        }, ['release-admin','release-miniapp']);
    }

    public static function steps(array $definition): array
    {
        return array_merge(['Đối chiếu đúng build, thiết bị, tài khoản QA và vai trò.'],
            preg_split('/;\s+/u', $definition['steps'], -1, PREG_SPLIT_NO_EMPTY),
            ['Quan sát UI thật, đối chiếu kết quả mong đợi và kiểm tra bổ sung API/GLPI nếu ca yêu cầu.']);
    }

    public static function targetLink(array $definition, array $links): ?string
    {
        $target = $definition['target'];
        $url = $links[$target] ?? null;
        if ($target !== 'admin' || !$url) return $url;
        if (in_array($definition['admin_route'] ?? '', ['dashboard','users','apartments','groups','tickets','helpdesk-categories','cards','voting','audit-logs'], true)) {
            return $url.'#/'.$definition['admin_route'];
        }
        $screen = mb_strtolower($definition['screen']);
        foreach (['audit'=>'audit-logs','người dùng'=>'users','nhóm'=>'groups','xác minh'=>'verifications','biểu quyết'=>'voting','căn hộ'=>'apartments','thẻ'=>'cards','ô xe'=>'cards'] as $label=>$hash) {
            if (str_contains($screen,$label)) return $url.'#/'.$hash;
        }
        return $url;
    }

    public static function links(): array
    {
        $safe = static function ($value): ?string {
            if (! is_string($value) || ! filter_var($value, FILTER_VALIDATE_URL)) return null;
            $parts = parse_url($value);
            return ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['pass']) ? $value : null;
        };
        return [
            'miniapp' => $safe(config('qa.miniapp_url')),
            'glpi' => $safe(config('qa.glpi_url')),
            'forum' => $safe(config('qa.forum_url')),
            'admin' => route('admin.minicrm', absolute: false),
            'campaigns' => route('admin.campaigns.index', absolute: false),
            'connections' => route('admin.index', absolute: false),
            'content' => route('admin.miniapp-content.edit', absolute: false),
            'documents' => route('admin.documents.index', absolute: false),
            'discourse-admins' => route('admin.discourse-admins', absolute: false),
            'forum-interactions' => route('admin.forum-interactions', absolute: false),
        ];
    }
}
