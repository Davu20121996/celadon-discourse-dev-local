<?php

namespace App\Services;

use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class DiscoursePublicReader
{
    public function fetch(string $baseUrl, string $path): array
    {
        abort_unless(ServiceConnection::validHttpsOrigin($baseUrl), 503);

        return Cache::remember('forum-public:'.hash('sha256', $baseUrl.$path), 30, function () use ($baseUrl, $path): array {
            try {
                $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5)
                    ->get(rtrim($baseUrl, '/').$path);
            } catch (ConnectionException) {
                abort(503);
            }

            abort_if($response->redirect() || in_array($response->status(), [401, 403, 404], true), 404);
            $data = $response->json();
            abort_unless($response->ok() && is_array($data), 503);

            return $data;
        });
    }

    public function topic(string $baseUrl, string $id): array
    {
        $topic = $this->fetch($baseUrl, '/t/'.$id.'.json');
        abort_unless($this->canPreview($topic) && (string) $topic['id'] === $id, 404);

        return $topic;
    }

    public function firstPost(array $topic): ?array
    {
        $posts = $topic['post_stream']['posts'] ?? [];

        return collect(is_array($posts) ? $posts : [])->first(fn ($post) => is_array($post)
            && (int) ($post['post_number'] ?? 0) === 1);
    }

    public function canPreview(array $topic): bool
    {
        $id = $topic['id'] ?? null;

        return (is_int($id) || is_string($id)) && preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $id)
            && is_string($topic['title'] ?? null) && ($topic['visible'] ?? true) !== false
            && ($topic['archetype'] ?? null) !== 'private_message';
    }
}
