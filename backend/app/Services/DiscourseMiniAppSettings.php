<?php

namespace App\Services;

use App\Models\ServiceConnection;
use Illuminate\Support\Str;

final class DiscourseMiniAppSettings
{
    public const CONNECTION = 'discourse_miniapp';

    public const CATEGORY_VERSION = 3;

    public const MEMBER_CATEGORIES = ['management', 'maintenance', 'review'];

    public static function mappedCategoryIds(array $settings): array
    {
        $ids = array_map('basename', array_intersect_key($settings['categories'], array_flip(self::categoryKeys())));
        if (($demo = self::demoCategoryId()) !== null) {
            $ids[] = $demo;
        }

        return $ids;
    }

    public static function demoCategoryId(): ?string
    {
        return DiscoursePublicReader::id(config('services.discourse.demo_category_id'));
    }

    public static function memberCategoryIds(array $settings): array
    {
        $ids = array_map('basename', array_intersect_key($settings['categories'], array_flip(self::MEMBER_CATEGORIES)));
        if (rtrim($settings['base_url'], '/') === 'https://forum.alnataplus.com') {
            $ids[] = '54'; // Dev is never exposed in the ordinary guest feed.
            $ids[] = DiscourseReviewReader::CATEGORY_ID;
        }
        return array_unique($ids);
    }

    public static function catalog(): array
    {
        return json_decode(file_get_contents(resource_path('community-topics.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function topicKeys(): array
    {
        $catalog = self::catalog();

        return array_column([...$catalog['categories'], ...$catalog['banners']], 'key');
    }

    public static function categoryKeys(): array
    {
        return [...array_column(self::catalog()['categories'], 'key'), 'review'];
    }

    public static function defaultCategories(string $url): array
    {
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== 'forum.alnataplus.com') {
            return [];
        }

        return array_column(self::catalog()['categories'], 'path', 'key');
    }

    /** A separate non-staff read-only account serves the dedicated sample category. */
    private static function withReviewCategory(array $categories, string $baseUrl): array
    {
        unset($categories['review']);
        $configured = trim((string) config('services.discourse.review_category_path'));
        // The original Dev demo uses the linked user's own Discourse ACL.
        // Explicit ID 54 takes precedence over a stale Review path from older deployments.
        if (rtrim($baseUrl, '/') === 'https://forum.alnataplus.com' && self::demoCategoryId() === '54') {
            $configured = '/c/dev/54';
        } elseif (DiscourseReviewReader::legacyEnabled($baseUrl) && $configured === '') {
            $configured = DiscourseReviewReader::CATEGORY_PATH;
        }
        // Numeric shorthand is specifically for the existing Dev category.
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $configured)) {
            $configured = '/c/dev/'.$configured;
        }
        $review = self::categoryPath($configured, $baseUrl);
        if ($review !== null && basename($review) === DiscourseReviewReader::CATEGORY_ID
            && ! DiscourseReviewReader::configured($baseUrl, $review)) {
            return $categories;
        }
        if ($review !== null && !in_array(basename($review), array_map('basename', $categories), true)) {
            $categories['review'] = $review;
        }
        return $categories;
    }

    public static function current(): array
    {
        $saved = ServiceConnection::find(self::CONNECTION);
        if ($saved !== null) {
            $credentials = $saved->credentials;
            $version = $credentials['category_version'] ?? 0;
            $categories = $credentials['categories'] ?? [];
            if ($version < 1) {
                $categories = self::defaultCategories($saved->base_url) + $categories;
            } elseif ($version < 2) {
                // v1→v2: add privacy tab only.
                $categories += array_intersect_key(self::defaultCategories($saved->base_url), ['privacy' => true]);
            }
            if ($version < self::CATEGORY_VERSION) {
                // v2→v3: add management tab (now has a Discourse path).
                $categories += array_intersect_key(self::defaultCategories($saved->base_url), ['management' => true]);
            }

            // Alnata renamed the parent category. Its former slug now returns a
            // redirect, which the forum reader intentionally does not follow.
            // Repair only the exact legacy paths; keep custom mappings and disabled entries.
            if (strtolower((string) parse_url($saved->base_url, PHP_URL_HOST)) === 'forum.alnataplus.com') {
                $legacyPaths = [
                    'operations' => '/c/general/4',
                    'maintenance' => '/c/general/lich-bao-tri-dien-tap/46',
                ];
                $defaults = self::defaultCategories($saved->base_url);
                foreach ($legacyPaths as $key => $oldPath) {
                    if (($categories[$key] ?? null) === $oldPath) {
                        $categories[$key] = $defaults[$key];
                    }
                }
            }

            return [
                'base_url' => $saved->base_url,
                'callback' => $saved->base_url === '' ? '' : $saved->base_url.'/session/sso_login',
                'secret' => $credentials['secret'],
                'topics' => $credentials['topics'] ?? [],
                'categories' => self::withReviewCategory($categories, $saved->base_url),
            ];
        }

        $callback = (string) config('bridge.discourse.callback');
        $baseUrl = Str::beforeLast(rtrim($callback, '/'), '/session/sso_login');

        $baseUrl = $baseUrl !== '' ? $baseUrl : rtrim((string) config('services.discourse.base_url'), '/');

        return [
            'base_url' => $baseUrl,
            'callback' => $callback,
            'secret' => (string) config('bridge.discourse.secret'),
            'topics' => [],
            'categories' => self::withReviewCategory(self::defaultCategories($baseUrl), $baseUrl),
        ];
    }

    public static function connectCallback(array $settings): ?string
    {
        $callback = $settings['callback'];

        return filled($settings['secret'])
            && filter_var($callback, FILTER_VALIDATE_URL) && str_starts_with($callback, 'https://')
            && str_ends_with($callback, '/session/sso_login') && ! strpbrk($callback, '?#')
            && parse_url($callback, PHP_URL_USER) === null ? $callback : null;
    }

    public static function topicId(string $value, string $forumUrl): ?string
    {
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $value)) {
            return $value;
        }

        return preg_match('#\A/t/(?:(?![0-9]+/)[^\x00-\x20/]+/)?([1-9][0-9]{0,18})(?:/[1-9][0-9]*)?/?\z#u', self::forumPath($value, $forumUrl) ?? '', $match)
            ? $match[1] : null;
    }

    public static function categoryPath(string $value, string $forumUrl): ?string
    {
        $path = str_starts_with($value, '/c/') ? parse_url($value, PHP_URL_PATH) : self::forumPath($value, $forumUrl);
        if ($forumUrl === '' || ! is_string($path)
            || ! preg_match('#\A/c/((?:[^/]+/)+[1-9][0-9]{0,18})(?:/l/[a-z-]+)?/?\z#', $path, $match)) {
            return null;
        }

        $segments = array_map('rawurldecode', explode('/', $match[1]));
        foreach ($segments as $segment) {
            if (! preg_match('/\A[\p{L}\p{M}\p{N}_-]+\z/u', $segment)) {
                return null;
            }
        }

        return '/c/'.implode('/', array_map('rawurlencode', $segments));
    }

    private static function forumPath(string $value, string $forumUrl): ?string
    {
        if ($forumUrl === '' || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $link = parse_url($value);
        $forum = parse_url($forumUrl);
        if (! is_array($forum) || ! is_array($link) || ($link['scheme'] ?? null) !== 'https'
            || strtolower($link['host'] ?? '') !== strtolower($forum['host'] ?? '')
            || ($link['port'] ?? 443) !== ($forum['port'] ?? 443)
            || isset($link['user']) || isset($link['pass'])) {
            return null;
        }

        return $link['path'] ?? null;
    }
}
