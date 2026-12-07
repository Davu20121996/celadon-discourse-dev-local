<?php

namespace App\Http\Controllers;

use App\Models\ServiceConnection;
use App\Services\DiscourseMiniAppSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class PublicForumController extends Controller
{
    private const PAGE_SIZE = 8;

    private const MAX_PAGE = 1000;

    public function link(): JsonResponse
    {
        $baseUrl = DiscourseMiniAppSettings::current()['base_url'];
        $url = ServiceConnection::validHttpsOrigin($baseUrl) ? rtrim($baseUrl, '/').'/latest' : null;

        return response()->json(['url' => $url])->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): JsonResponse
    {
        return $this->feed($request, '/latest.json');
    }

    public function category(Request $request, string $category): JsonResponse
    {
        abort_unless(in_array($category, DiscourseMiniAppSettings::categoryKeys(), true), 404);
        $path = DiscourseMiniAppSettings::current()['categories'][$category] ?? null;

        return $this->feed($request, $path === null ? null : $path.'/l/latest.json');
    }

    private function feed(Request $request, ?string $path): JsonResponse
    {
        $validated = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PAGE]]);
        $page = (int) ($validated['page'] ?? 1);
        if ($path === null) {
            return response()->json(['topics' => [], 'page' => $page, 'has_next' => false, 'configured' => false]);
        }

        $query = http_build_query(['page' => $page - 1, 'per_page' => self::PAGE_SIZE]);
        $list = $this->fetch(DiscourseMiniAppSettings::current()['base_url'], $path.'?'.$query)['topic_list'] ?? null;
        $topics = $list['topics'] ?? null;
        abort_unless(is_array($topics), 503);

        $rows = [];
        foreach ($topics as $topic) {
            if (! is_array($topic) || ! $this->canPreview($topic)) {
                continue;
            }
            $rows[] = [
                'id' => (string) $topic['id'],
                'title' => $this->text($topic['title'], 240),
                'replies' => max(0, (int) ($topic['posts_count'] ?? 1) - 1),
            ];
        }

        $more = $list['more_topics_url'] ?? null;

        return response()->json([
            'topics' => $rows,
            'page' => $page,
            'has_next' => $page < self::MAX_PAGE && is_string($more) && $more !== '',
        ]);
    }

    public function show(Request $request, string $selector): JsonResponse
    {
        $settings = DiscourseMiniAppSettings::current();
        $id = preg_match('/\A[1-9][0-9]{0,18}\z/', $selector) ? $selector : null;
        if ($id === null) {
            abort_unless(in_array($selector, DiscourseMiniAppSettings::topicKeys(), true), 404);
            $id = $settings['topics'][$selector] ?? $request->query('topic_id');
        }
        abort_unless(is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id), 404);

        $path = '/t/'.$id;
        $topic = $this->fetch($settings['base_url'], $path.'.json');
        abort_unless($this->canPreview($topic) && (string) $topic['id'] === $id, 404);
        $posts = $topic['post_stream']['posts'] ?? [];
        $first = collect(is_array($posts) ? $posts : [])->first(fn ($post) => is_array($post)
            && (int) ($post['post_number'] ?? 0) === 1);
        abort_unless(is_array($first) && is_string($first['cooked'] ?? null), 404);

        return response()->json(['topic' => [
            'id' => $id,
            'url' => rtrim($settings['base_url'], '/').$path,
            'title' => $this->text($topic['title'], 240),
            'author' => $this->text(($first['name'] ?? '') ?: ($first['username'] ?? ''), 100),
            'body' => $this->text($first['cooked'], 12000),
            'replies' => max(0, (int) ($topic['posts_count'] ?? 1) - 1),
        ]]);
    }

    private function fetch(string $baseUrl, string $path): array
    {
        abort_unless(ServiceConnection::validHttpsOrigin($baseUrl), 503);

        return Cache::remember('forum-public:'.hash('sha256', $baseUrl.$path), 30, function () use ($baseUrl, $path): array {
            try {
                // Read as a guest so Discourse remains responsible for visibility.
                $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5)
                    ->get(rtrim($baseUrl, '/').$path);
            } catch (ConnectionException) {
                abort(503);
            }

            abort_if($response->redirect() || in_array($response->status(), [401, 403, 404], true), 404);
            $data = $response->json();
            abort_unless($response->ok() && is_array($data), 503);

            return $data;
        });
    }

    private function canPreview(array $topic): bool
    {
        $id = $topic['id'] ?? null;

        return (is_int($id) || is_string($id)) && preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $id)
            && is_string($topic['title'] ?? null) && ($topic['visible'] ?? true) !== false
            && ($topic['archetype'] ?? null) !== 'private_message';
    }

    private function text(mixed $value, int $limit): string
    {
        if (! is_string($value)) {
            return '';
        }

        $value = preg_replace('#<(script|style|iframe)\b[^>]*>.*?</\1\s*>#is', '', $value) ?? '';
        $value = preg_replace('#<br\s*/?>|</(?:p|div|li|h[1-6]|blockquote|pre|tr)\s*>#i', "\n\n", $value) ?? '';
        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = preg_replace('/[ \t]*\n[ \t]*/', "\n", $text) ?? '';

        return Str::limit(trim(preg_replace('/\n{3,}/', "\n\n", $text) ?? ''), $limit);
    }
}

