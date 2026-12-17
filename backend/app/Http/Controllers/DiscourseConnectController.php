<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Models\DiscourseAdminRole;
use App\Models\DiscourseUserContact;
use App\Models\ExternalIdentity;
use App\Models\ServiceConnection;
use App\Models\User;
use App\Services\AuthentikWebLogin;
use App\Services\AuthentikUserProvisioning;
use App\Services\ZaloOAuthService;
use App\Services\DiscourseAccountProvisioning;
use App\Services\DiscourseHttp;
use App\Services\DiscourseMiniAppSettings;
use App\Services\DiscourseVisitorProvisioning;
use App\Services\MiniAppSso;
use App\Services\ZaloMiniAppService;
use App\Support\DiscourseConnectPayload;
use App\Support\Pkce;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class DiscourseConnectController extends Controller
{
    private const HANDOFF = 'bridge.discourse_miniapp';

    private ?array $settings = null;

    public function __construct(private readonly MiniAppSso $sso) {}

    public function issue(
        Request $request,
        ZaloMiniAppService $miniapp,
        DiscourseAccountProvisioning $discourseProvisioning,
    ): JsonResponse {
        $apiMode = config('bridge.discourse.provision_via_api');
        $nativeOidc = config('bridge.discourse.use_native_oidc');
        $useZaloSession = config('bridge.discourse.use_miniapp_zalo_session');
        $this->launchDestination();
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
            'return_path' => ['required', 'string', 'max:1024'],
            'topic_key' => ['sometimes', 'string', Rule::in(DiscourseMiniAppSettings::topicKeys())],
            'share_forum_profile' => ['sometimes', 'boolean'],
        ]);
        $path = $data['return_path'];
        $pathname = explode('?', $path, 2)[0];
        abort_unless(preg_match('#\A/(?!/)[A-Za-z0-9/_-]*\z#', $pathname)
            && ! preg_match('/[\x00-\x20\x7f\\\\#]/', $path), 422, 'Đường dẫn diễn đàn không hợp lệ.');

        $shareProfile = $useZaloSession && $request->boolean('share_forum_profile');
        try {
            $result = $miniapp->authenticate($data['access_token'], identityOnly: $useZaloSession && ! $shareProfile,
                includePicture: $shareProfile);
        } catch (ZaloUpstreamException) {
            return response()->json(['error' => 'invalid_credentials', 'message' => 'Không xác minh được danh tính Zalo.'], 401);
        }

        $key = $data['topic_key'] ?? '';
        if (in_array($key, DiscourseMiniAppSettings::categoryKeys(), true)) {
            $category = $this->settings()['categories'][$key] ?? null;
            $path = $category === null ? '/categories' : $category.'/l/latest';
        } elseif (($topic = $this->settings()['topics'][$key] ?? null) !== null) {
            $path = '/t/'.$topic;
        }

        if ($apiMode) {
            $user = $result->user;
            abort_unless($user->email_verified_at !== null && filter_var($user->email, FILTER_VALIDATE_EMAIL)
                && ! Str::endsWith(Str::lower($user->email), '.invalid'), 409, 'Hãy xác minh email để tạo tài khoản Discourse.');
            $this->sso->requireProvisionedAuthentik($user);
            abort_unless($discourseProvisioning->ensureUser($user), 503, 'Chưa cấp được tài khoản qua API Discourse.');
        } elseif ($useZaloSession) {
            if (! $shareProfile && $result->identity->forum_profile_synced_at === null) {
                return response()->json(['error' => 'forum_profile_consent_required'], 409);
            }
            try {
                $this->sso->requireProvisionedAuthentik($result->user, requireActive: true);
                if ($shareProfile) {
                    $miniapp->recordForumProfileConsent($result);
                }
            } catch (HttpExceptionInterface $error) {
                return response()->json(['error' => 'forum_login_failed', 'message' => $error->getMessage()], $error->getStatusCode());
            }
        } elseif (! $nativeOidc && config('bridge.discourse.require_authentik')) {
            $this->sso->requireAuthentik($result->user);
        }

        $ticket = $this->sso->issue('discourse', [
            'identity_id' => $result->identity->id,
            'return_path' => $path,
            'api_mode' => $apiMode,
            'native_oidc' => $nativeOidc,
            'zalo_session' => $useZaloSession,
        ]);

        $publicUrl = rtrim((string) config('app.url'), '/');
        $launchUrl = ServiceConnection::validHttpsOrigin($publicUrl)
            ? $publicUrl.route('auth.discourse.launch', absolute: false)
            : route('auth.discourse.launch');

        return response()->json([
            'launch_url' => $launchUrl.'#'.$ticket,
        ], 201);
    }

    public function launch(): Response
    {
        $this->launchDestination();
        $nonce = Pkce::token();

        return response()->view('miniapp-service-launch', [
            'cspNonce' => $nonce,
            'service' => 'Diễn đàn Diamond A6',
            'redeemRoute' => 'auth.discourse.redeem',
        ])->header(
            'Content-Security-Policy',
            "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'; base-uri 'none'; frame-ancestors 'none'",
        );
    }

    public function redeem(Request $request): RedirectResponse
    {
        $destination = $this->launchDestination();
        $data = $request->validate(['ticket' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{43}\z/']]);
        $handoff = $this->sso->redeem('discourse', $data['ticket']);
        $apiMode = config('bridge.discourse.provision_via_api');
        $nativeOidc = config('bridge.discourse.use_native_oidc');
        $useZaloSession = config('bridge.discourse.use_miniapp_zalo_session');
        abort_unless(($handoff['api_mode'] ?? false) === $apiMode && ($handoff['native_oidc'] ?? false) === $nativeOidc
            && ($handoff['zalo_session'] ?? false) === $useZaloSession, 410,
            'Cấu hình diễn đàn đã thay đổi. Hãy mở lại từ Mini App.');
        if ($apiMode) {
            return redirect()->away($destination.$handoff['return_path']);
        }

        if ($nativeOidc) {
            return $this->nativeLogin($request, $destination, $handoff);
        }

        $forum = Str::beforeLast($destination, '/session/sso_login');
        $entry = $forum.'/session/sso';
        if ($this->forumEndpointStatus($forum, '/session/sso') === 404) {
            abort_if($useZaloSession, 503, 'Diễn đàn chưa bật DiscourseConnect. Vui lòng liên hệ Ban Quản trị.');

            return $this->nativeLogin($request, $forum, $handoff);
        }

        $request->session()->forget('bridge.discourse_request');
        $request->session()->put(self::HANDOFF, [
            'identity_id' => $handoff['identity_id'],
            'zalo_session' => $useZaloSession,
            'expires_at' => now()->getTimestamp() + MiniAppSso::TICKET_TTL,
        ]);

        return redirect()->away($entry.'?'.http_build_query([
            'return_path' => $handoff['return_path'],
        ], '', '&', PHP_QUERY_RFC3986));
    }

    public function startZaloLogin(Request $request, AuthentikUserProvisioning $accounts, ZaloOAuthService $oauth, AuthentikWebLogin $authentik): RedirectResponse
    {
        $callback = $this->callback();
        abort_unless($accounts->enabled() && $oauth->isConfigured(), 503, 'Chưa cấu hình Zalo Web và cấp tài khoản Authentik.');
        abort_if(config('bridge.discourse.require_authentik') && ! ($authentik->enabled() && $authentik->configured()),
            503, 'Chưa cấu hình xác minh Authentik Web.');

        // Only the forum can issue the signed login challenge and set its browser cookie.
        $request->session()->forget([self::HANDOFF, 'bridge.discourse_request']);
        $request->session()->put('bridge.forum_zalo_start', [
            'callback' => $callback, 'expires_at' => now()->addMinutes(2)->timestamp,
        ]);

        return redirect()->away(Str::beforeLast($callback, '/session/sso_login').'/session/sso');
    }

    public function __invoke(Request $request, AuthentikWebLogin $authentik, DiscourseVisitorProvisioning $visitors, ZaloOAuthService $oauth): RedirectResponse
    {
        $callback = $this->callback();
        $secret = $this->settings()['secret'];
        $connectionBinding = hash_hmac('sha256', $callback, $secret);

        if ($request->hasAny(['sso', 'sig'])) {
            $payload = $request->query('sso');
            $signature = $request->query('sig');
            abort_unless(is_string($payload) && $payload !== '' && strlen($payload) <= 4096
                && is_string($signature) && $signature !== '', 400,
                'Yêu cầu đăng nhập từ Discourse chưa đầy đủ. Hãy mở lại diễn đàn từ Mini App hoặc nút Đăng nhập của Discourse.');
            abort_unless(hash_equals(hash_hmac('sha256', $payload, $secret), $signature), 400,
                'Không xác thực được chữ ký DiscourseConnect. Hãy kiểm tra khóa DiscourseConnect trên Laravel và Discourse.');

            $decoded = base64_decode($payload, true);
            abort_if($decoded === false, 400, 'Dữ liệu đăng nhập từ Discourse không hợp lệ. Hãy mở lại diễn đàn.');
            parse_str($decoded, $fields);
            $nonce = $fields['nonce'] ?? null;
            abort_unless(is_string($nonce) && $nonce !== '' && strlen($nonce) <= 256, 400,
                'Mã phiên DiscourseConnect không hợp lệ. Hãy mở lại diễn đàn.');
            abort_unless(($fields['return_sso_url'] ?? $callback) === $callback, 400,
                'Địa chỉ phản hồi DiscourseConnect không khớp. Hãy kiểm tra URL HTTPS của diễn đàn trong Admin Laravel.');

            $start = $request->session()->pull('bridge.forum_zalo_start');
            $webLogin = ($start['callback'] ?? null) === $callback && $start['expires_at'] > now()->timestamp
                && ! $request->session()->has(self::HANDOFF);
            $request->session()->put('bridge.discourse_request', [
                'web_login' => $webLogin ? Str::random(40) : null,
                'nonce' => $nonce,
                'connection_binding' => $connectionBinding,
                'expires_at' => now()->addMinutes(5)->timestamp,
            ]);
            if ($webLogin) {
                return redirect()->away($oauth->begin($request, '/auth/discourse',
                    forumLogin: $request->session()->get('bridge.discourse_request.web_login')));
            }
        }

        $pending = $request->session()->get('bridge.discourse_request');
        abort_unless(is_array($pending) && $pending['expires_at'] > now()->timestamp
            && ($pending['connection_binding'] ?? null) === $connectionBinding, 400,
            'Phiên DiscourseConnect đã hết hạn. Hãy đăng nhập lại từ Discourse.');

        $webUser = $this->sso->currentUser($request);
        $webLogin = isset($pending['web_login']);
        if ($webLogin) {
            abort_unless($webUser && ($pending['verified_subject'] ?? null) === $webUser->bridge_subject
                && ! $request->session()->has(self::HANDOFF), 409, 'Hãy đăng nhập lại từ diễn đàn.');
        }
        $handoff = $request->session()->pull(self::HANDOFF);
        $validHandoff = is_array($handoff) && $handoff['expires_at'] > now()->getTimestamp();
        $useZaloSession = config('bridge.discourse.use_miniapp_zalo_session');

        // A regular web session must still pass Authentik when that is required.
        $verifiedMiniApp = ! $webLogin && $useZaloSession && (
            ($validHandoff && ($handoff['zalo_session'] ?? false))
            || (! $validHandoff && $webUser !== null && ! config('bridge.discourse.require_authentik'))
        );

        if ($validHandoff) {
            $user = $this->sso->bindUser($request, $handoff['identity_id']);
        } elseif ($webUser !== null) {
            $user = $webUser;
        } elseif (config('bridge.discourse.require_authentik') && $authentik->enabled() && $authentik->configured()) {
            return redirect()->away($authentik->begin($request, null, checkSession: false, returnTo: '/auth/discourse'));
        } else {
            return redirect()->route('auth.zalo.redirect', ['redirect' => '/auth/discourse']);
        }

        $adminRole = DiscourseAdminRole::query()->where('forum_callback', $callback)
            ->where('user_id', $user->id)->value('enabled');
        if (($adminRole === true || (! $verifiedMiniApp && config('bridge.discourse.require_authentik')))
            && $request->session()->get('bridge.authentik_web_verified_user') !== $user->bridge_subject) {
            if ($webLogin) {
                // The Zalo callback already required an active provisioned account.
                abort_unless($authentik->enabled() && $authentik->configured(), 503, 'Chưa cấu hình xác minh Authentik Web.');
            } else {
                $this->sso->requireAuthentik($user);
            }

            return redirect()->away($authentik->begin($request, $user->bridge_subject, returnTo: '/auth/discourse'));
        }

        $request->session()->forget('bridge.discourse_request');
        $miniAppFields = [];
        if ($verifiedMiniApp) {
            // Lấy identity: ưu tiên từ handoff, fallback lấy identity mới nhất của user
            $identityId = $validHandoff ? ($handoff['identity_id'] ?? null) : null;
            $identity = $identityId
                ? ExternalIdentity::query()->where('user_id', $user->id)->whereNotNull('forum_profile_synced_at')->find($identityId)
                : ExternalIdentity::query()->where('user_id', $user->id)->where('app_scope', config('bridge.zalo.miniapp_app_scope'))
                    ->whereNotNull('forum_profile_synced_at')->latest('forum_profile_synced_at')->first();
            abort_if($identity === null, 410, 'Hãy xác thực lại hồ sơ Zalo trong Mini App.');
            $visitors->guardBrowserLogin($user);

            if ($identity->avatar_url !== null) {
                $miniAppFields['avatar_url'] = $identity->avatar_url;
            }
            $forumKey = hash('sha256', Str::beforeLast($callback, '/session/sso_login'));
            if ($user->forum_access_granted_at === null && ! DiscourseUserContact::query()->where('forum_key', $forumKey)
                ->where('zalo_identity_id', $identity->id)->exists()) {
                $miniAppFields['username'] = DiscourseConnectPayload::username($user->bridge_subject);
                $miniAppFields['add_groups'] = 'visitor';
            }
        }
        $user = $this->grantAccess($user);
        $fields = ['nonce' => $pending['nonce']] + DiscourseConnectPayload::profile($user) + $miniAppFields;
        if ($webLogin && isset($pending['avatar_url'])) {
            $fields['avatar_url'] = $pending['avatar_url'];
        }
        if ($adminRole !== null) {
            $fields['admin'] = $adminRole ? 'true' : 'false';
        }
        return redirect()->away($callback.'?'.http_build_query(
            DiscourseConnectPayload::sign($fields, $secret), '', '&', PHP_QUERY_RFC3986,
        ));
    }

    private function settings(): array
    {
        return $this->settings ??= DiscourseMiniAppSettings::current();
    }

    private function nativeLogin(Request $request, string $forum, array $handoff): RedirectResponse
    {
        $topic = $forum.$handoff['return_path'];
        $entry = $forum.'/auth/oidc';
        if ($this->forumEndpointStatus($forum, '/auth/oidc') === 404) {
            return redirect()->away($topic);
        }

        $this->sso->bindUser($request, $handoff['identity_id']);
        $request->session()->forget([self::HANDOFF, 'bridge.discourse_request']);

        return redirect()->away($entry.'?'.http_build_query(['origin' => $topic], '', '&', PHP_QUERY_RFC3986));
    }

    private function forumEndpointStatus(string $forum, string $path): int
    {
        return Cache::remember('discourse-auth-status:'.hash('sha256', $forum.$path), 60, function () use ($forum, $path): int {
            try {
                return DiscourseHttp::client($forum)->connectTimeout(2)->timeout(3)->get($path)->status();
            } catch (ConnectionException) {
                return 0;
            }
        });
    }

    private function launchDestination(): string
    {
        if (! config('bridge.discourse.provision_via_api') && ! config('bridge.discourse.use_native_oidc')) {
            return $this->callback();
        }

        abort_if(config('bridge.mock_mode'), 404);
        $baseUrl = $this->settings()['base_url'];
        abort_unless(ServiceConnection::validHttpsOrigin($baseUrl), 503, 'Chưa cấu hình địa chỉ diễn đàn.');

        return $baseUrl;
    }

    private function callback(): string
    {
        abort_if(config('bridge.mock_mode'), 404);
        $callback = DiscourseMiniAppSettings::connectCallback($this->settings());
        abort_if($callback === null, 503, 'DiscourseConnect chưa được cấu hình.');

        return $callback;
    }

    private function grantAccess(User $user): User
    {
        return DB::transaction(function () use ($user): User {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($lockedUser->bridge_subject !== null && $lockedUser->externalIdentities()->where('provider', 'zalo')->exists(),
                409, 'Danh tính Zalo đã được cập nhật. Hãy đăng nhập lại từ diễn đàn.');
            if ($lockedUser->forum_access_granted_at === null) {
                $lockedUser->forceFill(['forum_access_granted_at' => now()])->save();
            }

            return $lockedUser;
        }, 3);
    }
}

