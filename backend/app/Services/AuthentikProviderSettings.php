<?php

namespace App\Services;

use App\Models\ServiceConnection;

final class AuthentikProviderSettings
{
    public const CONNECTION = 'authentik_provider';

    public static function current(): array
    {
        $saved = ServiceConnection::find(self::CONNECTION);
        if ($saved !== null) {
            return ['base_url' => $saved->base_url, ...$saved->credentials];
        }

        return [
            'base_url' => rtrim((string) config('services.authentik.base_url'), '/'),
            'enabled' => (bool) config('services.authentik.web.enabled'),
            'slug' => (string) config('services.authentik.web.slug'),
            'client_id' => (string) config('services.authentik.web.client_id'),
            'client_secret' => (string) config('services.authentik.web.client_secret'),
            'signing_key' => (string) config('services.authentik.web.signing_key'),
        ];
    }

    public static function publicRsaKey(string $pem): ?string
    {
        if (! preg_match('/\A-----BEGIN (CERTIFICATE|PUBLIC KEY|RSA PUBLIC KEY)-----\s+[A-Za-z0-9+\/=\r\n]+-----END \1-----\z/', $pem)) {
            return null;
        }

        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        return $details !== false && $details['type'] === OPENSSL_KEYTYPE_RSA
            ? base64_encode($details['key']) : null;
    }
}
