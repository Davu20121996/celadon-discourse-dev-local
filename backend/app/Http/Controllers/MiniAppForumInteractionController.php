<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Exceptions\DiscourseApiAccessDenied;
use App\Jobs\DeliverForumInteraction;
use App\Models\ExternalIdentity;
use App\Models\ForumInteraction;
use App\Services\DiscourseInteractionDelivery;
use App\Services\DiscourseMiniAppSettings;
use App\Services\DiscoursePublicReader;
use App\Services\DiscourseUserDirectory;
use App\Services\DiscourseVisitorProvisioning;
use App\Services\MaintenanceCalendar;
use App\Services\IdentityLinkResult;
use App\Services\PublicForumContent;
use App\Services\ZaloMiniAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class MiniAppForumInteractionController extends Controller
{
    public function __construct(private readonly ZaloMiniAppService $miniapp) {}

    public function read(Request $request, string $resource, DiscourseVisitorProvisioning $visitors,
        DiscourseInteractionDelivery $delivery, DiscoursePublicReader $reader, DiscourseUserDirectory $directory): JsonResponse
    {
        $data = $request->validate([
            'category' => ['string', 'in:'.implode(',', DiscourseMiniAppSettings::categoryKeys())],
            'topic_id' => ['string', 'regex:/\A[1-9][0-9]{0,18}\z/'],
            'month' => ['string', 'date_format:Y-m'],
        ]);
        abort_if($resource === 'category' && ! isset($data['category']), 422);
        abort_if(in_array($resource, ['topic', 'comments'], true) && ! isset($data['topic_id']), 422);
        abort_if($resource === 'events' && ! isset($data['month']), 422);

        $resident = $this->resident($request);
        $review = $resource === 'category' && ($data['category'] ?? null) === 'review';
        if ($review && ! isset(DiscourseMiniAppSettings::current()['categories']['review'])) {
            return response()->json(['error' => 'forum_review_not_configured'], 404)->header('Cache-Control', 'private, no-store');
        }
        $forum = $delivery->forum();
        try {
            $account = $visitors->accountFor($resident->identity, $resident->user, $forum);
        } catch (DiscourseApiAccessDenied) {
            return response()->json(['error' => 'forum_api_denied'], 502)->header('Cache-Control', 'private, no-store');
        }
        if ($account === null || ($account['active'] ?? true) !== true) {
            return response()->json(['error' => 'forum_account_required'], 403)->header('Cache-Control', 'private, no-store');
        }
        // Public topics may be outside the configured private categories. Keep their
        // public comment cache, but check the current Zalo account before serving it.
        if ($resource === 'comments' && $request->boolean('public')) {
            $allowed = $delivery->canComment($forum, $data['topic_id'], $account);
            if ($allowed !== true) {
                return response()->json(['error' => $allowed === false ? 'forum_reply_forbidden' : 'forum_permission_unavailable'],
                    $allowed === false ? 403 : 503)->header('Cache-Control', 'private, no-store');
            }

            return (new PublicForumController($reader, new PublicForumContent($reader)))
                ->comments($request, $data['topic_id'])->header('Cache-Control', 'private, no-store');
        }
        try {
            $reader = $reader->forMember($forum, $account, $directory);
            $content = new PublicForumContent($reader);
            $controller = new PublicForumController($reader, $content);
            if ($resource === 'events') {
                $reader->requireMember();
            }
            $response = match ($resource) {
                'category' => $controller->category($request, $data['category']),
                'events' => response()->json((new MaintenanceCalendar($reader, $content))->month($data['month'])),
                'topic' => $controller->show($request, $data['topic_id']),
                'comments' => $controller->comments($request, $data['topic_id']),
            };
        } catch (HttpExceptionInterface $error) {
            $code = match (true) {
                $review && in_array($error->getStatusCode(), [403, 404], true) => 'forum_review_access_denied',
                $error->getMessage() === 'forum_actor_denied' => 'forum_actor_denied',
                default => 'forum_read_unavailable',
            };

            return response()->json(['error' => $code], $error->getStatusCode())->header('Cache-Control', 'private, no-store');
        }

        return $response->header('Cache-Control', 'private, no-store');
    }

    public function account(Request $request, DiscourseVisitorProvisioning $visitors, DiscourseInteractionDelivery $delivery): JsonResponse
    {
        $data = $request->validate(['topic_id' => ['nullable', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/']]);
        $topicId = DiscoursePublicReader::id($data['topic_id'] ?? null);
        $resident = $this->resident($request);
        $enrollment = config('bridge.discourse.provision_via_api') ? $visitors->latestAccountRequest($resident->identity) : null;
        $account = null;
        if ($enrollment === null || $enrollment->finished_at !== null) {
            try {
                $forum = $delivery->forum();
                $account = $topicId === null
                    ? $visitors->recentAccount($resident->identity, $resident->user, $forum)
                    : $visitors->accountFor($resident->identity, $resident->user, $forum);
            } catch (HttpExceptionInterface $error) {
                if ($enrollment?->status !== 'failed' || $error->getStatusCode() < 500) {
                    throw $error;
                }
                // Return the recorded failure so the Mini App can stop polling and offer a retry.
            }
        }

        $accountId = $this->accountId($account);

        return response()->json([
            'registered' => $accountId !== null,
            'account_inactive' => $account !== null && $accountId === null,
            'email_required' => false,
            'min_comment_length' => config('services.discourse.min_comment_length'),
            ...($topicId === null ? [] : [
                'can_comment' => $accountId === null ? null : $delivery->canComment($forum, $topicId, $account),
            ]),
            ...($enrollment === null ? [] : ['forum_enrollment' => $enrollment->publicStatus()]),
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $topic, DiscourseVisitorProvisioning $visitors,
        DiscourseInteractionDelivery $delivery): JsonResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'kind' => ['required', 'in:comment,heart'],
            'body' => ['nullable', 'prohibited_if:kind,heart', 'string', 'max:5000'],
            'images' => ['sometimes', 'prohibited_if:kind,heart', 'array', 'list', 'min:1', 'max:3'],
            'images.*' => ['bail', 'required', 'file', 'max:3072', 'mimes:jpg,jpeg,png,webp,gif', 'dimensions:max_width=8192,max_height=8192'],
            'reply_to_post_id' => ['nullable', 'prohibited_if:kind,heart', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/'],
        ]);
        $resident = $this->resident($request);
        $identityId = $resident->identity->id;
        $receipt = ['external_identity_id' => $identityId, 'request_id' => $data['request_id']];
        $existing = ForumInteraction::query()->where($receipt)->first();
        $replyTo = $data['reply_to_post_id'] ?? null;
        $this->verifyReceipt($existing, $topic, $data['kind'], $replyTo);
        if ($existing !== null) {
            return response()->json(['data' => $existing->publicStatus()], 202);
        }

        $minimum = config('services.discourse.min_comment_length');
        if ($data['kind'] === 'comment' && empty($data['images']) && mb_strlen($data['body'] ?? '') < $minimum) {
            return response()->json([
                'error' => 'forum_comment_too_short',
                'message' => 'Bình luận cần ít nhất '.$minimum.' ký tự.',
            ], 422);
        }

        $forum = $delivery->forum();
        $account = $visitors->accountFor($resident->identity, $resident->user, $forum);
        $accountId = $this->accountId($account);
        if ($accountId === null) {
            return response()->json(['error' => 'forum_account_required'], 409);
        }
        [$reader, $sourceTopic] = $delivery->readableTopic($forum, $topic, $account);
        $firstPostId = DiscoursePublicReader::id($reader->firstPost($sourceTopic)['id'] ?? null);
        abort_if($firstPostId === null, 404, 'Không tìm được bài viết gốc.');
        if ($data['kind'] === 'comment' && $reader->discussionClosed($sourceTopic)) {
            return response()->json(['error' => 'forum_topic_closed'], 409);
        }
        if ($data['kind'] === 'comment') {
            $allowed = $reader->isMember() ? $reader->replyPermission($sourceTopic)
                : $delivery->canComment($forum, $topic, $account);
            if ($allowed !== true) {
                return response()->json(['error' => $allowed === false ? 'forum_reply_forbidden' : 'forum_permission_unavailable'],
                    $allowed === false ? 403 : 503);
            }
        }
        if ($replyTo !== null) {
            $parent = $reader->replyTarget($forum, $sourceTopic, $replyTo);
            if ($parent === null) {
                return response()->json(['error' => 'forum_reply_target_unavailable'], 422);
            }
            if ((int) ($parent['reply_to_post_number'] ?? 0) > 1) {
                return response()->json([
                    'error' => 'forum_reply_target_unavailable',
                    'message' => 'Vui lòng trả lời trực tiếp bình luận cấp 1.',
                ], 422);
            }
        }

        $entry = DB::transaction(function () use ($receipt, $identityId, $resident, $forum, $accountId, $topic, $firstPostId, $replyTo, $data): ForumInteraction {
            $identity = ExternalIdentity::query()->where('user_id', $resident->user->id)->lockForUpdate()->find($identityId);
            abort_if($identity === null, 409, 'Danh tính Zalo đã thay đổi.');

            $entry = ForumInteraction::query()->firstOrCreate($receipt, [
                'forum_key' => hash('sha256', $forum), 'discourse_user_id' => $accountId,
                'topic_id' => $topic, 'first_post_id' => $firstPostId,
                'reply_to_post_id' => $replyTo,
                'kind' => $data['kind'], 'body' => $data['body'] ?? null,
            ]);
            $this->verifyReceipt($entry, $topic, $data['kind'], $replyTo);
            if ($entry->wasRecentlyCreated) {
                foreach ($data['images'] ?? [] as $position => $image) {
                    DB::table('forum_comment_images')->insert([
                        'interaction_id' => $entry->id, 'position' => $position,
                        'extension' => $image->extension(),
                        'content' => Crypt::encryptString($image->get()),
                    ]);
                }
                // The database job and its receipt commit together.
                Queue::connection('database')->push(new DeliverForumInteraction($entry->id), queue: ForumInteraction::QUEUE);
            }

            return $entry;
        }, 3);

        return response()->json(['data' => $entry->publicStatus()], 202);
    }

    public function status(Request $request, string $topic, DiscoursePublicReader $reader, PublicForumContent $content,
        DiscourseVisitorProvisioning $visitors, DiscourseInteractionDelivery $delivery): JsonResponse
    {
        $resident = $this->resident($request);
        $forum = rtrim(DiscourseMiniAppSettings::current()['base_url'], '/');
        $forumKey = hash('sha256', $forum);
        $rows = ForumInteraction::query()->where('external_identity_id', $resident->identity->id)
            ->where('forum_key', $forumKey)->where('topic_id', $topic)->latest()->orderByDesc('id')->limit(20)->get();

        $response = ['data' => $rows->map->publicStatus()];
        $watch = $request->validate(['watch' => ['sometimes', 'array', 'max:20'], 'watch.*' => ['uuid']]);
        $published = $rows->contains(fn ($row) => $row->kind === 'comment' && $row->status === 'sent'
            && (in_array($row->id, $watch['watch'] ?? [], true)
                || ($request->boolean('on_open') && $row->finished_at?->gt(now()->subSeconds(45)))));
        if ($published) {
            try {
                $account = $visitors->accountFor($resident->identity, $resident->user, $forum);
                if ($this->accountId($account) !== null && $delivery->canComment($forum, $topic, $account) === true) {
                    $response['discussion'] = $content->discussionPage($forum, $reader->topic($forum, $topic), null);
                }
            } catch (HttpExceptionInterface) {
                // A public read can lag a successful write. The receipt is still authoritative.
            }
        }

        return response()->json($response)->header('Cache-Control', 'no-store');
    }

    private function resident(Request $request): IdentityLinkResult
    {
        abort_if(config('bridge.mock_mode'), 404);
        $data = $request->validate(['access_token' => ['required', 'string', 'min:8', 'max:2048']]);
        $scope = config('bridge.zalo.miniapp_app_scope');
        $key = 'forum-resident:'.hash_hmac('sha256', $scope.'|'.$data['access_token'], config('app.key'));
        $binding = Cache::get($key);
        if ($binding !== null) {
            $identity = ExternalIdentity::query()->with('user')->where('provider', 'zalo')
                ->where('app_scope', $scope)->where('user_id', $binding['user'])->find($binding['id']);
            if ($identity?->user && hash_equals($binding['subject'], hash('sha256', $identity->external_subject))) {
                return new IdentityLinkResult($identity->user, $identity, false);
            }
        }
        try {
            $resident = $this->miniapp->authenticate($data['access_token'], identityOnly: true);
            Cache::put($key, ['id' => $resident->identity->id, 'user' => $resident->user->id,
                'subject' => hash('sha256', $resident->identity->external_subject)], 15);

            return $resident;
        } catch (ZaloUpstreamException) {
            abort(401, 'Không xác minh được danh tính Zalo.');
        }
    }

    private function accountId(?array $account): ?string
    {
        return ($account['active'] ?? true) === false ? null : DiscoursePublicReader::id($account['id'] ?? null);
    }

    private function verifyReceipt(?ForumInteraction $entry, string $topic, string $kind, ?string $replyTo): void
    {
        abort_if($entry !== null && ($entry->topic_id !== $topic || $entry->kind !== $kind || $entry->reply_to_post_id !== $replyTo),
            409, 'Mã yêu cầu đã được sử dụng.');
    }
}
