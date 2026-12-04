<?php

namespace App\Support;

use Illuminate\Support\Str;

final class Redactor
{
    public static function maskPhone(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return $digits === '' ? null : '••••••'.substr($digits, -3);
    }

    /**
     * Keyed hash so IPs can be correlated for abuse detection without storing
     * personal data. Uses APP_KEY and is stable per deployment.
     */
    public static function hashIp(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        return hash_hmac('sha256', $ip, (string) config('app.key'));
    }

    /**
     * Remove keys that must never reach logs.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public static function scrub(array $context): array
    {
        $blocked = [
            'access_token', 'refresh_token', 'code', 'code_verifier',
            'phone_token', 'secret_key', 'app_secret', 'authorization',
            'password', 'token', 'phone',
        ];

        foreach ($context as $key => $value) {
            if (in_array(Str::lower((string) $key), $blocked, true)) {
                $context[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $context[$key] = self::scrub($value);
            }
        }

        return $context;
    }
}
