<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Services\AuthentikWebLogin;
use App\Services\GlpiMiniAppSettings;
use App\Services\MiniAppSso;
use App\Services\ZaloMiniAppService;
use App\Support\Pkce;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class GlpiSsoController extends Controller
{
    private const PENDING = 'bridge.glpi_request';

    public function __construct(private readonly MiniAppSso $sso) {}

    public function issue(Request $request, ZaloMiniAppService $miniapp): JsonResponse
    {
        $this->destination();
        $data = $request->validate(['access_token' => ['required', 'string', 'min:8', 'max:2048']]);

        try {
            $identity = $miniapp->authenticate($data['access_token'], null);
        } catch (ZaloUpstreamException) {
            abort(401, 'Không xác minh được danh tính Zalo.');
        }

        if (GlpiMiniAppSettings::usesZaloLogin()) {
            $this->sso->requireProvisionedAuthentik($identity->user, requireActive: true);
            $ticket = $this->sso->issue('glpi-zalo', ['identity_id' => $identity->identity->id]);
        } else {
            $this->sso->requireAuthentik($identity->user);
            $ticket = $this->sso->issue('glpi', ['identity_id' => $identity->identity->id]);
        }

        return response()->json(['launch_url' => route('auth.glpi.launch').'#'.$ticket], 201);
    }

    public function launch(): Response
    {
        $destination = $this->destination();
        $nonce = Pkce::token();
        $directLogin = GlpiMiniAppSettings::usesZaloLogin();
        $formAction = $directLogin ? ' form-action '.GlpiMiniAppSettings::origin($destination).';' : '';

        $response = response()->view('miniapp-service-launch', [
            'cspNonce' => $nonce,
            'service' => 'Hỗ trợ cư dân',
            'redeemRoute' => 'auth.glpi.redeem',
            'handoffUrl' => $directLogin ? $destination : null,
        ])->header('Content-Security-Policy', "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'; base-uri 'none';{$formAction} frame-ancestors 'none'");

        // A no-referrer policy would suppress Origin on the cross-site form submission.
        return $directLogin ? $response->header('Referrer-Policy', 'strict-origin') : $response;
    }

    public function exchange(Request $request): JsonResponse
    {
        abort_unless(GlpiMiniAppSettings::usesZaloLogin(), 404);
        $this->destination();
        $key = (string) config('services.glpi.handoff_key');
        $authorization = $request->bearerToken();
        abort_unless(is_string($authorization) && hash_equals($key, $authorization), 403);

        $data = $request->validate(['ticket' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{43}\z/']]);
        $handoff = $this->sso->redeem('glpi-zalo', $data['ticket']);
        $user = $this->sso->resolveUser($handoff['identity_id']);

        return response()->json(['username' => 'zalo-'.$user->bridge_subject]);
    }

    public function redeem(Request $request): RedirectResponse
    {
        abort_if(GlpiMiniAppSettings::usesZaloLogin(), 404);
        $destination = $this->destination();
        $data = $request->validate(['ticket' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{43}\z/']]);
        $handoff = $this->sso->redeem('glpi', $data['ticket']);
        $user = $this->sso->bindUser($request, $handoff['identity_id']);
        $request->session()->put(self::PENDING, [
            'subject' => $user->bridge_subject,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->route('auth.glpi');
    }

    public function __invoke(Request $request, AuthentikWebLogin $authentik): RedirectResponse
    {
        abort_if(GlpiMiniAppSettings::usesZaloLogin(), 404);
        $destination = $this->destination();
        $user = $this->sso->currentUser($request);
        $pending = $request->session()->get(self::PENDING);
        abort_unless($user !== null && is_array($pending) && $pending['subject'] === $user->bridge_subject
            && $pending['expires_at'] > now()->timestamp, 410, 'Hãy mở lại cổng hỗ trợ từ Mini App.');

        if ($request->session()->get('bridge.authentik_web_verified_user') !== $user->bridge_subject) {
            $this->sso->requireAuthentik($user);

            return redirect()->away($authentik->begin($request, $user->bridge_subject, returnTo: '/auth/glpi'));
        }

        $request->session()->forget(self::PENDING);

        return redirect()->away($destination);
    }

    private function destination(): string
    {
        abort_if(config('bridge.mock_mode'), 404);
        if (GlpiMiniAppSettings::usesZaloLogin()) {
            $url = (string) config('services.glpi.zalo_login_url');
            $key = (string) config('services.glpi.handoff_key');
            abort_unless(GlpiMiniAppSettings::validZaloLoginUrl($url)
                && preg_match('/\A[0-9a-f]{64}\z/', $key), 503, 'Chưa cấu hình địa chỉ đăng nhập SSO của GLPI.');

            return $url;
        }

        $url = GlpiMiniAppSettings::ssoUrl();
        abort_unless(GlpiMiniAppSettings::validSsoUrl($url), 503, 'Chưa cấu hình địa chỉ đăng nhập SSO của GLPI.');

        return $url;
    }
}

