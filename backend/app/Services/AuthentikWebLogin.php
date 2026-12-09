<?php

namespace App\Services;

use App\Models\User;
use App\Support\Pkce;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Lcobucci\Clock\SystemClock;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;

final class AuthentikWebLogin
{
    private const SESSION_KEY = 'bridge.authentik_web';

    private ?array $settings = null;

    public function enabled(): bool
    {
        return ! config('bridge.mock_mode') && $this->settings()['enabled'];
    }

    public function configured(): bool
    {
        return str_starts_with($this->baseUrl(), 'https://')
            && filled($this->settings()['client_id'])
            && filled($this->settings()['client_secret'])
            && preg_match('/\A[a-zA-Z0-9_-]+\z/', (string) $this->settings()['slug'])
            && $this->signingKey() !== false
            && $this->signingKey() !== '';
    }

    public function begin(Request $request, ?string $userId, bool $checkSession = true, string $returnTo = '/me'): string
    {
        $state = Pkce::token();
        $nonce = Pkce::token();
        $verifier = Pkce::verifier();
        $transactions = array_filter($this->transactions($request), fn (array $transaction) => $transaction['expires_at'] > now()->timestamp);
        $transactions[$state] = [
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'user_id' => $userId,
            'return_to' => $returnTo,
            'checking_session' => $checkSession,
            'provider_binding' => $this->providerBinding(),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ];
        $request->session()->put(self::SESSION_KEY, array_slice($transactions, -4, preserve_keys: true));

        $parameters = [
            'client_id' => $this->settings()['client_id'],
            'redirect_uri' => route('auth.authentik.callback'),
            'response_type' => 'code',
            'scope' => 'openid profile zalo_bridge',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
        ];

        if ($checkSession) {
            $parameters['prompt'] = 'none';
        }

        return $this->baseUrl().'/application/o/authorize/?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    public function continueInteractively(Request $request): ?string
    {
        [$state, $transaction] = $this->pendingTransaction($request);
        if ($this->transactionFailure($request, $state, $transaction) !== null
            || ! ($transaction['checking_session'] ?? false)
            || $request->query('error') !== 'login_required'
            || $request->query->has('code')) {
            return null;
        }

        $this->consumeTransaction($request, $state);

        return $this->begin($request, $transaction['user_id'], checkSession: false, returnTo: $transaction['return_to'] ?? '/me');
    }

    /** Return a safe diagnostic code on failure, or null on success. */
    public function complete(Request $request): ?string
    {
        [$state, $transaction, $hasPending] = $this->pendingTransaction($request);
        if (! $hasPending) {
            return 'session_missing';
        }
        $failure = $this->transactionFailure($request, $state, $transaction);
        if ($failure !== null) {
            return $failure;
        }
        $this->consumeTransaction($request, $state);
        $code = $request->query('code');

        if ($request->query->has('error') || ! is_string($code) || $code === '') {
            return 'authorization_denied';
        }

        $clientId = (string) $this->settings()['client_id'];
        $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(8)
            ->withBasicAuth($clientId, (string) $this->settings()['client_secret'])
            ->post($this->baseUrl().'/application/o/token/', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => route('auth.authentik.callback'),
                'code_verifier' => $transaction['verifier'],
            ]);
        $idToken = $response->json('id_token');
        if (! $response->successful()) {
            return 'token_http_'.$response->status();
        }
        if (! is_string($idToken)) {
            return 'missing_id_token';
        }

        $token = (new Parser(new JoseEncoder))->parse($idToken);
        $claims = $token->claims();
        $issuer = $this->baseUrl().'/application/o/'.$this->settings()['slug'].'/';
        $audience = $claims->get('aud', []);
        $authorizedParty = $claims->get('azp');

        $validator = new Validator;
        if (! $validator->validate($token, new SignedWith(new Sha256, InMemory::plainText($this->signingKey())))) {
            return 'invalid_signature';
        }
        if (! $validator->validate($token, new IssuedBy($issuer), new PermittedFor($clientId))
            || (count($audience) !== 1 && $authorizedParty !== $clientId)
            || ($authorizedParty !== null && $authorizedParty !== $clientId)) {
            return 'issuer_or_audience';
        }
        if (! $claims->has('exp') || ! $claims->has('iat') || ! filled($claims->get('sub'))
            || $claims->get('nonce') !== $transaction['nonce']
            || ! $validator->validate($token, new LooseValidAt(SystemClock::fromUTC()))) {
            return 'invalid_id_token_claims';
        }

        $expectedUser = $transaction['user_id'] ?? $request->session()->get('bridge.live_zalo_user');
        $subject = $this->subjectFromProfile($claims->all());

        if ($subject === null) {
            // Authentik only fills zalo_bridge_sub for users linked through the bridge
            // source. A user enrolled by the source itself is still named
            // zalo-<subject>, so the signed preferred_username claim can identify it.
            $accessToken = $response->json('access_token');
            if (is_string($accessToken) && $accessToken !== '') {
                $profile = Http::withToken($accessToken)->acceptJson()->withoutRedirecting()
                    ->connectTimeout(4)->timeout(8)
                    ->get($this->baseUrl().'/application/o/userinfo/');
                $profileClaims = $profile->json();
                // OIDC requires the userinfo subject to match the ID token subject.
                if ($profile->successful() && is_array($profileClaims)
                    && ($profileClaims['sub'] ?? null) === $claims->get('sub')) {
                    $subject = $this->subjectFromProfile($profileClaims);
                }
            }
        }

        if ($subject === null) {
            return 'missing_zalo_bridge_sub';
        }
        if ($expectedUser !== null && $subject !== $expectedUser) {
            return 'zalo_account_mismatch';
        }

        $user = Str::isUuid($subject)
            ? User::whereHas('externalIdentities', fn ($query) => $query->where('provider', 'zalo')
                ->whereIn('app_scope', $expectedUser === null
                    ? [config('bridge.zalo.web_app_scope')]
                    : [config('bridge.zalo.web_app_scope'), config('bridge.zalo.miniapp_app_scope')]))
                ->where('bridge_subject', $subject)->first()
            : null;
        if ($user === null) {
            return 'zalo_account_mismatch';
        }

        Auth::login($user);
        $request->session()->put('bridge.live_zalo_user', $user->bridge_subject);
        $request->session()->put('bridge.authentik_web_return_to', $transaction['return_to'] ?? '/me');

        return null;
    }

