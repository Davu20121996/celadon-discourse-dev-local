<?php

namespace App\Services;

use App\Auth\Zalo\ZaloProfile;
use App\Auth\Zalo\ZaloProvider;
use App\Auth\Zalo\ZaloUpstreamException;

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
    public function authenticate(string $accessToken, ?string $phoneToken = null, bool $identityOnly = false, bool $includePicture = false): IdentityLinkResult
    {
        $profile = $this->provider->fetchProfile($accessToken, miniApp: true, identityOnly: $identityOnly, includePicture: $includePicture);
        $phoneVerified = false;
        if ($phoneToken !== null && $phoneToken !== '') {
            try {
                $phone = $this->provider->exchangePhoneToken($accessToken, $phoneToken);
            } catch (ZaloUpstreamException $exception) {
                if (! $includePicture || $identityOnly) {
                    throw $exception;
                }
                // A failed optional phone exchange must not block forum profile enrollment.
                $phone = null;
            }
            $phoneVerified = $phone !== null && preg_match('/[0-9]/', $phone) === 1;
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
        );
        if ($includePicture && ($avatar = $this->avatarUrl($profile->pictureUrl)) !== null) {
            $result->identity->forceFill(['avatar_url' => $avatar])->save();
        }

        $this->audit->log('miniapp.authenticated', $result->user, [
            'phone_verified' => $result->identity->phone_verified_at !== null,
        ], (string) config('bridge.zalo.miniapp_app_scope'));

        return $result;
    }

    private function avatarUrl(?string $avatar): ?string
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
}
