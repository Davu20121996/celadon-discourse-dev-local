<?php

namespace App\Services;

use App\Auth\Zalo\ZaloProfile;
use App\Auth\Zalo\ZaloProvider;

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
    public function authenticate(string $accessToken, ?string $phoneToken = null, bool $identityOnly = false): IdentityLinkResult
    {
        $profile = $this->provider->fetchProfile($accessToken, miniApp: true, identityOnly: $identityOnly);
        $hasPhoneToken = ! $identityOnly && $phoneToken !== null && $phoneToken !== '';

        $phoneVerified = false;
        if ($hasPhoneToken) {
            $phone = $this->provider->exchangePhoneToken($accessToken, $phoneToken);

            if ($phone !== null) {
                $phoneVerified = preg_match('/[0-9]/', $phone) === 1;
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

        $this->audit->log('miniapp.authenticated', $result->user, [
            'phone_verified' => $result->identity->phone_verified_at !== null,
        ], (string) config('bridge.zalo.miniapp_app_scope'));

        return $result;
    }
}
