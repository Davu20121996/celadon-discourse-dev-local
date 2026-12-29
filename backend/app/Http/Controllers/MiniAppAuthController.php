<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Models\DiscourseUserContact;
use App\Models\ServiceAccountLink;
use App\Services\AuditLogger;
use App\Services\AuthentikUserProvisioning;
use App\Services\DiscourseMiniAppSettings;
use App\Services\DiscourseVisitorProvisioning;
use App\Services\ZaloMiniAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MiniAppAuthController extends Controller
{
    public function __construct(
        private readonly ZaloMiniAppService $miniapp,
        private readonly AuditLogger $audit,
    ) {}

    public function session(Request $request, DiscourseVisitorProvisioning $visitors, AuthentikUserProvisioning $provisioning): JsonResponse
    {
        abort_if(config('bridge.mock_mode'), 404);
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
            'include_forum_profile' => ['sometimes', 'boolean'],
            'reconcile_authentik' => ['sometimes', 'boolean'],
            'request_sync_notice' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $this->miniapp->authenticate($data['access_token'], identityOnly: true);
        } catch (ZaloUpstreamException) {
            $this->audit->log('miniapp.rejected', null, ['reason' => 'upstream']);

            return response()->json(['error' => 'invalid_credentials'], 401);
        }

        if ($request->boolean('reconcile_authentik') && $result->identity->forum_profile_synced_at !== null) {
            $provisioning->queueMiniAppAccount($result);
            if ($visitors->canAutoRefreshProfile($result->identity)) {
                try {
                    $profile = $this->miniapp->authenticate($data['access_token'], includePicture: true);
                    if ($profile->identity->is($result->identity) && $profile->identity->avatar_url !== null) {
                        $visitors->queueApiAccount($profile, automatic: true);
                        $result = $profile;
                    }
                } catch (ZaloUpstreamException|HttpExceptionInterface) {
                    $this->audit->log('miniapp.forum_profile_refresh_unavailable', $result->user);
                }
            }
        }

        $state = ['verified' => true];
        if ($request->boolean('include_forum_profile')) {
            $apiMode = config('bridge.discourse.provision_via_api');
            $settings = DiscourseMiniAppSettings::current();
            $forum = $settings['base_url'];
            $state['review_category_enabled'] = isset($settings['categories']['review']);
            $state['forum_profile_available'] = $apiMode || config('bridge.discourse.use_miniapp_zalo_session');
            $hasForumProfile = ($apiMode || $result->identity->forum_profile_synced_at !== null) && DiscourseUserContact::query()
                ->where('forum_key', hash('sha256', $forum))
                ->where('zalo_identity_id', $result->identity->id)
                ->exists();
            if ($apiMode && ! $hasForumProfile) {
                try {
                    $hasForumProfile = $visitors->recoverWebContact($result, $forum);
                } catch (HttpExceptionInterface $e) {
                    $this->audit->log('miniapp.web_link_unavailable', $result->user, ['status' => $e->getStatusCode()]);
                }
            }
            if (! $apiMode && ! $hasForumProfile && $state['forum_profile_available'] && $result->identity->forum_profile_synced_at !== null
                && $result->user->forum_access_granted_at !== null) {
                try {
                    $hasForumProfile = $visitors->recoverBrowserContact($result);
                } catch (HttpExceptionInterface) {
                    // The Discourse directory may be unavailable while the signed login remains usable.
                }
            }

            // Nếu đã từng sync nhưng Discourse user không còn tồn tại (bị xoá),
            // reset flag để user có thể đồng bộ lại từ đầu.
            if (! $apiMode && ! $hasForumProfile && $result->identity->forum_profile_synced_at !== null) {
                $result->identity->forceFill(['forum_profile_synced_at' => null])->save();
                $result->user->forceFill(['forum_access_granted_at' => null])->save();
            }

            if ($apiMode) {
                $state['forum_profile_api_mode'] = true;
                $state['forum_email_required'] = false;
                $state['forum_enrollment'] = $visitors->latestAccountRequest($result->identity)?->publicStatus();
            }
            if ($hasForumProfile && $request->boolean('request_sync_notice')
                && ($state['forum_enrollment']['status'] ?? 'ready') === 'ready') {
                $state['show_forum_sync_notice'] = ServiceAccountLink::query()->forAccount('discourse', $forum)
                    ->where('user_id', $result->user->id)->whereNotNull('profile_synced_at')
                    ->whereNull('profile_notice_sent_at')->update(['profile_notice_sent_at' => now()]) === 1;
            }

            $hasZaloProfile = $result->identity->forum_profile_synced_at !== null || $result->identity->avatar_url !== null;
            $sharedPhone = $result->identity->hasSharedMiniAppPhone();
            $profile = [
                'display_name' => $hasZaloProfile ? $result->user->name : ($hasForumProfile
                    ? ServiceAccountLink::forAccount('discourse', $forum)->where('user_id', $result->user->id)->value('remote_username')
                    : null),
                'avatar' => $result->identity->avatar_url,
                'phone_verified' => $sharedPhone,
                'phone_shared' => $sharedPhone,
                'phone_masked' => $sharedPhone ? $result->identity->maskedPhone() : null,
            ];
            $state['forum_profile'] = $hasForumProfile ? $profile : null;
            if (! $hasForumProfile && ($hasZaloProfile || $profile['phone_verified'])) {
                $state['zalo_profile'] = $profile;
            }
        }

        return response()->json($state)->header('Cache-Control', 'no-store');
    }

    /**
     * POST /api/v1/auth/zalo/miniapp
     *
     * Only server-verified identity is trusted. Any client-supplied user id,
     * name or phone is ignored.
     */
    public function store(Request $request, AuthentikUserProvisioning $provisioning, DiscourseVisitorProvisioning $visitors): JsonResponse
    {
        abort_if(config('bridge.mock_mode'), 404);
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
            'phone_token' => ['required_if:phone_only,true', 'nullable', 'string', 'min:8', 'max:2048'],
            'share_phone' => ['accepted_if:phone_only,true'],
            'phone_only' => ['sometimes', 'boolean', 'prohibited_if:forum_profile,true'],
            'forum_profile' => ['sometimes', 'boolean'],
        ]);
        $phoneOnly = $request->boolean('phone_only');
        $forumProfile = $request->boolean('forum_profile');
        $sharePhone = $request->boolean('share_phone');
        $phoneToken = $forumProfile && ! $sharePhone ? null : ($data['phone_token'] ?? null);
        $useZaloSession = config('bridge.discourse.use_miniapp_zalo_session');
        $apiMode = config('bridge.discourse.provision_via_api');
        if ($forumProfile && ! ($apiMode || $useZaloSession)) {
            return response()->json([
                'error' => 'forum_profile_unavailable',
                'message' => 'Máy chủ chưa bật đồng bộ hồ sơ Zalo với diễn đàn. Vui lòng báo Ban Quản trị.',
            ], 503)->header('Cache-Control', 'no-store');
        }

        try {
            $result = $this->miniapp->authenticate(
                $data['access_token'],
                $phoneToken,
                identityOnly: $phoneOnly,
                includePicture: $forumProfile,
                sharePhone: $phoneOnly || ($forumProfile && $sharePhone && $phoneToken !== null),
            );
        } catch (ZaloUpstreamException $e) {
            $this->audit->log('miniapp.rejected', null, ['reason' => 'upstream']);

            return response()->json([
                'error' => 'invalid_credentials',
                'message' => $e->getMessage(),
            ], 401)->header('Cache-Control', 'no-store');
        }

        if ($phoneOnly) {
            return response()->json([
                'data' => ['phone_verified' => true, 'phone_shared' => true, 'phone_masked' => $result->identity->maskedPhone()],
            ])->header('Cache-Control', 'no-store');
        }

        $authentikSynced = null;
        $forumError = null;
        $enrollment = null;
        $status = 200;
        if ($forumProfile) {
            $step = $apiMode ? 'discourse' : 'authentik';
            try {
                if ($apiMode) {
                    $enrollment = $visitors->queueApiAccount($result);
                    $provisioning->queueMiniAppAccount($result);
                    $status = 202;
                } else {
                    abort_unless($provisioning->enabled(), 503, 'Máy chủ chưa bật cấp tài khoản Authentik. Vui lòng báo Ban Quản trị.');
                    $authentikSynced = $provisioning->ensureUser($result->user, requireActive: true);
                    abort_unless($authentikSynced, 503, 'Authentik chưa xác nhận được tài khoản đang hoạt động. Vui lòng báo Ban Quản trị.');
                    $step = 'discourse';
                    $this->miniapp->recordForumProfileConsent($result);
                    $visitors->ensureVisitor($result, refreshAvatar: true);
                }
            } catch (HttpExceptionInterface $exception) {
                $status = $exception->getStatusCode();
                $forumError = $exception->getMessage();
                $this->audit->log('miniapp.forum_profile_failed', $result->user, ['step' => $step, 'status' => $status]);
            }
        } elseif (! $useZaloSession && $provisioning->enabled()) {
            $authentikSynced = $provisioning->ensureUser($result->user);
        }

        $showPhone = $forumProfile ? $result->identity->hasSharedMiniAppPhone() : $result->identity->phone_verified_at !== null;
        // The Zalo profile was saved. Keep the sync result in JSON when an
        // upstream service fails so gateways do not replace it with a 5xx page.
        $responseStatus = $status >= 500 ? 200 : $status;

        return response()->json([
            'data' => [
                'user_id' => $result->user->bridge_subject,
                'display_name' => $result->user->name,
                'app_scope' => $result->identity->app_scope,
                'external_subject' => $result->identity->external_subject,
                'phone_verified' => $showPhone,
                'phone_masked' => $forumProfile && ! $showPhone ? null : $result->identity->maskedPhone(),
                'created' => $result->created,
                ...($forumProfile ? [
                    'phone_shared' => $showPhone,
                    'forum_profile_synced' => $status === 200 && $forumError === null,
                    'forum_profile_error' => $forumError,
                    'avatar' => $result->identity->avatar_url,
                    ...($apiMode ? ['forum_enrollment' => $enrollment?->publicStatus()] : []),
                ] : []),
                'registration_complete' => true,
                'discourse_requires_authentik' => config('bridge.discourse.provision_via_api')
                    || config('bridge.discourse.use_native_oidc') || config('bridge.discourse.use_miniapp_zalo_session')
                    || config('bridge.discourse.require_authentik'),
                'discourse_provision_via_api' => config('bridge.discourse.provision_via_api'),
                'forum_email_verified' => $result->user->email_verified_at !== null,
                'authentik_synced' => $authentikSynced,
            ],
        ], $responseStatus)->header('Cache-Control', 'no-store');
    }
}
