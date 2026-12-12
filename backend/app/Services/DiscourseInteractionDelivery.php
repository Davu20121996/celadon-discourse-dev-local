<?php

namespace App\Services;

use App\Exceptions\ForumDeliveryException;
use App\Models\ExternalIdentity;
use App\Models\ForumInteraction;
use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class DiscourseInteractionDelivery
{
    public function __construct(
        private readonly DiscourseUserDirectory $directory,
        private readonly DiscoursePublicReader $reader,
        private readonly DiscourseVisitorProvisioning $visitors,
    ) {}

    public function forum(): string
    {
        $forum = $this->directory->baseUrl();
        abort_unless($forum !== null && $forum === rtrim(DiscourseMiniAppSettings::current()['base_url'], '/'), 503,
            'Chưa cấu hình cùng một địa chỉ cho API Discourse và Mini App.');

        return $forum;
    }

    public function canComment(string $forum, string $topicId, string $username): ?bool
    {
        try {
            $this->reader->topic($forum, $topicId);
            $topic = $this->request($this->actorClient($forum, $username), 'GET', '/t/'.$topicId.'.json');

            return DiscoursePublicReader::id($topic['id'] ?? null) === $topicId ? $this->replyPermission($topic) : null;
        } catch (ForumDeliveryException|HttpExceptionInterface) {
            return null;
        }
    }

    public function deliver(ForumInteraction $entry): array
    {
        $forum = $this->forum();
        if (! hash_equals($entry->forum_key, hash('sha256', $forum))) {
            throw new ForumDeliveryException('forum_changed');
        }
        $identity = ExternalIdentity::query()->where('provider', 'zalo')
            ->where('app_scope', config('bridge.zalo.miniapp_app_scope'))->with('user')->find($entry->external_identity_id);
        if ($identity?->user === null) {
            throw new ForumDeliveryException('account_required');
        }
        $actor = $this->visitors->accountFor($identity, $identity->user, $forum);
        if (DiscoursePublicReader::id($actor['id'] ?? null) !== $entry->discourse_user_id || ($actor['active'] ?? true) === false) {
            throw new ForumDeliveryException('account_required');
        }

        $topic = $this->reader->topic($forum, $entry->topic_id);
        if (DiscoursePublicReader::id($this->reader->firstPost($topic)['id'] ?? null) !== $entry->first_post_id) {
            throw new ForumDeliveryException('topic_unavailable');
        }

        $client = $this->actorClient($forum, $actor['username']);

        if ($entry->kind === 'heart') {
            return $this->heart($client, $entry);
        }

        $result = $this->comment($client, $entry, $forum, $topic);
        if ($result[0] === 'sent') {
            $this->reader->forgetTopic($forum, $entry->topic_id);
        }

        return $result;
    }

    private function actorClient(string $forum, string $username): PendingRequest
    {
        $key = config('services.discourse.interactions_api_key') ?: ServiceConnection::settings('discourse')['credentials']['api_key'];

        return Http::baseUrl($forum)->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
            ->withHeaders(['Api-Key' => $key, 'Api-Username' => $username, 'Cache-Control' => 'no-cache']);
    }

    private function heart(PendingRequest $client, ForumInteraction $entry): array
    {
        $path = '/posts/'.$entry->first_post_id.'.json';
        $post = $this->request($client, 'GET', $path);
        if (DiscoursePublicReader::id($post['id'] ?? null) !== $entry->first_post_id
            || DiscoursePublicReader::id($post['topic_id'] ?? null) !== $entry->topic_id) {
            throw new ForumDeliveryException('topic_unavailable');
        }

        if (! $this->hasHeart($post)) {
            try {
                $updated = $this->request($client, 'POST', '/post_actions.json', ['json' => [
                    'id' => (int) $entry->first_post_id, 'post_action_type_id' => 2,
                ]]);
                if (DiscoursePublicReader::id($updated['id'] ?? null) !== $entry->first_post_id) {
                    throw new ForumDeliveryException('invalid_response', retryable: true);
                }
            } catch (ForumDeliveryException $error) {
                if (! in_array($error->getMessage(), ['http_409', 'http_422'], true)
                    || ! $this->hasHeart($this->request($client, 'GET', $path))) {
                    throw $error;
                }
            }
        }

        return ['sent', $entry->first_post_id];
    }

    private function hasHeart(array $post): bool
    {
        return collect($post['actions_summary'] ?? [])->contains(fn ($action) =>
            (int) ($action['id'] ?? 0) === 2 && ($action['acted'] ?? false) === true);
    }

    private function comment(PendingRequest $client, ForumInteraction $entry, string $forum, array $publicTopic): array
    {
        $topicPath = '/t/'.$entry->topic_id;
        $marker = '<!-- miniapp:'.$entry->id.' -->';

        // Use the resident's authenticated topic for permissions and the current post stream.
        $actorTopic = $this->request($client, 'GET', $topicPath.'.json');
        if (DiscoursePublicReader::id($actorTopic['id'] ?? null) !== $entry->topic_id) {
            throw new ForumDeliveryException('topic_unavailable');
        }
        $stream = $this->reader->postIds($actorTopic);
        if (! in_array($entry->first_post_id, $stream, true)) {
            throw new ForumDeliveryException('topic_unavailable');
        }

        if ($entry->after_post_id !== null) {
            $later = array_values(array_filter($stream, fn ($id) => (int) $id > (int) $entry->after_post_id));
            foreach (array_chunk(array_slice($later, 0, 80), 20) as $batch) {
                $result = $this->request($client, 'GET', $topicPath.'/posts.json', [
                    'query' => DiscoursePublicReader::postIdsQuery($batch).'&include_raw=true',
                ]);
                foreach ($result['post_stream']['posts'] ?? [] as $post) {
                    if (DiscoursePublicReader::id($post['user_id'] ?? null) === $entry->discourse_user_id
                        && str_ends_with(trim((string) ($post['raw'] ?? '')), $marker)
                        && ($id = DiscoursePublicReader::id($post['id'] ?? null)) !== null) {
                        return ['sent', $id];
                    }
                }
            }

            throw new ForumDeliveryException('delivery_unconfirmed', retryable: true);
        }

        if ($this->reader->discussionClosed($actorTopic)) {
            throw new ForumDeliveryException('topic_closed');
        }

        if ($this->replyPermission($actorTopic) === false) {
            throw new ForumDeliveryException('comment_reply_forbidden');
        }

        $payload = ['topic_id' => (int) $entry->topic_id, 'raw' => $entry->body."\n\n".$marker];
        if ($entry->reply_to_post_id !== null) {
            $parent = $this->reader->replyTarget($forum, $publicTopic, $entry->reply_to_post_id, fresh: true);
            if ($parent === null) {
                throw new ForumDeliveryException('reply_target_unavailable');
            }
            $payload['reply_to_post_number'] = (int) $parent['post_number'];
        }

        // Save the point of comparison before making a write that can time out after committing.
        $entry->update(['after_post_id' => (string) max(array_map('intval', $stream))]);
        try {
            $post = $this->request($client, 'POST', '/posts.json', ['json' => $payload]);
        } catch (ForumDeliveryException $error) {
            if ($error->getMessage() === 'http_429') {
                $entry->update(['after_post_id' => null]);
            }
            throw $error;
        }

        if (($post['action'] ?? null) === 'enqueued') {
            return ['moderation', null];
        }
        $postId = DiscoursePublicReader::id($post['id'] ?? null);
        if ($postId === null || DiscoursePublicReader::id($post['topic_id'] ?? null) !== $entry->topic_id
            || DiscoursePublicReader::id($post['user_id'] ?? null) !== $entry->discourse_user_id) {
            throw new ForumDeliveryException('delivery_unconfirmed', retryable: true);
        }

        if ($this->reader->isPublicComment($post)) {
            $replyNumber = DiscoursePublicReader::id($post['reply_to_post_number'] ?? null);
            Cache::put('forum-confirmed-comment:'.$entry->id, [
                'id' => $postId,
                'number' => (int) $post['post_number'],
                'author' => Str::limit((string) (($post['name'] ?? '') ?: ($post['username'] ?? '')), 100),
                'avatar' => null,
                'created_at' => is_string($post['created_at'] ?? null) ? $post['created_at'] : null,
                'body' => Str::limit(trim(html_entity_decode(strip_tags(
                    preg_replace('#<br\s*/?>|</(?:p|div|li)\s*>#i', "\n", $post['cooked']) ?? ''
                ), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 12000),
                'reply_to_number' => $replyNumber !== null ? (int) $replyNumber : null,
                'reply_to_username' => Str::limit((string) ($post['reply_to_user']['username'] ?? ''), 100),
            ], 60);
        }

        return ['sent', $postId];
    }

    private function replyPermission(array $topic): ?bool
    {
        // Discourse omits can_create_post when the authenticated user cannot reply.
        $details = $topic['details'] ?? null;

        return is_array($details) ? ($details['can_create_post'] ?? false) === true : null;
    }

    private function request(PendingRequest $client, string $method, string $path, array $options = []): array
    {
        try {
            $response = $client->send($method, $path, $options);
        } catch (ConnectionException) {
            throw new ForumDeliveryException('connection_error', retryable: true);
        }

        if (! $response->successful()) {
            $status = $response->status();
            if ($status === 422 && $method === 'POST' && $path === '/posts.json') {
                throw new ForumDeliveryException($this->commentRejection($response->json('errors')));
            }
            if ($response->unauthorized() || $response->forbidden()) {
                $keySource = config('services.discourse.interactions_api_key') ? 'interactions' : 'connection';

                throw new ForumDeliveryException("http_{$status} {$method} {$path} ({$keySource})");
            }

            throw new ForumDeliveryException('http_'.$status, retryable: $status === 429 || $status >= 500);
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new ForumDeliveryException('invalid_response', retryable: true);
        }

        return $data;
    }

    private function commentRejection(mixed $errors): string
    {
        foreach (is_array($errors) ? $errors : [$errors] as $error) {
            if (! is_string($error)) {
                continue;
            }
            $reason = mb_strtolower($error);
            if (Str::contains($reason, ['too similar to what you recently posted', 'you just posted that', 'quá giống', 'quá tương tự'])) {
                return 'comment_duplicate';
            }
            if (Str::contains($reason, ['too short', 'minimum is', 'quá ngắn'])) {
                return 'comment_too_short';
            }
            if (Str::contains($reason, ['maximum number of replies', 'too many replies', 'consecutive replies', 'số lượng trả lời tối đa', 'trả lời liên tiếp'])
                || (Str::contains($reason, ['new users', 'người dùng mới', 'thành viên mới'])
                    && Str::contains($reason, ['limited to', 'giới hạn'])
                    && Str::contains($reason, ['reply', 'replies', 'trả lời', 'phản hồi']))) {
                return 'comment_reply_limit';
            }
        }

        return 'comment_rejected_http_422';
    }
}
