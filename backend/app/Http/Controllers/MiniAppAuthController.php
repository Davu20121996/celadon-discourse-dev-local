<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Models\DiscourseUserContact;
use App\Models\ExternalIdentity;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\AuthentikUserProvisioning;
use App\Services\DiscourseMiniAppSettings;
use App\Services\DiscourseUserDirectory;
use App\Services\IdentityLinkResult;
use App\Services\ZaloMiniAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

class MiniAppAuthController extends Controller
{
    public function __construct(
        private readonly ZaloMiniAppService $miniapp,
        private readonly AuditLogger $audit,
    ) {}

    public function session(Request $request, AuthentikUserProvisioning $provisioning, DiscourseUserDirectory $directory): JsonResponse
    {
        abort_if(config('bridge.mock_mode'), 404);
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
            'include_forum_profile' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $this->miniapp->authenticate($data['access_token'], identityOnly: true);
        } catch (ZaloUpstreamException) {
            $this->audit->log('miniapp.rejected', null, ['reason' => 'upstream']);

            return response()->json(['error' => 'invalid_credentials'], 401);
        }

        if ($provisioning->enabled()) {
            defer(fn () => $provisioning->ensureUser($result->user));
        }

        $state = ['verified' => true];
        if ($request->boolean('include_forum_profile')) {
            $forum = DiscourseMiniAppSettings::current()['base_url'];
            $state['forum_profile_available'] = $this->forumProvisioningContext($directory) !== null;
            $linked = DiscourseUserContact::query()->where('forum_key', hash('sha256', $forum))
                ->where('zalo_identity_id', $result->identity->id)->exists();
            $state['forum_profile'] = $linked ? [
                'display_name' => $result->user->name,
                'avatar' => $result->identity->avatar_url,
                'phone_verified' => $result->identity->phone_verified_at !== null,
            ] : null;
        }

        return response()->json($state)->header('Cache-Control', 'no-store');
    }

    /**
     * POST /api/v1/auth/zalo/miniapp
     *
     * Only server-verified identity is trusted. Any client-supplied user id,
     * name or phone is ignored.
     */
    public function store(Request $request, AuthentikUserProvisioning $provisioning, DiscourseUserDirectory $directory): JsonResponse
    {
        abort_if(config('bridge.mock_mode'), 404);
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
            'phone_token' => ['nullable', 'string', 'min:8', 'max:2048'],
            'forum_profile' => ['sometimes', 'boolean'],
        ]);
        $forumProfile = $request->boolean('forum_profile');
        $forumContext = $forumProfile ? $this->forumProvisioningContext($directory) : null;
        abort_if($forumProfile && $forumContext === null, 503, 'Chưa cấu hình đồng bộ hồ sơ qua DiscourseConnect.');

        try {
            $result = $this->miniapp->authenticate(
                $data['access_token'],
                $data['phone_token'] ?? null,
                includePicture: $forumProfile,
            );
        } catch (ZaloUpstreamException $e) {
            $this->audit->log('miniapp.rejected', null, ['reason' => 'upstream']);

            return response()->json([
                'error' => 'invalid_credentials',
                'message' => $e->getMessage(),
            ], 401);
        }

        if ($forumContext !== null) {
            $this->provisionForumProfile($result, $directory, $forumContext['forum'], $forumContext['secret']);
        }

        return response()->json([
            'data' => [
                'user_id' => $result->user->bridge_subject,
                'display_name' => $result->user->name,
                'app_scope' => $result->identity->app_scope,
                'external_subject' => $result->identity->external_subject,
                'phone_verified' => $result->identity->phone_verified_at !== null,
                'phone_masked' => $result->identity->phone_encrypted !== null
                    ? '••••••'.substr((string) $result->identity->phone_encrypted, -3)
                    : null,
                'created' => $result->created,
                ...($forumProfile ? ['forum_profile_synced' => true, 'avatar' => $result->identity->avatar_url] : []),
                'registration_complete' => true,
                'discourse_requires_authentik' => config('bridge.discourse.provision_via_api')
                    || config('bridge.discourse.use_native_oidc') || config('bridge.discourse.use_miniapp_zalo_session')
                    || config('bridge.discourse.require_authentik'),
                'discourse_provision_via_api' => config('bridge.discourse.provision_via_api'),
                'forum_email_verified' => $result->user->email_verified_at !== null,
                'authentik_synced' => $provisioning->enabled()
                    ? $provisioning->ensureUser($result->user)
                    : null,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    private function forumProvisioningContext(DiscourseUserDirectory $directory): ?array
    {
        $settings = DiscourseMiniAppSettings::current();
        $forum = $directory->baseUrl();

        return config('bridge.discourse.use_miniapp_zalo_session') && $forum !== null
            && DiscourseMiniAppSettings::connectCallback($settings) === $forum.'/session/sso_login'
            ? ['forum' => $forum, 'secret' => $settings['secret']] : null;
    }

    private function provisionForumProfile(IdentityLinkResult $result, DiscourseUserDirectory $directory, string $forum, string $secret): void
    {
        DB::transaction(function () use ($result, $directory, $forum, $secret): void {
            $identity = ExternalIdentity::query()->lockForUpdate()->find($result->identity->id);
            abort_unless($identity !== null && $identity->user_id === $result->user->id, 409,
                'Danh tính Zalo đã thay đổi. Hãy xác minh hồ sơ lại.');
            $user = User::query()->lockForUpdate()->findOrFail($identity->user_id);
            $discourseId = $directory->provisionVisitor($user, $secret, $identity->avatar_url);
            DiscourseUserContact::query()->updateOrCreate([
                'forum_key' => hash('sha256', $forum),
                'discourse_user_id' => $discourseId,
            ], ['zalo_identity_id' => $identity->id]);
            if ($user->forum_access_granted_at === null) {
                $user->forceFill(['forum_access_granted_at' => now()])->save();
            }
        }, 3);
    }
}
