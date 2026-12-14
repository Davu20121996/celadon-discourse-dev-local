<?php

namespace App\Services;

use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class DiscourseCategoryDirectory
{
    public function load(string $forumUrl): array
    {
        $connection = ServiceConnection::settings('discourse');
        $apiUrl = rtrim($connection['base_url'], '/');
        $credentials = $connection['credentials'];

        if (! ServiceConnection::validBaseUrl($apiUrl) || blank($credentials['api_key'] ?? null)
            || blank($credentials['api_username'] ?? null)) {
            return ['error' => 'Lưu URL gốc, API Key và API Username trong mục kết nối Discourse để lấy danh sách chuyên mục.'];
        }

        $forumUrl = rtrim($forumUrl ?: $apiUrl, '/');
        if (! ServiceConnection::validHttpsOrigin($forumUrl)) {
            return ['error' => 'Lưu URL HTTPS của diễn đàn trong phần Discourse cho Mini App để tạo link chuyên mục.'];
        }

        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5)
                ->withHeaders(['Api-Key' => $credentials['api_key'], 'Api-Username' => $credentials['api_username']])
                ->get($apiUrl.'/site.json');
        } catch (ConnectionException) {
            return ['error' => 'Laravel chưa kết nối được với API Discourse. Kiểm tra lại URL gốc và kết nối mạng.'];
        }

        if (! $response->ok()) {
            return ['error' => 'Discourse trả HTTP '.$response->status().'. Kiểm tra lại URL gốc và quyền của API Key.'];
        }

        $rows = $response->json('categories');
        if (! is_array($rows)) {
            return ['error' => 'Discourse chưa trả danh sách chuyên mục hợp lệ.'];
        }

        return ['links' => $this->links($rows, $forumUrl)];
    }

    public function links(array $rows, string $forumUrl): array
    {
        $categories = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            if ((is_int($id) || is_string($id)) && preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $id)
                && is_string($row['slug'] ?? null) && is_string($row['name'] ?? null)) {
                $categories[$id] = $row;
            }
        }

        $links = [];
        foreach ($categories as $id => $category) {
            $slugs = [];
            $names = [];
            $restricted = false;
            $current = $id;
            while ((is_int($current) || is_string($current)) && isset($categories[$current]) && ! isset($slugs[$current])) {
                $row = $categories[$current];
                $restricted = $restricted || ($row['read_restricted'] ?? false);
                $slugs[$current] = rawurlencode($row['slug']);
                $names[] = $row['name'];
                $current = $row['parent_category_id'] ?? null;
            }
            if ($current !== null) {
                continue;
            }

            $path = DiscourseMiniAppSettings::categoryPath('/c/'.implode('/', array_reverse($slugs)).'/'.$id, $forumUrl);
            if ($path !== null) {
                $links[] = [
                    'id' => $id,
                    'name' => implode(' / ', array_reverse($names)),
                    'url' => $forumUrl.$path,
                    'restricted' => $restricted,
                    'lineage' => array_keys($slugs),
                ];
            }
        }

        return $links;
    }
}
