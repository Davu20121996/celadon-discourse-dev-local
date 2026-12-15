<?php

namespace App\Services;

use App\Exceptions\ForumDeliveryException;
use App\Models\ExternalIdentity;
use App\Models\ForumInteraction;
use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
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

    /** @return array{DiscoursePublicReader, array, DiscoursePublicReader} Content reader, topic, linked user. */
    public function readableTopic(string $forum, string $topicId, array $account): array
    {
        $actor = $this->reader->forMember($forum, $account, $this->directory);
        try {
            return [$this->reader, $this->reader->topic($forum, $topicId), $actor];
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 404 || ! DiscourseMiniAppSettings::mappedCategoryIds(DiscourseMiniAppSettings::current())) {
                throw $error;
            }
        }
        return [$actor, $actor->topic($forum, $topicId), $actor];
    }

    public function canComment(string $forum, string $topicId, array $account): ?bool
    {
        try {
            [$reader, $topic, $actor] = $this->readableTopic($forum, $topicId, $account);
            if ($reader->discussionClosed($topic) || ! $actor->isResident()) {
                return false;
            }

            return $reader->isMember() ? $reader->replyPermission($topic)
                : $this->actorPermission($this->actorClient($forum, $account['username']), $topicId, $actor);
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

        [$reader, $topic, $actorReader] = $this->readableTopic($forum, $entry->topic_id, $actor);
        if (DiscoursePublicReader::id($this->reader->firstPost($topic)['id'] ?? null) !== $entry->first_post_id) {
            throw new ForumDeliveryException('topic_unavailable');
        }

        $client = $this->actorClient($forum, $actor['username']);

        if ($entry->kind === 'heart') {
            return $this->heart($client, $entry);
        }

        $result = $this->comment($client, $entry, $forum, $topic, $reader, $actorReader);
        if (! $reader->isMember() && $result[0] === 'sent') {
            $this->reader->notePublishedPost($forum, $entry->topic_id, $result[1]);
        }

        return $result;
    }

    private function actorClient(string $forum, string $username): PendingRequest
    {
        $key = config('services.discourse.interactions_api_key') ?: ServiceConnection::settings('discourse')['credentials']['api_key'];
        if (blank($key) || blank($username)) {
            throw new ForumDeliveryException('actor_unavailable');
        }

        return DiscourseHttp::client($forum)->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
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

    private function comment(PendingRequest $client, ForumInteraction $entry, string $forum, array $sourceTopic,
        DiscoursePublicReader $reader, DiscoursePublicReader $actor): array
    {
        $topicPath = '/t/'.$entry->topic_id;
        $marker = '<!-- miniapp:'.$entry->id.' -->';

        // Dùng lại publicTopic từ deliver() — đã verify first_post_id, không fetch lại
        $stream = $this->reader->postIds($sourceTopic);
        if (! in_array($entry->first_post_id, $stream, true)) {
            throw new ForumDeliveryException('topic_unavailable');
        }

        if ($entry->after_post_id !== null) {
            // Cần fetch topic mới nhất để tìm post vừa gửi — dùng reader cache
            $freshTopic = $reader->topic($forum, $entry->topic_id, fresh: true);
            $freshStream = $this->reader->postIds($freshTopic);
            $later = array_values(array_filter($freshStream, fn ($id) => (int) $id > (int) $entry->after_post_id));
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

        if ($this->reader->discussionClosed($sourceTopic)) {
            throw new ForumDeliveryException('topic_closed');
        }

        // Recheck the actor before uploads and writes. Member reads are already fresh and authenticated.
        $allowed = $reader->isMember() ? $reader->replyPermission($sourceTopic) : $this->actorPermission($client, $entry->topic_id, $actor);
        if ($allowed !== true) {
            throw new ForumDeliveryException($allowed === false ? 'comment_reply_forbidden' : 'comment_permission_unavailable');
        }

        $payload = ['topic_id' => (int) $entry->topic_id];
        if ($entry->reply_to_post_id !== null) {
            $parent = $reader->replyTarget($forum, $sourceTopic, $entry->reply_to_post_id, fresh: false);
            if ($parent === null || (int) ($parent['reply_to_post_number'] ?? 0) > 1) {
                throw new ForumDeliveryException('reply_target_unavailable');
            }
            $payload['reply_to_post_number'] = (int) $parent['post_number'];
        }

        $blocks = $this->uploadImages($client, $entry);
        if (filled($entry->body)) {
            array_unshift($blocks, $entry->body);
        }
        if (! $blocks) {
            throw new ForumDeliveryException('comment_too_short');
        }
        $payload['raw'] = implode("\n\n", $blocks)."\n\n".$marker;

        // Lưu điểm so sánh trước khi POST — tránh mất nếu POST timeout sau khi commit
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

        return ['sent', $postId];
    }

    private function uploadImages(PendingRequest $client, ForumInteraction $entry): array
    {
        $blocks = [];
        $images = DB::table('forum_comment_images')->where('interaction_id', $entry->id)->orderBy('position')->get();
        foreach ($images as $image) {
            $url = $image->short_url;
            if ($url === null) {
                $upload = (clone $client)->timeout(10)->attach('file', Crypt::decryptString($image->content),
                    'image-'.($image->position + 1).'.'.$image->extension);
                try {
                    $response = $upload->post('/uploads.json', ['upload_type' => 'composer']);
                } catch (ConnectionException) {
                    throw new ForumDeliveryException('image_upload_timeout', retryable: true);
                }
                if (! $response->successful()) {
                    if ($response->status() === 429) {
                        throw $this->rateLimit($response, 'image_upload_http_429');
                    }
                    throw new ForumDeliveryException('image_upload_http_'.$response->status(),
                        retryable: $response->serverError());
                }
                $url = $response->json('short_url');
                if (! is_string($url) || ! preg_match('~\Aupload://[a-zA-Z0-9_-]{1,160}\.(?:jpe?g|png|webp|gif)\z~i', $url)) {
                    throw new ForumDeliveryException('image_upload_invalid');
                }
                // Reuse the verified upload if a later image or the POST is rate limited.
                DB::table('forum_comment_images')->where('id', $image->id)->update(['short_url' => $url, 'content' => null]);
            }
            $blocks[] = '![Ảnh '.($image->position + 1).']('.$url.')';
        }

        return $blocks;
    }

    private function actorPermission(PendingRequest $client, string $topicId, DiscoursePublicReader $actor): ?bool
    {
        if (! $actor->isResident()) {
            return false;
        }
        $topic = $this->request($client, 'GET', '/t/'.$topicId.'.json');
        if (DiscoursePublicReader::id($topic['id'] ?? null) !== $topicId || ! $this->reader->canPreview($topic)) {
            throw new ForumDeliveryException('topic_unavailable');
        }

        return $actor->replyPermission($topic);
    }

    private function rateLimit(Response $response, string $reason): ForumDeliveryException
    {
        $header = trim($response->header('Retry-After'));
        $delay = is_numeric($header) ? (float) $header : 0;
        if ($header !== '' && ! is_numeric($header)) {
            $delay = (strtotime($header) ?: 0) - now()->timestamp;
        }
        $wait = $response->json('extras.wait_seconds') ?? $response->json('wait_seconds');
        $seconds = (int) ceil(max(0, $delay, is_numeric($wait) ? (float) $wait : 0));

        return new ForumDeliveryException($reason, retryable: true, retryAfter: $seconds ?: null);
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

            if ($status === 429) {
                throw $this->rateLimit($response, 'http_429');
            }
            throw new ForumDeliveryException('http_'.$status, retryable: $status >= 500);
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
