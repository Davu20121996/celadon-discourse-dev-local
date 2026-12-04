<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ServiceConnection extends Model
{
    public const SERVICES = [
        'authentik' => 'Authentik',
        'discourse' => 'Discourse',
        'glpi' => 'GLPI',
    ];

    protected $primaryKey = 'service';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['service', 'base_url', 'credentials'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array'];
    }

    /** @return array{base_url: string, credentials: array<string, string>} */
    public static function settings(string $service): array
    {
        $saved = self::find($service);
        if ($saved !== null) {
            return ['base_url' => $saved->base_url, 'credentials' => $saved->credentials];
        }

        $baseUrl = rtrim((string) config("services.{$service}.base_url"), '/');
        $credentials = match ($service) {
            'authentik' => ['api_token' => (string) config('services.authentik.provision_token')],
            'discourse' => [
                'api_key' => (string) config('services.discourse.api_key'),
                'api_username' => (string) config('services.discourse.api_username'),
            ],
            'glpi' => [
                'user_token' => (string) config('services.glpi.user_token'),
                'app_token' => (string) config('services.glpi.app_token'),
            ],
        };

        return ['base_url' => $baseUrl, 'credentials' => $credentials];
    }

    public static function configurationUrl(string $service, string $baseUrl): ?string
    {
        if ($baseUrl === '' && app()->environment('local', 'testing')) {
            $baseUrl = match ($service) {
                'authentik' => 'http://localhost:19000',
                'discourse' => 'http://localhost:18090',
                'glpi' => 'http://localhost:18081',
            };
        }

        if (! self::validBaseUrl($baseUrl)) {
            return null;
        }

        // Docker's host alias is for requests from Laravel; the browser opens localhost.
        $browserUrl = preg_replace(
            '~\A(https?://)host\.docker\.internal(?=[:/]|\z)~i',
            '$1localhost',
            rtrim($baseUrl, '/'),
        );

        return $browserUrl.match ($service) {
            'authentik' => '/if/admin/#/core/tokens',
            'discourse' => '/admin/api',
            'glpi' => '/front/config.form.php',
        };
    }

    public static function validHttpsOrigin(string $url): bool
    {
        return str_starts_with($url, 'https://') && self::validBaseUrl($url)
            && in_array(parse_url($url, PHP_URL_PATH), [null, '', '/'], true);
    }

    public static function validBaseUrl(string $url): bool
    {
        $parts = parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_array($parts) && isset($parts['host'])
            && ! array_intersect(array_keys($parts), ['user', 'pass', 'query', 'fragment'])
            && ($parts['scheme'] === 'https'
                || ($parts['scheme'] === 'http' && app()->environment('local', 'testing')));
    }
}
