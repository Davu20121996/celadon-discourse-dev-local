<?php

namespace App\Http\Controllers;

use App\Models\DiscourseAdminRole;
use App\Models\DiscourseUserContact;
use App\Models\ServiceAccountLink;
use App\Models\ServiceConnection;
use App\Models\User;
use App\Services\AuthentikUserProvisioning;
use App\Services\DiscourseAccountProvisioning;
use App\Services\DiscourseUserDirectory;
use App\Services\ZaloMiniAppService;
use App\Services\ZaloOAuthService;
use App\Support\DiscourseConnectPayload;
use App\Support\Pkce;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ForumZaloController extends Controller
{
    private const CLIENT = 'discourse-zalo';

    public function __construct(
        private readonly DiscourseUserDirectory $directory,
        private readonly DiscourseAccountProvisioning $accounts,
        private readonly AuthentikUserProvisioning $authentik,
    ) {}

    private function forum(): string
    {
        $forum = $this->directory->baseUrl();
        abort_unless($forum && ServiceConnection::validHttpsOrigin($forum)
            && strlen((string) config('services.discourse.zalo_client_secret')) >= 32, 503);

        return $forum;
    }

    private function callback(): string
    {
        return $this->forum().'/auth/oauth2_basic/callback';
    }

    public function authorize(Request $request, ZaloOAuthService $oauth): RedirectResponse
    {
        // Only Discourse can start the browser session and supply OAuth state.
        if ($request->query() === []) {
            return redirect()->away($this->forum().'/login')->header('Cache-Control', 'no-store');
        }

        $callback = $this->callback();
        abort_unless($this->authentik->enabled() && $oauth->isConfigured(), 503);
        $state = $request->query('state');
        $challenge = $request->query('code_challenge');
        abort_unless($request->query('client_id') === self::CLIENT
            && $request->query('redirect_uri') === $callback
            && $request->query('response_type') === 'code'
            && is_string($state) && $state !== '' && strlen($state) <= 512
            && ($challenge === null || (is_string($challenge) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $challenge)
                && $request->query('code_challenge_method') === 'S256')), 400, 'Hãy chọn Đăng nhập bằng Zalo trên diễn đàn.');

        $id = Pkce::token();
        $request->session()->put('bridge.forum_oauth', compact('id', 'state', 'callback', 'challenge') + [
            'expires' => now()->addMinutes(5)->timestamp,
        ]);

        return redirect()->away($oauth->begin($request, forumLogin: $id));
    }

    public function finish(Request $request, string $id, User $user, ?string $picture): RedirectResponse
    {
        $pending = $request->session()->pull('bridge.forum_oauth');
        abort_unless(($pending['id'] ?? null) === $id && $pending['expires'] > now()->timestamp
            && $pending['callback'] === $this->callback(), 409, 'Phiên đã hết hạn. Hãy đăng nhập lại từ diễn đàn.');

        $stage = 'authentik';
        try {
            abort_unless($this->authentik->enabled() && $this->authentik->ensureUser($user, requireActive: true), 503);
            $profile = $this->provision($user, ZaloMiniAppService::avatarUrl($picture), $stage);
        } catch (HttpExceptionInterface $e) {
            Log::warning('forum.zalo_provision_failed', ['status' => $e->getStatusCode(), 'stage' => $stage]);

            return $this->redirectBack(['error' => 'access_denied', 'state' => $pending['state']]);
        }

        $code = Pkce::token();
        $this->store('code', $code, ['profile' => $profile, 'challenge' => $pending['challenge']], 90);

        return $this->redirectBack(['code' => $code, 'state' => $pending['state']]);
    }

    private function redirectBack(array $parameters): RedirectResponse
    {
        return redirect()->away($this->callback().'?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986))
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function provision(User $user, ?string $avatar, string &$stage): array
    {
        $stage = 'admin_guard';
        $forum = $this->forum();
        abort_if(DiscourseAdminRole::where('forum_callback', $forum.'/session/sso_login')
            ->where('user_id', $user->id)->where('enabled', true)->exists(), 403);

        $stage = 'account_lookup';
        $links = ServiceAccountLink::forAccount('discourse', $forum);
        $id = (clone $links)->where('user_id', $user->id)->value('remote_id');
        $previousId = $id;
        // A deleted Discourse account leaves a stale local mapping. Only a
        // confirmed 404 may restart provisioning. API errors must propagate.
        $account = $id ? $this->directory->findUser((string) $id) : null;
        if ($account === null) {
            $id = $this->directory->findByExternalId($user->bridge_subject)['id'] ?? null;
            $account = $id ? $this->directory->user((string) $id) : $this->accounts->ensureMiniAppUser($user, $this->directory);
        }
        $stage = 'account_guard';
        abort_if(! $account['active'] || $account['system'] || $account['admin'] || $account['moderator']
            || (filled($account['external_id']) && $account['external_id'] !== $user->bridge_subject), 403);
        $remote = (string) $account['id'];
        abort_if($links->where('remote_id', $remote)->where('user_id', '!=', $user->id)->exists(), 409);
        $stage = 'email_match';
        $email = $this->accounts->forumLoginEmail($user, $remote);
        if (! $id) {
            $stage = 'visitor_group';
            $this->directory->assignVisitor($remote, $account['username']);
        }
        $stage = 'account_link';
        DB::transaction(function () use ($user, $forum, $remote, $account, $previousId): void {
            ServiceAccountLink::remember($user, 'discourse', $forum, $remote, $account['username']);
            // Only retire this user's old contact after a confirmed deletion and successful replacement.
            if ($previousId !== null && $previousId !== $remote) {
                DiscourseUserContact::where('forum_key', hash('sha256', $forum))
                    ->where('discourse_user_id', $previousId)
                    ->whereIn('zalo_identity_id', $user->externalIdentities()->where('provider', 'zalo')->select('id'))
                    ->update(['zalo_identity_id' => null]);
            }
        }, 3);
        // Profile media is optional. An unavailable CDN must not lock out a verified resident.
        try {
            $generated = $account['username'] === DiscourseConnectPayload::username($user->bridge_subject);
            $username = $this->accounts->syncMiniAppProfile($forum, $account, $user, null, rename: $generated);
            if ($username !== $account['username']) {
                ServiceAccountLink::forAccount('discourse', $forum)->where('user_id', $user->id)
                    ->where('remote_id', $remote)->where('remote_username', $account['username'])
                    ->update(['remote_username' => $username]);
                $account['username'] = $username;
            }
        } catch (HttpExceptionInterface $e) {
            Log::warning('forum.zalo_name_failed', ['status' => $e->getStatusCode()]);
        }
        if ($avatar !== null) {
            $key = 'forum-zalo:avatar:'.Pkce::hash($forum.'|'.$remote.'|'.$avatar);
            if (! Cache::has($key)) {
                try {
                    $account['name'] = \Illuminate\Support\Str::limit($user->name, 100, '');
                    $this->accounts->syncMiniAppProfile($forum, $account, $user, $avatar, rename: false);
                    Cache::put($key, true, now()->addDay());
                } catch (HttpExceptionInterface $e) {
                    Log::warning('forum.zalo_avatar_failed', ['status' => $e->getStatusCode()]);
                    $avatar = null;
                }
            }
        }

        return ['id' => $user->bridge_subject, 'username' => $account['username'], 'name' => $user->name,
            'email' => $email, 'avatar_url' => $avatar];
    }

    private function key(string $type, string $token): string
    {
        return 'forum-zalo:'.$type.':'.Pkce::hash($this->callback().'|'.$token);
    }

    private function store(string $type, string $token, array $data, int $ttl): void
    {
        abort_unless(Cache::add($this->key($type, $token), Crypt::encrypt($data), $ttl), 503);
    }

    public function token(Request $request): JsonResponse
    {
        $this->forum();
        $client = $request->getUser() ?? $request->post('client_id');
        $secret = $request->getPassword() ?? $request->post('client_secret');
        if ($client !== self::CLIENT || ! is_string($secret)
            || ! hash_equals(config('services.discourse.zalo_client_secret'), $secret)) {
            return response()->json(['error' => 'invalid_client'], 401);
        }
        $code = $request->post('code');
        if ($request->post('grant_type') !== 'authorization_code' || $request->post('redirect_uri') !== $this->callback()
            || ! is_string($code) || ! Pkce::looksValid($code)) {
            return response()->json(['error' => 'invalid_request'], 400);
        }
        $key = $this->key('code', $code);
        $entry = Cache::lock($key.':exchange', 10)->get(fn () => Cache::pull($key));
        $data = $entry ? Crypt::decrypt($entry) : null;
        $verifier = $request->post('code_verifier');
        if (! $data || ($data['challenge'] !== null && (! is_string($verifier)
            || ! preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier)
            || ! hash_equals($data['challenge'], Pkce::challenge($verifier))))) {
            return response()->json(['error' => 'invalid_grant'], 400);
        }

        $token = Pkce::token();
        $this->store('token', $token, $data['profile'], 120);

        return response()->json(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 120])
            ->header('Cache-Control', 'no-store');
    }

    public function userinfo(Request $request): JsonResponse
    {
        $token = $request->bearerToken();
        $entry = $token && Pkce::looksValid($token) ? Cache::get($this->key('token', $token)) : null;
        if (! $entry) {
            return response()->json(['error' => 'invalid_token'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        return response()->json(Crypt::decrypt($entry))->header('Cache-Control', 'no-store');
    }
}
