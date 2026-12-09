<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Models\DiscourseAdminRole;
use App\Models\DiscourseUserContact;
use App\Models\ExternalIdentity;
use App\Models\ServiceConnection;
use App\Models\User;
use App\Services\AuthentikWebLogin;
use App\Services\DiscourseAccountProvisioning;
use App\Services\DiscourseMiniAppSettings;
use App\Services\DiscourseUserDirectory;
use App\Services\IdentityLinkResult;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class DiscourseConnectController extends Controller
{
    private const HANDOFF = 'bridge.discourse_miniapp';

    private ?array $settings = null;

    public function __construct(private readonly MiniAppSso $sso) {}

    public function issue(
        Request $request,
        ZaloMiniAppService $miniapp,
        DiscourseAccountProvisioning $discourseProvisioning,
        DiscourseUserDirectory $directory,
    ): JsonResponse {
        $apiMode = config('bridge.discourse.provision_via_api');
        $nativeOidc = config('bridge.discourse.use_native_oidc');
        $useZaloSession = config('bridge.discourse.use_miniapp_zalo_session');
        $this->launchDestination();
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
            'return_path' => ['required', 'string', 'max:1024'],
            'topic_key' => ['sometimes', 'string', Rule::in(DiscourseMiniAppSettings::topicKeys())],
        ]);
        $path = $data['return_path'];
        $pathname = explode('?', $path, 2)[0];
        abort_unless(preg_match('#\A/(?!/)[A-Za-z0-9/_-]*\z#', $pathname)
            && ! preg_match('/[\x00-\x20\x7f\\\\#]/', $path), 422, 'Đường dẫn diễn đàn không hợp lệ.');

        try {
            $result = $miniapp->authenticate($data['access_token'], identityOnly: $useZaloSession);
        } catch (ZaloUpstreamException) {
            abort(401, 'Không xác minh được danh tính Zalo.');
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
            abort_unless($result->identity->forum_profile_synced_at !== null, 409,
                'Hãy xác thực hồ sơ Zalo trong Mini App trước khi mở diễn đàn.');
            $this->sso->requireProvisionedAuthentik($result->user, requireActive: true);
            $this->provisionForumVisitor($result, $directory);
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

        return response()->json([
            'launch_url' => route('auth.discourse.launch').'#'.$ticket,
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
        if ($this->forumEndpointStatus($entry) === 404) {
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

    public function __invoke(Request $request, AuthentikWebLogin $authentik): RedirectResponse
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

            $request->session()->put('bridge.discourse_request', [
                'nonce' => $nonce,
                'connection_binding' => $connectionBinding,
                'expires_at' => now()->addMinutes(5)->timestamp,
            ]);
        }

        $pending = $request->session()->get('bridge.discourse_request');
        abort_unless(is_array($pending) && $pending['expires_at'] > now()->timestamp
            && ($pending['connection_binding'] ?? null) === $connectionBinding, 400,
            'Phiên DiscourseConnect đã hết hạn. Hãy đăng nhập lại từ Discourse.');

        $webUser = $this->sso->currentUser($request);
        $handoff = $request->session()->pull(self::HANDOFF);
        $validHandoff = is_array($handoff) && $handoff['expires_at'] > now()->getTimestamp();
        $verifiedMiniApp = $validHandoff && ($handoff['zalo_session'] ?? false)
            && config('bridge.discourse.use_miniapp_zalo_session');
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
            $this->sso->requireAuthentik($user);

            return redirect()->away($authentik->begin($request, $user->bridge_subject, returnTo: '/auth/discourse'));
        }

        $request->session()->forget('bridge.discourse_request');
        $user = $this->grantAccess($user);
        $fields = ['nonce' => $pending['nonce']] + DiscourseConnectPayload::profile($user);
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

    private function provisionForumVisitor(IdentityLinkResult $result, DiscourseUserDirectory $directory): void
    {
        $forum = $directory->baseUrl();
        abort_unless($forum !== null && $this->callback() === $forum.'/session/sso_login', 503,
            'URL gốc API Discourse và diễn đàn DiscourseConnect phải trùng nhau.');
        $secret = $this->settings()['secret'];

        DB::transaction(function () use ($result, $directory, $forum, $secret): void {
            $identity = ExternalIdentity::query()->lockForUpdate()->find($result->identity->id);
            abort_unless($identity !== null && $identity->user_id === $result->user->id
                && $identity->forum_profile_synced_at !== null, 409, 'Danh tính Zalo đã thay đổi. Hãy xác minh hồ sơ lại.');
            $user = User::query()->lockForUpdate()->findOrFail($identity->user_id);
            $discourseId = $directory->provisionVisitor($user, $secret, $identity->avatar_url);
            DiscourseUserContact::query()->updateOrCreate([
                'forum_key' => hash('sha256', $forum),
                'discourse_user_id' => $discourseId,
            ], ['zalo_identity_id' => $identity->id]);
        }, 3);
    }

    private function nativeLogin(Request $request, string $forum, array $handoff): RedirectResponse
    {
        $topic = $forum.$handoff['return_path'];
        $entry = $forum.'/auth/oidc';
        if ($this->forumEndpointStatus($entry) === 404) {
            return redirect()->away($topic);
        }

        $this->sso->bindUser($request, $handoff['identity_id']);
        $request->session()->forget([self::HANDOFF, 'bridge.discourse_request']);

        return redirect()->away($entry.'?'.http_build_query(['origin' => $topic], '', '&', PHP_QUERY_RFC3986));
    }

    private function forumEndpointStatus(string $endpoint): int
    {
        return Cache::remember('discourse-auth-status:'.hash('sha256', $endpoint), 60, function () use ($endpoint): int {
            try {
                return Http::withoutRedirecting()->connectTimeout(2)->timeout(3)->get($endpoint)->status();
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

