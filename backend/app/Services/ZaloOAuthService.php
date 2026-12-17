<?php

namespace App\Services;

use App\Auth\Zalo\ZaloAuthException;
use App\Auth\Zalo\ZaloProvider;
use App\Models\User;
use App\Support\Pkce;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final readonly class OAuthCompletion
{
    public function __construct(
        public User $user,
        public string $returnTo,
        public bool $created,
        public ?array $authentik,
        public ?string $forumLogin = null,
        public ?string $pictureUrl = null,
    ) {}
}

class ZaloOAuthService
{
    public function __construct(
        private readonly ZaloProvider $provider,
        private readonly IdentityLinkService $identities,
        private readonly AuditLogger $audit,
    ) {}

    public function isConfigured(): bool
    {
        if ($this->provider->isMock()) {
            return true;
        }

        return filled(config('services.zalo.app_id'))
            && filled(config('services.zalo.app_secret'))
            && filled(config('services.zalo.redirect_uri'));
    }

    /**
     * Start a login transaction: random state + PKCE verifier bound to the session.
     */
    public function begin(Request $request, ?string $returnTo = null, ?array $authentik = null, ?string $forumLogin = null): string
    {
        if (! $this->isConfigured()) {
            throw new ZaloAuthException('Chưa cấu hình ZALO_APP_ID / ZALO_APP_SECRET / ZALO_REDIRECT_URI.', 'not_configured');
        }

        // Zalo Social v4 requires exactly 43 alphanumeric characters.
        $verifier = Str::random(43);
        $state = Pkce::token(32);

        $request->session()->put('bridge.oauth', [
            'state_hash' => Pkce::hash($state),
            'verifier' => $verifier,
            'return_to' => $returnTo ?? '/me',
            'authentik' => $authentik,
            'forum_login' => $forumLogin,
            'expires_at' => now()->addSeconds((int) config('bridge.oauth.transaction_ttl', 600))->getTimestamp(),
        ]);

        $this->audit->log('oauth.started', null, [
            'app_scope' => config('bridge.zalo.web_app_scope'),
        ], config('bridge.zalo.web_app_scope'));

        return $this->provider->authorizationUrl($state, Pkce::challenge($verifier));
    }

    /**
     * Validate the callback transaction and return the linked user.
     */
    public function complete(Request $request, string $code, string $state): OAuthCompletion
    {
        $transaction = $request->session()->pull('bridge.oauth');

        if (! is_array($transaction)) {
            throw new ZaloAuthException('Không tìm thấy phiên đăng nhập. Vui lòng bắt đầu lại.', 'missing_transaction');
        }

        if (($transaction['expires_at'] ?? 0) <= now()->getTimestamp()) {
            throw new ZaloAuthException('Phiên đăng nhập đã hết hạn. Vui lòng bắt đầu lại.', 'expired_transaction');
        }

        $expected = (string) ($transaction['state_hash'] ?? '');

        if ($expected === '' || ! hash_equals($expected, Pkce::hash($state))) {
            throw new ZaloAuthException('State không hợp lệ. Yêu cầu đã bị từ chối.', 'invalid_state');
        }

        if ($code === '') {
            throw new ZaloAuthException('Thiếu mã uỷ quyền từ Zalo.', 'missing_code');
        }

        $tokens = $this->provider->exchangeCode($code, (string) $transaction['verifier']);
        $forumLogin = $transaction['forum_login'] ?? null;
        $profile = $this->provider->fetchProfile($tokens->accessToken, includePicture: $forumLogin !== null);

        $result = $this->identities->link(
            $profile,
            (string) config('bridge.zalo.web_app_scope'),
            phoneVerified: false,
        );

        $returnTo = $this->safeReturnTo((string) ($transaction['return_to'] ?? '/me'));

        return new OAuthCompletion($result->user, $returnTo, $result->created, $transaction['authentik'] ?? null,
            $forumLogin, $profile->pictureUrl);
    }

    public function safeReturnTo(string $candidate): string
    {
        $allowed = (array) config('bridge.oauth.allowed_redirects', ['/me']);

        return in_array($candidate, $allowed, true) ? $candidate : '/me';
    }
}
