<?php

namespace App\Services;

use App\Models\ServiceConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class DiscourseEmojiCatalog
{
    public function forum(): string
    {
        $forum = rtrim(DiscourseMiniAppSettings::current()['base_url'], '/');
        if (! ServiceConnection::validHttpsOrigin($forum)) {
            throw new RuntimeException('Chưa cấu hình địa chỉ HTTPS của diễn đàn.');
        }

        return $forum;
    }

    public static function searchable(string $name): string
    {
        return str_replace('_', ' ', Str::lower(Str::ascii($name)));
    }

    public function sync(bool $ifDue = false): ?int
    {
        $forum = $this->forum();
        $key = hash('sha256', $forum);

        return Cache::lock('emoji-sync:'.$key, 60)->get(function () use ($forum, $key, $ifDue) {
            $catalog = DB::table('discourse_emojis')->where('forum_key', $key);
            if ($ifDue && $catalog->where('synced_at', '>', now()->subHours(6))->exists()) {
                return null;
            }

            // This catalog is public. Do not send a staff key or a resident identity.
            $response = DiscourseHttp::client($forum)->acceptJson()->connectTimeout(3)->timeout(15)->get('/emojis.json');
            $groups = $response->json();
            if (! $response->ok() || ! is_array($groups) || ! $groups || array_is_list($groups)) {
                throw new RuntimeException('Không đọc được danh mục emoji từ Discourse (HTTP '.$response->status().').');
            }

            $rows = [];
            $now = now();
            $version = substr(hash('sha256', $response->body()), 0, 32);
            foreach ($groups as $category => $items) {
                if (! is_array($items) || ! array_is_list($items) || blank($category) || mb_strlen((string) $category) > 128) {
                    throw new RuntimeException('Nhóm emoji không hợp lệ.');
                }
                foreach ($items as $item) {
                    $name = $item['name'] ?? null;
                    $url = $item['url'] ?? null;
                    if (! is_string($name) || ! preg_match('/\A[\p{L}\p{M}\p{N}_.+-]{1,128}\z/u', $name) || ! is_string($url)) {
                        throw new RuntimeException('Dữ liệu emoji không hợp lệ.');
                    }
                    if (isset($rows[$name])) {
                        continue;
                    }
                    if (str_starts_with($url, '//')) {
                        $url = 'https:'.$url;
                    } elseif (str_starts_with($url, '/')) {
                        $url = $forum.$url;
                    }
                    // Discourse uses Unicode filenames, including piñata.png.
                    $url = preg_replace_callback('/[^\x00-\x7f]+/', static fn ($m) => rawurlencode($m[0]), $url);
                    if (! str_starts_with($url, 'https://') || ! filter_var($url, FILTER_VALIDATE_URL)
                        || parse_url($url, PHP_URL_USER) !== null || str_contains($url, '\\')) {
                        throw new RuntimeException('Đường dẫn ảnh emoji không hợp lệ.');
                    }
                    $rows[$name] = [
                        'forum_key' => $key, 'category' => (string) $category, 'name' => $name,
                        'url' => $url, 'search_name' => self::searchable($name),
                        'tonable' => ($item['tonable'] ?? false) === true, 'animated' => ($item['animated'] ?? false) === true,
                        'position' => count($rows), 'version' => $version, 'synced_at' => $now,
                    ];
                }
            }
            if (! $rows) {
                throw new RuntimeException('Danh mục emoji trống.');
            }

            // Validate the entire response first. Readers keep the previous snapshot until commit.
            DB::transaction(function () use ($key, $rows) {
                DB::table('discourse_emojis')->where('forum_key', $key)->delete();
                foreach (array_chunk($rows, 90) as $batch) {
                    DB::table('discourse_emojis')->insert($batch);
                }
            });

            return count($rows);
        }) ?: null;
    }
}
