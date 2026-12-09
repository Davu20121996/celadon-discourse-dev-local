<?php

namespace App\Services;

use App\Exceptions\MiniAppSessionConflict;
use App\Models\ExternalIdentity;
use App\Models\User;
use App\Support\Pkce;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

final class MiniAppSso
{
    public const TICKET_TTL = 300;

    public function __construct(
        private readonly AuthentikUserProvisioning $provisioning,
        private readonly AuthentikWebLogin $authentik,
    ) {}

    public function requireProvisionedAuthentik(User $user, bool $requireActive = false): void
    {
        abort_unless($this->provisioning->enabled() && $this->provisioning->ensureUser($user, $requireActive), 503,
            'Chưa đồng bộ được tài khoản với Authentik.');
    }

    public function requireAuthentik(User $user): void
    {
        $this->requireProvisionedAuthentik($user);
        abort_unless($this->authentik->enabled() && $this->authentik->configured(), 503,
            'Chưa cấu hình đăng nhập Authentik.');
    }

    public function issue(string $service, array $handoff): string
    {
        $ticket = Pkce::token();
        abort_unless(Cache::add($this->ticketKey($service, $ticket), $handoff, self::TICKET_TTL), 503);

        return $ticket;
    }

    public function redeem(string $service, string $ticket): array
    {
        $key = $this->ticketKey($service, $ticket);
        $handoff = Cache::lock($key.':lock', 10)->get(fn () => Cache::pull($key));
        abort_unless(is_array($handoff), 410, 'Liên kết đã hết hạn. Hãy mở lại dịch vụ từ Mini App.');

        return $handoff;
    }

    public function currentUser(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User && $user->bridge_subject !== null
            && $request->session()->get('bridge.live_zalo_user') === $user->bridge_subject
            && $user->externalIdentities()->where('provider', 'zalo')->exists()
            ? $user : null;
    }

    public function resolveUser(string $identityId): User
    {
        $identity = ExternalIdentity::query()->where('provider', 'zalo')
            ->where('app_scope', config('bridge.zalo.miniapp_app_scope'))
            ->find($identityId);
        $user = $identity?->user;
        abort_unless($user instanceof User && $user->bridge_subject !== null, 410,
            'Hãy mở lại dịch vụ từ Mini App.');

        return $user;
    }

    public function bindUser(Request $request, string $identityId): User
    {
        $user = $this->resolveUser($identityId);
        $current = $this->currentUser($request);
        if ($current !== null && ! $current->is($user)) {
            throw new MiniAppSessionConflict;
        }

        if ($current === null) {
            Auth::login($user);
            $request->session()->regenerate();
            $request->session()->put('bridge.live_zalo_user', $user->bridge_subject);
            $request->session()->forget('bridge.authentik_web_verified_user');
        }

        return $user;
    }

    private function ticketKey(string $service, string $ticket): string
    {
        return $service.'-miniapp-ticket:'.Pkce::hash($ticket);
    }
}

