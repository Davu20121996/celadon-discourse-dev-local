<?php

namespace App\Services;

use App\Models\ServiceConnection;

final class GlpiMiniAppSettings
{
    public const CONNECTION = 'glpi_miniapp';

    public static function ssoUrl(): string
    {
        return ServiceConnection::find(self::CONNECTION)?->base_url ?? (string) config('services.glpi.sso_url');
    }

    public static function validSsoUrl(string $url): bool
    {
        $parts = parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) !== false && is_array($parts)
            && ($parts['scheme'] ?? null) === 'https' && isset($parts['host'])
            && ! array_intersect(array_keys($parts), ['user', 'pass', 'fragment']);
    }

    public static function usesZaloLogin(): bool
    {
        return filled(config('services.glpi.zalo_login_url'));
    }

    public static function validZaloLoginUrl(string $url): bool
    {
        return self::validSsoUrl($url) && ServiceConnection::validHttpsOrigin(self::origin($url))
            && $url === self::origin($url).'/a6a-zalo.php';
    }

    public static function origin(string $url): string
    {
        $parts = parse_url($url);

        return 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
