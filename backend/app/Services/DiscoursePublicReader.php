<?php

namespace App\Services;

use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class DiscoursePublicReader
{
    private ?string $actor = null;

    private ?\Closure $groupCheck = null;

    private array $membership = [];

    public function forMember(string $forum, ?array $account, DiscourseUserDirectory $directory): self
    {
        abort_unless($directory->baseUrl() === $forum && $forum === DiscourseMiniAppSettings::current()['base_url'], 503);
        $id = self::id($account['id'] ?? null);
        $username = $account['username'] ?? null;
        abort_unless($id && is_string($username) && filled($username) && ($account['active'] ?? true) === true, 403);

        $reader = new self();
        $reader->actor = $username;
        $reader->groupCheck = fn (array $names) => $directory->isMemberOfAny($id, $username,
            is_array($account['groups'] ?? null) ? $account['groups'] : null, $names);

        return $reader;
    }

    public function requireResident(): void
    {
        abort_unless($this->matchesGroup(false), 403, 'forum_group_required');
    }

    public function hasCommentGroup(array $topic): bool
    {
        // Use the category supplied by Discourse. A moved topic loses the visitor exception.
        $category = self::id($topic['category_id'] ?? null);
        $demo = $category !== null && $category === DiscourseMiniAppSettings::demoCategoryId()
            && ! in_array($category, DiscourseMiniAppSettings::memberCategoryIds(DiscourseMiniAppSettings::current()), true);

        return $this->matchesGroup($demo);
    }

    private function matchesGroup(bool $allowVisitor): bool
    {
        $names = [trim((string) config('services.discourse.resident_group'))];
        if ($allowVisitor) {
            $names[] = 'visitor';
        }

        // A positive Dev check must never count as proof of residency.
        return $this->membership[(int) $allowVisitor] ??= $this->groupCheck !== null && ($this->groupCheck)($names);
    }

    public function isMember(): bool
    {
        return $this->actor !== null;
    }

    public function fetch(string $baseUrl, string $path, bool $fresh = false): array
    {
        abort_unless(ServiceConnection::validHttpsOrigin($baseUrl), 503);
        $baseUrl = rtrim($baseUrl, '/');

        $load = function () use ($baseUrl, $path): array {
            $headers = ['Cache-Control' => 'no-cache'];
            if ($this->isMember()) {
                $key = config('services.discourse.interactions_api_key') ?: ServiceConnection::settings('discourse')['credentials']['api_key'];
                abort_unless(filled($key), 503);
                $headers += ['Api-Key' => $key, 'Api-Username' => $this->actor];
            }
            try {
                $response = DiscourseHttp::client($baseUrl)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5)
                    ->withHeaders($headers)->get($path);
            } catch (ConnectionException) {
                abort(503);
            }

            // An upstream 403 can be a rejected key or an ACL denial. Do not infer read-only access.
            if ($this->isMember() && ($response->unauthorized() || $response->forbidden())) {
                abort(404, 'forum_actor_denied');
            }
            abort_if($response->redirect() || in_array($response->status(), [401, 403, 404], true), 404);
            $data = $response->json();
            abort_unless($response->ok() && is_array($data), 503);

            return $data;
        };

        return ($fresh || $this->isMember()) ? $load() : Cache::remember('forum-public:'.hash('sha256', $baseUrl.$path), 30, $load);
    }

    public function topic(string $baseUrl, string $id, bool $fresh = false): array
    {
        $path = '/t/'.$id.'.json';
        $settings = DiscourseMiniAppSettings::current();
        $protectedIds = DiscourseMiniAppSettings::memberCategoryIds($settings);
        if ($this->isMember()) {
            $topic = $this->fetch($baseUrl, $path);
            $categoryId = self::id($topic['category_id'] ?? null);
            abort_unless($this->canPreview($topic) && (string) $topic['id'] === $id
                && in_array($categoryId, DiscourseMiniAppSettings::mappedCategoryIds($settings), true), 404);
            if (in_array($categoryId, $protectedIds, true)) {
                $this->requireResident();
            }

            return $topic;
        }
        $revisionKey = $this->topicRevisionKey($baseUrl, $id);
        $revision = Cache::get($revisionKey, 'initial');
        $key = $revisionKey.':'.$revision;
        $load = function () use ($baseUrl, $path, $id, $key, $protectedIds) {
            $topic = $this->fetch($baseUrl, $path, fresh: true);
            abort_unless($this->canPreview($topic) && (string) $topic['id'] === $id, 404);
            abort_if(in_array(self::id($topic['category_id'] ?? null), $protectedIds, true), 404);
            $topic['_snapshot'] = (string) Str::uuid();
            Cache::put($key, $topic, 30);

            return $topic;
        };
        $topic = $fresh ? null : Cache::get($key);
        if ($topic === null) {
            try {
                $topic = Cache::lock($key.':lock', 8)->block(5, function () use ($key, $load, $fresh) {
                    return $fresh ? $load() : Cache::get($key, $load);
                });
            } catch (LockTimeoutException) {
                abort(503);
            }
        }
        abort_unless($this->canPreview($topic) && (string) $topic['id'] === $id, 404);
        abort_if(in_array(self::id($topic['category_id'] ?? null), $protectedIds, true), 404);
        if (! $fresh) {
            // A guest snapshot may predate writes by either worker. Only IDs cross
            // from the authenticated write path. Content still requires a guest GET.
            $recent = Cache::get($revisionKey.':published', []);
            if ($recent) {
                $stream = $this->postIds($topic);
                $extra = array_diff(array_map('strval', array_keys($recent)), $stream);
                sort($extra, SORT_NUMERIC);
                $topic['post_stream']['stream'] = array_merge($stream, $extra);
            }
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

        $topicId = (string) $topic['id'];
        $posts = $fresh ? [] : $this->matchingPosts($topic['post_stream']['posts'] ?? [], $topicId, $ids);
        $missing = array_values(array_diff($ids, array_keys($posts)));
        if ($missing && $this->isMember()) {
            $path = '/t/'.$topicId.'/posts.json?'.self::postIdsQuery($missing);
            $posts += $this->matchingPosts($this->fetch($baseUrl, $path)['post_stream']['posts'] ?? [], $topicId, $missing);
        } elseif ($missing) {
            $prefix = $this->topicRevisionKey($baseUrl, $topicId).':post:'.($topic['_snapshot'] ?? 'initial').':';
            $load = function () use ($baseUrl, $topicId, $missing, $prefix, $fresh) {
                $found = [];
                if (! $fresh) {
                    $cached = Cache::many(array_map(fn ($id) => $prefix.$id, $missing));
                    $found = $this->matchingPosts($cached, $topicId, $missing);
                }
                $needed = array_values(array_diff($missing, array_keys($found)));
                if ($needed) {
                    $path = '/t/'.$topicId.'/posts.json?'.self::postIdsQuery($needed);
                    $rows = $this->fetch($baseUrl, $path, fresh: true)['post_stream']['posts'] ?? null;
                    abort_unless(is_array($rows), 503);
                    $updates = $this->matchingPosts($rows, $topicId, $needed);
                    $values = [];
                    foreach ($updates as $id => $post) {
                        $values[$prefix.$id] = $post;
                    }
                    if ($values) {
                        Cache::putMany($values, 30);
                    }
                    $found += $updates;
                }

                return $found;
            };
            try {
                $posts += Cache::lock($prefix.'lock:'.implode('-', $missing), 8)->block(5, $load);
            } catch (LockTimeoutException) {
                abort(503);
            }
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

    public function notePublishedPost(string $baseUrl, string $topicId, string $postId): void
    {
        $key = $this->topicRevisionKey($baseUrl, $topicId).':published';
        try {
            Cache::lock($key.':lock', 3)->block(1, function () use ($key, $postId) {
                $now = now()->timestamp;
                $recent = array_filter(Cache::get($key, []), fn ($at) => $at >= $now - 35);
                $recent[$postId] = $now;
                Cache::put($key, $recent, 36);
            });
        } catch (LockTimeoutException) {
            $this->forgetTopic($baseUrl, $topicId);
        }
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

    public function replyPermission(array $topic): ?bool
    {
        if ($this->discussionClosed($topic) || ! $this->hasCommentGroup($topic)) {
            return false;
        }
        $allowed = $topic['details']['can_create_post'] ?? null;

        return is_bool($allowed) ? $allowed : null;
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
