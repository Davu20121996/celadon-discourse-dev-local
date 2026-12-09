<?php

namespace App\Auth\Zalo;

interface ZaloProvider
{
    /**
     * Build the browser authorization URL for the OAuth v4 permission screen.
     */
    public function authorizationUrl(string $state, string $codeChallenge): string;

    /**
     * Exchange an authorization code for tokens, server-side only.
     *
     * @throws ZaloUpstreamException
     */
    public function exchangeCode(string $code, string $codeVerifier): ZaloTokenSet;

    /**
     * Fetch the verified profile for an access token.
     *
     * @throws ZaloUpstreamException
     */
    public function fetchProfile(string $accessToken, bool $miniApp = false, bool $identityOnly = false, bool $includePicture = false): ZaloProfile;

    /**
     * Exchange a Mini App phone token for a verified phone number.
     *
     * @throws ZaloUpstreamException
     */
    public function exchangePhoneToken(string $accessToken, string $phoneToken): ?string;

    public function isMock(): bool;
}
