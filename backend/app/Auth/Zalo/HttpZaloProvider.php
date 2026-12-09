<?php

namespace App\Auth\Zalo;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Real Zalo Social API v4 client.
 *
 * Endpoints and parameters follow the published Zalo OAuth v4 contract:
 *   - permission: https://oauth.zaloapp.com/v4/permission
 *   - token:      https://oauth.zaloapp.com/v4/access_token (POST, secret_key header)
 *   - profile:    https://graph.zalo.me/v2.0/me (access_token and appsecret_proof headers)
 *   - phone:      https://graph.zalo.me/v2.0/me/info (Mini App phone token)
 *
 * Re-verify against the app console and current docs before production use.
 */
final class HttpZaloProvider implements ZaloProvider
{
    public function __construct(private readonly Repository $config) {}

    public function authorizationUrl(string $state, string $codeChallenge): string
    {
        $query = http_build_query([
            'app_id' => $this->cfg('app_id'),
            'redirect_uri' => $this->cfg('redirect_uri'),
            'state' => $state,
            'code_challenge' => $codeChallenge,
        ], '', '&', PHP_QUERY_RFC3986);

        return rtrim((string) $this->cfg('auth_url'), '?').'?'.$query;
    }

    public function exchangeCode(string $code, string $codeVerifier): ZaloTokenSet
    {
        try {
            $response = Http::withHeaders(['secret_key' => (string) $this->cfg('app_secret')])
                ->asForm()
                ->withoutRedirecting()
                ->timeout((int) $this->cfg('timeout', 8))
                ->connectTimeout((int) $this->cfg('connect_timeout', 4))
                ->post((string) $this->cfg('token_url'), [
                    'code' => $code,
                    'app_id' => $this->cfg('app_id'),
                    'grant_type' => 'authorization_code',
                    'code_verifier' => $codeVerifier,
                ]);
        } catch (ConnectionException $e) {
            Log::warning('zalo.token.connection_failed', ['reason' => class_basename($e)]);

            throw new ZaloUpstreamException('Không kết nối được tới Zalo. Vui lòng thử lại.');
        }

        if (! $response->successful()) {
            Log::warning('zalo.token.http_error', ['status' => $response->status()]);

            throw new ZaloUpstreamException('Zalo trả về lỗi khi đổi mã uỷ quyền.');
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];

        $this->assertNoError($data, 'Zalo từ chối mã uỷ quyền.');

        $accessToken = $data['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw new ZaloUpstreamException('Zalo không trả về access token.');
        }

        return new ZaloTokenSet(
            accessToken: $accessToken,
            refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
            expiresIn: isset($data['expires_in']) ? (int) $data['expires_in'] : null,
        );
    }

    public function fetchProfile(string $accessToken, bool $miniApp = false, bool $identityOnly = false, bool $includePicture = false): ZaloProfile
    {
        $appSecret = (string) ($miniApp ? $this->miniAppSecret() : $this->cfg('app_secret'));
        if (($identityOnly || $includePicture) && $appSecret === '') {
            throw new ZaloUpstreamException('Chưa cấu hình App Secret để xác minh Mini App.');
        }

        $headers = ['access_token' => $accessToken];
        if ($appSecret !== '') {
            $headers['appsecret_proof'] = hash_hmac('sha256', $accessToken, $appSecret);
        }

        try {
            $response = Http::withHeaders($headers)
                ->withoutRedirecting()
                ->timeout((int) $this->cfg('timeout', 8))
                ->connectTimeout((int) $this->cfg('connect_timeout', 4))
                ->get((string) $this->cfg('profile_url'), [
                    'fields' => $identityOnly ? 'id' : ($includePicture ? 'id,name,picture' : (string) $this->cfg('fields', 'id,name')),
                ]);
        } catch (ConnectionException $e) {
            Log::warning('zalo.profile.connection_failed', ['reason' => class_basename($e)]);

            throw new ZaloUpstreamException('Không kết nối được tới Zalo. Vui lòng thử lại.');
        }

        if (! $response->successful()) {
            Log::warning('zalo.profile.http_error', ['status' => $response->status()]);

            throw new ZaloUpstreamException('Không lấy được hồ sơ Zalo.');
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];

        $this->assertNoError($data, 'Access token Zalo không hợp lệ hoặc đã hết hạn.');

        $id = $data['id'] ?? null;

        if (! is_string($id) || $id === '') {
            throw new ZaloUpstreamException('Hồ sơ Zalo thiếu định danh.');
        }

        if ($identityOnly) {
            return new ZaloProfile($id, '', null, null, []);
        }

        if ($includePicture && (! is_string($data['name'] ?? null) || trim($data['name']) === '')) {
            throw new ZaloUpstreamException('Zalo chưa trả tên đã được cấp quyền.');
        }
        $picture = $data['picture']['data']['url'] ?? $data['picture']['url'] ?? $data['picture'] ?? null;
        if ($miniApp && $includePicture && ! is_string($picture)) {
            $picture = $data['avatar'] ?? null;
        }

        $phone = $miniApp && $includePicture ? null : ($data['phone'] ?? null);
        if (is_array($phone)) {
            $phone = $phone['number'] ?? null;
        }

        return new ZaloProfile(
            externalSubject: $id,
            displayName: is_string($data['name'] ?? null) && $data['name'] !== ''
                ? $data['name']
                : 'Người dùng Zalo',
            pictureUrl: is_string($picture) && $picture !== '' ? $picture : null,
            phone: is_string($phone) && $phone !== '' ? $phone : null,
            raw: $data,
        );
    }

    public function exchangePhoneToken(string $accessToken, string $phoneToken): ?string
    {
        try {
            $response = Http::withHeaders([
                'access_token' => $accessToken,
                'code' => $phoneToken,
                'secret_key' => $this->miniAppSecret(),
            ])
                ->withoutRedirecting()
                ->timeout((int) $this->cfg('timeout', 8))
                ->connectTimeout((int) $this->cfg('connect_timeout', 4))
                ->get((string) $this->cfg('phone_url'));
        } catch (ConnectionException $e) {
            Log::warning('zalo.phone.connection_failed', ['reason' => class_basename($e)]);

            throw new ZaloUpstreamException('Không xác minh được số điện thoại với Zalo.');
        }

        if (! $response->successful()) {
            throw new ZaloUpstreamException('Không xác minh được số điện thoại với Zalo.');
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];

        $this->assertNoError($data, 'Phone token không hợp lệ hoặc đã hết hạn.');

        $number = $data['data']['number'] ?? $data['number'] ?? null;

        return is_string($number) && $number !== '' ? $number : null;
    }

    public function isMock(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertNoError(array $data, string $fallback): void
    {
        $error = $data['error'] ?? 0;

        if ($error !== 0 && $error !== '0' && $error !== null) {
            Log::warning('zalo.api.error', [
                'code' => is_scalar($error) ? (string) $error : 'unknown',
            ]);

            throw new ZaloUpstreamException(
                $fallback,
                is_scalar($error) ? (string) $error : null,
            );
        }
    }

    private function cfg(string $key, mixed $default = null): mixed
    {
        return $this->config->get('services.zalo.'.$key, $default);
    }

    private function miniAppSecret(): string
    {
        return (string) ($this->cfg('miniapp_app_secret') ?: $this->cfg('app_secret'));
    }
}