    /** @param array<string, mixed> $profile */
    private function subjectFromProfile(array $profile): ?string
    {
        $subject = $profile['zalo_bridge_sub'] ?? null;
        if (is_string($subject)) {
            // Some source mappings store the prefixed username as the claim.
            $subject = str_starts_with($subject, 'zalo-') ? substr($subject, strlen('zalo-')) : $subject;
            if (Str::isUuid($subject)) {
                return $subject;
            }
        }

        $username = $profile['preferred_username'] ?? null;
        if (is_string($username) && str_starts_with($username, 'zalo-')) {
            $candidate = substr($username, strlen('zalo-'));
            if (Str::isUuid($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function pendingTransaction(Request $request): array
    {
        $state = $request->query('state');
        $transactions = $this->transactions($request);
        $transaction = is_string($state) ? ($transactions[$state] ?? null) : null;

        return [$state, $transaction, $transactions !== []];
    }

    private function transactions(Request $request): array
    {
        $stored = $request->session()->get(self::SESSION_KEY, []);

        // Accept a login already in progress during a rolling upgrade.
        return isset($stored['state']) ? [$stored['state'] => $stored] : $stored;
    }

    private function consumeTransaction(Request $request, string $state): void
    {
        $transactions = $this->transactions($request);
        unset($transactions[$state]);
        $request->session()->put(self::SESSION_KEY, $transactions);
    }

    private function transactionFailure(Request $request, mixed $state, ?array $transaction): ?string
    {
        if (! is_string($state) || $transaction === null || ! hash_equals($transaction['state'], $state)) {
            return 'state_mismatch';
        }
        if ($transaction['expires_at'] <= now()->timestamp) {
            return 'session_expired';
        }
        if (($transaction['provider_binding'] ?? null) !== $this->providerBinding()) {
            return 'provider_changed';
        }
        if ($transaction['user_id'] !== null && ($transaction['user_id'] !== $request->user()?->bridge_subject
            || $transaction['user_id'] !== $request->session()->get('bridge.live_zalo_user'))) {
            return 'session_user_changed';
        }

        return null;
    }

    private function settings(): array
    {
        return $this->settings ??= AuthentikProviderSettings::current();
    }

    private function providerBinding(): string
    {
        return hash_hmac('sha256', serialize($this->settings()), (string) config('app.key'));
    }

    private function baseUrl(): string
    {
        return $this->settings()['base_url'];
    }

    private function signingKey(): string|false
    {
        return base64_decode((string) $this->settings()['signing_key'], true);
    }
}
