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
    public function index(): JsonResponse
    {
        $topics = $this->fetch('/latest.json?per_page=20')['topic_list']['topics'] ?? null;
        abort_unless(is_array($topics), 503);

        $rows = [];
        foreach (array_slice($topics, 0, 20) as $topic) {
            if (! is_array($topic) || ! $this->canPreview($topic)) {
                continue;
            }
            $rows[] = [
                'id' => (string) $topic['id'],
                'title' => $this->text($topic['title'], 240),
                'replies' => max(0, (int) ($topic['posts_count'] ?? 1) - 1),
            ];
        }

        return response()->json(['topics' => $rows]);
    }

    public function show(Request $request, string $selector): JsonResponse
    {
        $id = preg_match('/\A[1-9][0-9]{0,18}\z/', $selector) ? $selector : null;
        if ($id === null) {
            abort_unless(in_array($selector, DiscourseMiniAppSettings::topicKeys(), true), 404);
            $id = DiscourseMiniAppSettings::current()['topics'][$selector] ?? $request->query('topic_id');
        }
        abort_unless(is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id), 404);

        $topic = $this->fetch('/t/'.$id.'.json');
        abort_unless($this->canPreview($topic) && (string) $topic['id'] === $id, 404);
        $posts = $topic['post_stream']['posts'] ?? [];
        $first = collect(is_array($posts) ? $posts : [])->first(fn ($post) => is_array($post)
            && (int) ($post['post_number'] ?? 0) === 1);
        abort_unless(is_array($first) && is_string($first['cooked'] ?? null), 404);

        return response()->json(['topic' => [
            'id' => $id,
            'title' => $this->text($topic['title'], 240),
            'author' => $this->text(($first['name'] ?? '') ?: ($first['username'] ?? ''), 100),
            'body' => $this->text($first['cooked'], 12000),
            'replies' => max(0, (int) ($topic['posts_count'] ?? 1) - 1),
        ]]);
    }

    private function fetch(string $path): array
    {
        $baseUrl = DiscourseMiniAppSettings::current()['base_url'];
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

