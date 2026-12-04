<?php

namespace App\Services;

use App\Models\ServiceConnection;
use Illuminate\Support\Str;

final class DiscourseMiniAppSettings
{
    public const CONNECTION = 'discourse_miniapp';

    public static function catalog(): array
    {
        return json_decode(file_get_contents(resource_path('community-topics.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function topicKeys(): array
    {
        $catalog = self::catalog();

        return array_column([...$catalog['categories'], ...$catalog['banners']], 'key');
    }

    public static function current(): array
    {
        $saved = ServiceConnection::find(self::CONNECTION);
        if ($saved !== null) {
            return [
                'base_url' => $saved->base_url,
                'callback' => $saved->base_url === '' ? '' : $saved->base_url.'/session/sso_login',
                'secret' => $saved->credentials['secret'],
                'topics' => $saved->credentials['topics'],
            ];
        }

        $callback = (string) config('bridge.discourse.callback');
        $baseUrl = Str::beforeLast(rtrim($callback, '/'), '/session/sso_login');

        return [
            'base_url' => $baseUrl !== '' ? $baseUrl : rtrim((string) config('services.discourse.base_url'), '/'),
            'callback' => $callback,
            'secret' => (string) config('bridge.discourse.secret'),
            'topics' => [],
        ];
    }

    public static function topicId(string $value, string $forumUrl): ?string
    {
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $value)) {
            return $value;
        }

        if ($forumUrl === '' || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $topic = parse_url($value);
        $forum = parse_url($forumUrl);
        if (! is_array($forum) || ! is_array($topic) || ($topic['scheme'] ?? null) !== 'https'
            || strtolower($topic['host'] ?? '') !== strtolower($forum['host'] ?? '')
            || ($topic['port'] ?? 443) !== ($forum['port'] ?? 443)
            || isset($topic['user']) || isset($topic['pass'])) {
            return null;
        }

        return preg_match('#\A/t/(?:(?![0-9]+/)[^\x00-\x20/]+/)?([1-9][0-9]{0,18})(?:/[1-9][0-9]*)?/?\z#u', $topic['path'] ?? '', $match)
            ? $match[1] : null;
    }
}
