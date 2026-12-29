<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;

/** Read-only bridge to the deliberately shareable MiniApp Review category. */
final class DiscourseReviewReader
{
    public const CATEGORY_ID = '60';
    public const CATEGORY_PATH = '/c/miniapp-review/60';
    private const FORUM = 'https://forum.alnataplus.com';

    public static function legacyEnabled(string $forum): bool
    {
        return rtrim($forum, '/') === self::FORUM
            && in_array((string) config('services.discourse.demo_category_id'), ['54', self::CATEGORY_ID], true);
    }

    public static function configured(string $forum, string $path): bool
    {
        return rtrim($forum, '/') === self::FORUM && $path === self::CATEGORY_PATH
            && (self::legacyEnabled($forum) || (filled(config('services.discourse.review_api_key'))
                && preg_match('/\A[a-zA-Z0-9_-]+\z/', (string) config('services.discourse.review_api_username')) === 1));
    }

    public function fetch(string $path): array
    {
        $settings = DiscourseMiniAppSettings::current();
        abort_unless(self::configured($settings['base_url'], $settings['categories']['review'] ?? ''), 404);
        // No arbitrary URL, endpoint, method, actor, or credential from the client.
        abort_unless(preg_match('#\A(?:'.self::CATEGORY_PATH.'/l/latest\.json\?page=[0-9]+&per_page=8|/t/[1-9][0-9]{0,18}\.json)\z#', $path), 404);
        try {
            $client = fn () => DiscourseHttp::client(self::FORUM)->acceptJson()->withoutRedirecting()
                ->connectTimeout(3)->timeout(5)->withHeaders(['Cache-Control' => 'no-cache']);
            $key = config('services.discourse.review_api_key');
            // Compatibility mode reads only public demo posts as a guest. Never use
            // the broad interactions key to bypass Discourse's private category ACL.
            if (filled($key)) {
                $response = $client()->withHeaders([
                    'Api-Key' => $key,
                    'Api-Username' => config('services.discourse.review_api_username'),
                ])->get($path);
            } else {
                $response = $client()->get($path);
            }
        } catch (ConnectionException) {
            abort(503, 'forum_review_unavailable');
        }
        abort_if($response->redirect() || in_array($response->status(), [401, 403, 404], true), 404, 'forum_review_access_denied');
        $data = $response->json();
        abort_unless($response->ok() && is_array($data), 503, 'forum_review_unavailable');

        // Check category and identity again before returning a topic to any caller.
        if (str_starts_with($path, '/t/')) {
            abort_unless(DiscoursePublicReader::id($data['category_id'] ?? null) === self::CATEGORY_ID
                && DiscoursePublicReader::id($data['id'] ?? null) === substr($path, 3, -5)
                && (new DiscoursePublicReader())->canPreview($data), 404);
        }
        return $data;
    }
}
