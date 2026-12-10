<?php

namespace App\Services;

use App\Exceptions\ForumDeliveryException;
use App\Models\ExternalIdentity;
use App\Models\ForumInteraction;
use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

final class DiscourseInteractionDelivery
{
    public function __construct(
        private readonly DiscourseUserDirectory $directory,
        private readonly DiscoursePublicReader $reader,
    ) {}

    public function forum(): string
    {
        $forum = $this->directory->baseUrl();
        abort_unless($forum !== null && $forum === rtrim(DiscourseMiniAppSettings::current()['base_url'], '/'), 503,
            'Chưa cấu hình cùng một địa chỉ cho API Discourse và Mini App.');

        return $forum;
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
        $actor = $this->directory->findByExternalId($identity->user->bridge_subject);
        if (self::id($actor['id'] ?? null) !== $entry->discourse_user_id || ($actor['active'] ?? true) === false) {
            throw new ForumDeliveryException('account_required');
        }

        $topic = $this->reader->topic($forum, $entry->topic_id);
        if (self::id($this->reader->firstPost($topic)['id'] ?? null) !== $entry->first_post_id) {
            throw new ForumDeliveryException('topic_unavailable');
        }

        $key = config('services.discourse.interactions_api_key') ?: ServiceConnection::settings('discourse')['credentials']['api_key'];
        $client = Http::baseUrl($forum)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
            ->withHeaders(['Api-Key' => $key, 'Api-Username' => $actor['username']]);

        return $entry->kind === 'heart' ? $this->heart($client, $entry) : $this->comment($client, $entry);
    }

    private function heart(PendingRequest $client, ForumInteraction $entry): array
    {
        $path = '/posts/'.$entry->first_post_id.'.json';
        $post = $this->request($client, 'GET', $path);
        if (self::id($post['id'] ?? null) !== $entry->first_post_id
            || self::id($post['topic_id'] ?? null) !== $entry->topic_id) {
            throw new ForumDeliveryException('topic_unavailable');
        }

        if (! $this->hasHeart($post)) {
            try {
                $updated = $this->request($client, 'POST', '/post_actions.json', ['json' => [
                    'id' => (int) $entry->first_post_id, 'post_action_type_id' => 2,
                ]]);
                if (self::id($updated['id'] ?? null) !== $entry->first_post_id) {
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

    private function comment(PendingRequest $client, ForumInteraction $entry): array
    {
        $topicPath = '/t/'.$entry->topic_id;
        $marker = '<!-- miniapp:'.$entry->id.' -->';
        $topic = $this->request($client, 'GET', $topicPath.'.json');
        $stream = $topic['post_stream']['stream'] ?? null;
        if (! is_array($stream) || ! in_array($entry->first_post_id, array_map([self::class, 'id'], $stream), true)) {
            throw new ForumDeliveryException('topic_unavailable');
        }

        if ($entry->after_post_id !== null) {
            $later = array_values(array_filter($stream, fn ($id) => (int) $id > (int) $entry->after_post_id));
            foreach (array_chunk(array_slice($later, 0, 80), 20) as $batch) {
                $result = $this->request($client, 'GET', $topicPath.'/posts.json', [
                    'query' => ['post_ids' => $batch, 'include_raw' => 'true'],
                ]);
                foreach ($result['post_stream']['posts'] ?? [] as $post) {
                    if (self::id($post['user_id'] ?? null) === $entry->discourse_user_id
                        && str_ends_with(trim((string) ($post['raw'] ?? '')), $marker)
                        && ($id = self::id($post['id'] ?? null)) !== null) {
                        return ['sent', $id];
                    }
                }
            }

            throw new ForumDeliveryException('delivery_unconfirmed', retryable: true);
        }

        // Save the point of comparison before making a write that can time out after committing.
        $entry->update(['after_post_id' => (string) max(array_map('intval', $stream))]);
        try {
            $post = $this->request($client, 'POST', '/posts.json', ['json' => [
                'topic_id' => (int) $entry->topic_id, 'raw' => $entry->body."\n\n".$marker,
            ]]);
        } catch (ForumDeliveryException $error) {
            if ($error->getMessage() === 'http_429') {
                $entry->update(['after_post_id' => null]);
            }
            throw $error;
        }

        if (($post['action'] ?? null) === 'enqueued') {
            return ['moderation', null];
        }
        $postId = self::id($post['id'] ?? null);
        if ($postId === null || self::id($post['topic_id'] ?? null) !== $entry->topic_id
            || self::id($post['user_id'] ?? null) !== $entry->discourse_user_id) {
            throw new ForumDeliveryException('delivery_unconfirmed', retryable: true);
        }

        return ['sent', $postId];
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
            throw new ForumDeliveryException('http_'.$status, retryable: $status === 429 || $status >= 500);
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new ForumDeliveryException('invalid_response', retryable: true);
        }

        return $data;
    }

    public static function id(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $value)
            && filter_var($value, FILTER_VALIDATE_INT) !== false ? (string) $value : null;
    }
}
