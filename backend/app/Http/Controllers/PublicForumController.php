<?php

namespace App\Http\Controllers;

use App\Models\ServiceConnection;
use App\Services\DiscourseMiniAppSettings;
use App\Services\DiscoursePublicReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class PublicForumController extends Controller
{
    private const PAGE_SIZE = 8;

    private const COMMENTS_PAGE_SIZE = 12;

    private const MAX_PAGE = 1000;

    public function __construct(private readonly DiscoursePublicReader $reader) {}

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
        $list = $this->reader->fetch(DiscourseMiniAppSettings::current()['base_url'], $path.'?'.$query)['topic_list'] ?? null;
        $topics = $list['topics'] ?? null;
        abort_unless(is_array($topics), 503);

        $rows = [];
        foreach ($topics as $topic) {
            if (! is_array($topic) || ! $this->reader->canPreview($topic)) {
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
        $topic = $this->reader->topic($settings['base_url'], $id);
        $first = $this->reader->firstPost($topic);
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

    public function comments(Request $request, string $topic): JsonResponse
    {
        $data = $request->validate(['before' => ['sometimes', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/']]);
        $forum = DiscourseMiniAppSettings::current()['base_url'];
        $source = $this->reader->topic($forum, $topic);
        $firstId = DiscoursePublicReader::id($this->reader->firstPost($source)['id'] ?? null);
        $stream = array_values(array_filter($this->reader->postIds($source), fn ($id) => $id !== $firstId));
        $end = isset($data['before']) ? array_search($data['before'], $stream, true) : count($stream);
        if ($end === false) {
            return response()->json(['error' => 'comment_cursor_expired'], 409);
        }
        $start = max(0, $end - self::COMMENTS_PAGE_SIZE);
        $ids = array_slice($stream, $start, $end - $start);
        $comments = [];
        foreach ($this->reader->posts($forum, $source, $ids) as $post) {
            if (! $this->reader->isPublicComment($post)) {
                continue;
            }
            $replyNumber = DiscoursePublicReader::id($post['reply_to_post_number'] ?? null);
            $comments[] = [
                'id' => (string) $post['id'],
                'number' => (int) $post['post_number'],
                'author' => $this->text(($post['name'] ?? '') ?: ($post['username'] ?? ''), 100),
                'avatar' => $this->avatar($forum, $post['avatar_template'] ?? null),
                'created_at' => is_string($post['created_at'] ?? null) ? $post['created_at'] : null,
                'body' => $this->text($post['cooked'], 12000),
                'reply_to_number' => $replyNumber !== null ? (int) $replyNumber : null,
                'reply_to_username' => $this->text($post['reply_to_user']['username'] ?? null, 100),
            ];
        }

        return response()->json([
            'comments' => $comments,
            'before' => $start > 0 ? $ids[0] : null,
            'closed' => $this->reader->discussionClosed($source),
        ])->header('Cache-Control', 'no-store');
    }

    private function avatar(string $forum, mixed $template): ?string
    {
        if (! is_string($template) || $template === '' || strlen($template) > 2048 || str_contains($template, '\\')) {
            return null;
        }
        $url = str_replace('{size}', '80', $template);
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            $url = rtrim($forum, '/').$url;
        }
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        $origin = parse_url($forum);

        return ($parts['scheme'] ?? null) === 'https'
            && strcasecmp($parts['host'] ?? '', $origin['host'] ?? '') === 0
            && ($parts['port'] ?? 443) === ($origin['port'] ?? 443)
            && ! array_intersect(array_keys($parts), ['user', 'pass', 'fragment']) ? $url : null;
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

