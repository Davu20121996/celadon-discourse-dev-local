<?php

namespace App\Services;

use App\Auth\Zalo\ZaloProfile;
use App\Auth\Zalo\ZaloProvider;
use App\Auth\Zalo\ZaloUpstreamException;
use App\Models\ExternalIdentity;
use Illuminate\Support\Facades\DB;

class ZaloMiniAppService
{
    public function __construct(
        private readonly ZaloProvider $provider,
        private readonly IdentityLinkService $identities,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Validate a Mini App SDK access token (and optional phone token) against
     * Zalo's server APIs. Client-supplied user IDs are ignored entirely.
     */
    public function authenticate(
        string $accessToken,
        ?string $phoneToken = null,
        bool $identityOnly = false,
        bool $includePicture = false,
        bool $sharePhone = false,
    ): IdentityLinkResult
    {
        $profile = $this->provider->fetchProfile($accessToken, miniApp: true, identityOnly: $identityOnly, includePicture: $includePicture);
        $phoneVerified = false;
        if ($phoneToken !== null && $phoneToken !== '') {
            $phone = $this->provider->exchangePhoneToken($accessToken, $phoneToken);
            // Validate đúng định dạng SĐT Việt Nam — ít nhất 9 chữ số liên tiếp
            $phoneVerified = $phone !== null && preg_match('/\A\+?[0-9]{9,15}\z/', $phone) === 1;
            if ($identityOnly && ! $phoneVerified) {
                throw new ZaloUpstreamException('Zalo chưa trả về số điện thoại đã xác minh.');
            }

            if ($phone !== null) {
                $profile = new ZaloProfile(
                    externalSubject: $profile->externalSubject,
                    displayName: $profile->displayName,
                    pictureUrl: $profile->pictureUrl,
                    phone: $phone,
                    raw: $profile->raw,
                );
            }
        }

        $result = $this->identities->link(
            $profile,
            (string) config('bridge.zalo.miniapp_app_scope'),
            phoneVerified: $phoneVerified,
            shareMiniAppPhone: $sharePhone,
        );
        if ($includePicture && ($avatar = self::avatarUrl($profile->pictureUrl)) !== null) {
            $result->identity->forceFill(['avatar_url' => $avatar])->save();
        }

        $this->audit->log('miniapp.authenticated', $result->user, [
            'phone_verified' => $result->identity->phone_verified_at !== null,
        ], (string) config('bridge.zalo.miniapp_app_scope'));

        return $result;
    }

    public static function avatarUrl(?string $avatar): ?string
    {
        if ($avatar === null || strlen($avatar) > 2048 || filter_var($avatar, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $url = parse_url($avatar);
        $host = strtolower($url['host'] ?? '');

        return ($url['scheme'] ?? '') === 'https' && ($url['port'] ?? 443) === 443
            && ! isset($url['user']) && ! isset($url['pass']) && ! isset($url['fragment'])
            && (str_ends_with($host, '.zadn.vn') || str_ends_with($host, '.zalo.me')) ? $avatar : null;
    }

    public function recordForumProfileConsent(IdentityLinkResult $result): void
    {
        DB::transaction(function () use ($result): void {
            $identity = ExternalIdentity::query()->where('user_id', $result->user->id)
                ->lockForUpdate()->find($result->identity->id);
            abort_if($identity === null, 409, 'Danh tính Zalo đã thay đổi. Hãy xác minh hồ sơ lại.');
            $identity->forceFill(['forum_profile_synced_at' => now()])->save();
        }, 3);
    }
}
