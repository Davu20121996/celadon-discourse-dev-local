<?php

namespace App\Services;

use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class DiscoursePublicReader
{
    public function fetch(string $baseUrl, string $path, bool $fresh = false): array
    {
        abort_unless(ServiceConnection::validHttpsOrigin($baseUrl), 503);
        $baseUrl = rtrim($baseUrl, '/');

        $load = function () use ($baseUrl, $path): array {
            try {
                $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5)
                    ->withHeaders(['Cache-Control' => 'no-cache'])
                    ->get($baseUrl.$path);
            } catch (ConnectionException) {
                abort(503);
            }

            abort_if($response->redirect() || in_array($response->status(), [401, 403, 404], true), 404);
            $data = $response->json();
            abort_unless($response->ok() && is_array($data), 503);

            return $data;
        };

        return $fresh ? $load() : Cache::remember('forum-public:'.hash('sha256', $baseUrl.$path), 30, $load);
    }

    public function topic(string $baseUrl, string $id, bool $fresh = false): array
    {
        $path = '/t/'.$id.'.json';
        $revisionKey = $this->topicRevisionKey($baseUrl, $id);
        $revision = Cache::get($revisionKey, 'initial');
        $key = $revisionKey.':'.$revision;
        $load = fn () => $this->fetch($baseUrl, $path, fresh: true);
        $topic = $fresh ? null : Cache::get($key);
        if ($topic === null) {
            try {
                $topic = Cache::lock($key.':lock', 8)->block(5, function () use ($key, $load, $fresh) {
                    return $fresh ? $load() : Cache::remember($key, 30, $load);
                });
            } catch (LockTimeoutException) {
                $topic = $load();
            }
        }
        abort_unless($this->canPreview($topic) && (string) $topic['id'] === $id, 404);
        if ($fresh) {
            Cache::put($key, $topic, 30);
        }

        return $topic;
    }

    public function firstPost(array $topic): ?array
    {
        $posts = $topic['post_stream']['posts'] ?? [];

        return collect(is_array($posts) ? $posts : [])->first(fn ($post) => is_array($post)
            && (int) ($post['post_number'] ?? 0) === 1);
    }

    public function postIds(array $topic): array
    {
        $stream = $topic['post_stream']['stream'] ?? [];

        return array_values(array_unique(array_filter(array_map([self::class, 'id'], is_array($stream) ? $stream : []))));
    }

    public function posts(string $baseUrl, array $topic, array $ids, bool $fresh = false): array
    {
        if ($ids === []) {
            return [];
        }

        $posts = $this->matchingPosts($topic['post_stream']['posts'] ?? [], (string) $topic['id'], $ids);
        if ($fresh || count($posts) !== count($ids)) {
            $path = '/t/'.$topic['id'].'/posts.json?'.self::postIdsQuery($ids);
            $response = $this->fetch($baseUrl, $path, $fresh);
            $rows = $response['post_stream']['posts'] ?? null;
            abort_unless(is_array($rows), 503);
            $posts = $this->matchingPosts($rows, (string) $topic['id'], $ids);
        }

        return array_values(array_filter(array_map(fn ($id) => $posts[$id] ?? null, $ids)));
    }

    public function replyTarget(string $baseUrl, array $topic, string $postId, bool $fresh = false): ?array
    {
        if (! in_array($postId, $this->postIds($topic), true)) {
            return null;
        }

        $post = $this->posts($baseUrl, $topic, [$postId], $fresh)[0] ?? null;

        return $post !== null && $this->isPublicComment($post) ? $post : null;
    }

    public function isPublicComment(array $post): bool
    {
        return (int) ($post['post_number'] ?? 0) > 1 && (int) ($post['post_type'] ?? 0) === 1
            && empty($post['hidden']) && empty($post['deleted_at']) && empty($post['user_deleted'])
            && is_string($post['cooked'] ?? null);
    }

    public function forgetTopic(string $baseUrl, string $topicId): void
    {
        // Requests already in flight can only populate the previous revision.
        Cache::put($this->topicRevisionKey($baseUrl, $topicId), (string) Str::uuid(), 3600);
    }

    private function topicRevisionKey(string $baseUrl, string $topicId): string
    {
        return 'forum-topic:'.hash('sha256', rtrim($baseUrl, '/').'/t/'.$topicId.'.json');
    }

    public function discussionClosed(array $topic): bool
    {
        return ($topic['closed'] ?? false) === true || ($topic['archived'] ?? false) === true;
    }

    public static function postIdsQuery(array $ids): string
    {
        return implode('&', array_map(fn ($id) => 'post_ids%5B%5D='.rawurlencode((string) $id), $ids));
    }

    public static function id(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $value)
            && filter_var($value, FILTER_VALIDATE_INT) !== false ? (string) $value : null;
    }

    private function matchingPosts(mixed $posts, string $topicId, array $ids): array
    {
        $matches = [];
        foreach (is_array($posts) ? $posts : [] as $post) {
            if (! is_array($post) || self::id($post['topic_id'] ?? null) !== $topicId) {
                continue;
            }
            $id = self::id($post['id'] ?? null);
            if ($id !== null && in_array($id, $ids, true)) {
                $matches[$id] = $post;
            }
        }

        return $matches;
    }

    public function canPreview(array $topic): bool
    {
        $id = $topic['id'] ?? null;

        return (is_int($id) || is_string($id)) && preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $id)
            && is_string($topic['title'] ?? null) && ($topic['visible'] ?? true) !== false
            && ($topic['archetype'] ?? null) !== 'private_message';
    }
}
