<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloAuthException;
use App\Auth\Zalo\ZaloUpstreamException;
use App\Services\AuditLogger;
use App\Services\AuthentikUserProvisioning;
use App\Services\AuthentikWebLogin;
use App\Services\ZaloOAuthService;
use App\Services\ZaloMiniAppService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZaloAuthController extends Controller
{
    public function __construct(
        private readonly ZaloOAuthService $oauth,
        private readonly AuditLogger $audit,
        private readonly AuthentikWebLogin $authentikWeb,
        private readonly AuthentikUserProvisioning $provisioning,
    ) {}

    public function redirect(Request $request): RedirectResponse
    {
        $returnTo = $this->oauth->safeReturnTo(is_string($request->query('redirect')) ? $request->query('redirect') : '/me');

        if ($returnTo !== '/auth/discourse' && ! $this->provisioning->enabled() && $this->authentikWeb->enabled()) {
            if (! $this->authentikWeb->configured()) {
                return redirect('/login')->with('error', 'Chưa cấu hình đủ thông tin đăng nhập Authentik.');
            }

            return redirect()->away($this->authentikWeb->begin($request, null, checkSession: false, returnTo: $returnTo));
        }

        try {
            $url = $this->oauth->begin($request, $returnTo);
        } catch (ZaloAuthException $e) {
            return redirect('/login')->with('error', $e->getMessage());
        }

        return redirect()->away($url);
    }

    public function callback(Request $request): RedirectResponse
    {
        if ($request->filled('error')) {
            $request->session()->forget('bridge.oauth');
            $this->audit->log('oauth.denied');

            return redirect('/login')->with('error', 'Bạn đã từ chối cấp quyền cho ứng dụng trên Zalo.');
        }

        $code = $request->query('code');
        $state = $request->query('state');
        abort_unless(is_string($code) && strlen($code) <= 2048 && is_string($state) && strlen($state) <= 256, 400);

        try {
            $completion = $this->oauth->complete($request, $code, $state);
        } catch (ZaloUpstreamException $e) {
            $this->audit->log('oauth.failed', null, ['reason' => 'upstream']);

            return redirect('/login')->with('error', $e->getMessage());
        } catch (ZaloAuthException $e) {
            $this->audit->log('oauth.failed', null, ['reason' => $e->reason]);

            return redirect('/login')->with('error', $e->getMessage());
        }

        if ($completion->authentik === null && $completion->returnTo !== '/auth/discourse' && $this->provisioning->enabled()
            && ! $this->provisioning->ensureUser($completion->user)) {
            return redirect('/login')->with('error', 'Chưa đồng bộ được tài khoản với Authentik. Vui lòng thử lại.');
        }

        if ($completion->forumLogin !== null) {
            $pending = $request->session()->get('bridge.discourse_request');
            abort_unless(($pending['web_login'] ?? null) === $completion->forumLogin
                && $pending['expires_at'] > now()->timestamp, 409, 'Phiên đăng nhập diễn đàn đã thay đổi.');
            abort_unless($this->provisioning->enabled() && $this->provisioning->ensureUser($completion->user, requireActive: true),
                503, 'Chưa xác nhận được tài khoản Authentik đang hoạt động.');
            $pending['verified_subject'] = $completion->user->bridge_subject;
            $pending['avatar_url'] = ZaloMiniAppService::avatarUrl($completion->pictureUrl);
            $request->session()->put('bridge.discourse_request', $pending);
        }

        Auth::login($completion->user);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $request->session()->forget('bridge.authentik_web_verified_user');

        if (! config('bridge.mock_mode')) {
            $request->session()->put('bridge.live_zalo_user', $completion->user->bridge_subject);
        } else {
            $request->session()->forget('bridge.live_zalo_user');
        }

        $this->audit->log('oauth.login', $completion->user, [
            'created' => $completion->created,
        ], (string) config('bridge.zalo.web_app_scope'));

        if ($completion->authentik !== null && ! config('bridge.mock_mode')) {
            return redirect()->route('oauth.authorize', $completion->authentik);
        }

        if ($this->authentikWeb->enabled() && $completion->returnTo === '/me') {
            if (! $this->authentikWeb->configured()) {
                return redirect('/login')->with('error', 'Chưa cấu hình đủ thông tin đăng nhập Authentik.');
            }

            return redirect()->away($this->authentikWeb->begin($request, $completion->user->bridge_subject));
        }

        return redirect($completion->returnTo)->with(
            'status',
            $completion->created
                ? 'Đã tạo tài khoản nội bộ từ danh tính Zalo đã xác minh.'
                : 'Đăng nhập Zalo thành công.',
        );
    }

    public function authentikCallback(Request $request): RedirectResponse
    {
        abort_unless($this->authentikWeb->enabled() && $this->authentikWeb->configured(), 404);

        try {
            $authorizationUrl = $this->authentikWeb->continueInteractively($request);
            if ($authorizationUrl !== null) {
                return redirect()->away($authorizationUrl);
            }

            $reason = $this->authentikWeb->complete($request);
            if ($reason === null) {
                $request->session()->regenerate();
                $request->session()->put('bridge.authentik_web_verified_user', $request->user()->bridge_subject);

                return redirect($this->oauth->safeReturnTo($request->session()->pull('bridge.authentik_web_return_to', '/me')))
                    ->with('status', 'Đăng nhập Zalo và Authentik thành công.');
            }
            Log::warning('authentik.web.callback_failed', ['reason' => $reason]);
        } catch (Throwable $exception) {
            $reason = 'callback_exception';
            Log::warning('authentik.web.callback_failed', ['type' => $exception::class]);
        }

        $message = match ($reason) {
            'session_missing' => 'Không tìm thấy phiên đăng nhập Authentik. Hãy mở lại trang đăng nhập trên cùng địa chỉ và cùng trình duyệt.',
            'state_mismatch' => 'Phản hồi Authentik không khớp phiên đăng nhập đang mở. Hãy tiếp tục từ tab vừa bắt đầu đăng nhập.',
            'session_expired' => 'Phiên đăng nhập Authentik đã hết hạn. Hãy bắt đầu lại.',
            'provider_changed' => 'Cấu hình Authentik đã thay đổi trong lúc đăng nhập. Hãy bắt đầu lại.',
            'session_user_changed' => 'Tài khoản Zalo của phiên đăng nhập đã thay đổi. Hãy bắt đầu lại.',
            'missing_zalo_bridge_sub' => 'Authentik chưa trả danh tính Zalo. Kiểm tra liên kết Zalo, Scope Mapping zalo_bridge và Include claims in id_token.',
            'zalo_account_mismatch' => 'Tài khoản Authentik hiện tại liên kết với một danh tính Zalo khác. Hãy thử trong cửa sổ riêng tư.',
            'invalid_signature' => 'Chữ ký Authentik không khớp chứng chỉ công khai đã cấu hình.',
            'issuer_or_audience' => 'ID token không khớp issuer hoặc Client ID của Provider Zalo Web.',
            default => 'Chưa xác nhận được đăng nhập qua Authentik.',
        };

        return redirect('/login')->with('error', $message.' ('.$reason.')');
    }

    public function me(Request $request): View
    {
        $user = $request->user();

        return view('me', [
            'user' => $user,
            'authentikWebEnabled' => $this->authentikWeb->enabled(),
            'authentikWebConfigured' => $this->authentikWeb->configured(),
            'authentikWebVerified' => $request->session()->get('bridge.authentik_web_verified_user') === $user->bridge_subject,
            'miniAppLinked' => $user->externalIdentities()->where('provider', 'zalo')
                ->where('app_scope', config('bridge.zalo.miniapp_app_scope'))->exists(),
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->with('status', 'Đã đăng xuất và huỷ phiên làm việc.');
    }
}
