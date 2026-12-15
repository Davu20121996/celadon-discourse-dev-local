<?php

namespace App\Http\Controllers;

use App\Services\DiscourseEmojiCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class ForumEmojiController extends Controller
{
    private const PAGE_SIZE = 56;

    public function __invoke(Request $request, DiscourseEmojiCatalog $catalog): JsonResponse
    {
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'group' => ['nullable', 'string', 'max:128'],
            'q' => ['nullable', 'string', 'max:64'],
        ]);
        $page = (int) ($input['page'] ?? 1);
        $group = $input['group'] ?? '';
        $term = DiscourseEmojiCatalog::searchable(trim($input['q'] ?? '', ': '));
        $key = hash('sha256', $catalog->forum());
        $query = DB::table('discourse_emojis')->where('forum_key', $key);
        $version = (clone $query)->value('version');
        if (! $version) {
            return response()->json(['error' => 'emoji_sync_pending'], 503)
                ->header('Retry-After', '60')->header('Cache-Control', 'no-store');
        }

        $prefix = 'emojis:'.$key.':'.$version;
        $groups = Cache::remember($prefix.':groups', 21600, fn () => (clone $query)
            ->where('version', $version)->groupBy('category')->orderByRaw('MIN(position)')
            ->pluck('category')->all());
        abort_if($group !== '' && ! in_array($group, $groups, true), 422);
        $read = function () use ($query, $group, $term, $page, $version) {
            $query->where('version', $version);
            if ($group !== '') {
                $query->where('category', $group);
            }
            if ($term !== '') {
                $query->whereRaw("search_name LIKE ? ESCAPE '!'", ['%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
            }
            $items = $query->orderBy('position')->offset(($page - 1) * self::PAGE_SIZE)
                ->limit(self::PAGE_SIZE + 1)->get(['name', 'url']);

            return ['items' => $items->take(self::PAGE_SIZE)->values()->all(), 'more' => $items->count() > self::PAGE_SIZE];
        };
        // Cache the finite category pages only. Free-text searches must not fill Redis.
        $result = $term === '' && $page <= 50
            ? Cache::remember($prefix.':'.hash('sha256', $group).':'.$page, 1800, $read) : $read();

        return response()->json(['version' => $version, 'groups' => $groups] + $result)
            ->header('Cache-Control', $term === '' ? 'public, max-age=300' : 'private, max-age=60');
    }
}
