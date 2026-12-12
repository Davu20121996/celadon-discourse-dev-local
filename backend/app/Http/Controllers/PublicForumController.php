<?php

namespace App\Http\Controllers;

use App\Models\ServiceConnection;
use App\Services\DiscourseMiniAppSettings;
use App\Services\DiscoursePublicReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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
        $settings = DiscourseMiniAppSettings::current();
        $path = $settings['categories'][$category] ?? null;
        $data = $request->validate(['subcategory' => ['sometimes', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/']]);
        if ($path === null) {
            return $this->feed($request, null);
        }
        $parent = basename($path);
        $slugPath = substr($path, 0, strrpos($path, '/'));
        $selected = $data['subcategory'] ?? $parent;
        $children = [];
        try {
            $rows = $this->reader->fetch($settings['base_url'], '/site.json')['categories'] ?? [];
        } catch (HttpExceptionInterface) {
            $rows = [];
        }
        $tree = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row) || ($row['read_restricted'] ?? false) || ! is_string($row['slug'] ?? null)) {
                continue;
            }
            $id = DiscoursePublicReader::id($row['id'] ?? null);
            if ($id !== null) {
                $tree[$id] = $row;
            }
        }
        if ($selected !== $parent) {
            $ancestors = [];
            $current = $selected;
            while ($current !== $parent && isset($tree[$current]) && ! isset($ancestors[$current])) {
                $row = $tree[$current];
                $ancestors[$current] = rawurlencode($row['slug']);
                $current = DiscoursePublicReader::id($row['parent_category_id'] ?? null);
            }
            abort_unless($current === $parent, 404);
            $path = DiscourseMiniAppSettings::categoryPath($slugPath.'/'.implode('/', array_reverse($ancestors)).'/'.$selected, $settings['base_url']);
            abort_if($path === null, 404);
        }
        foreach ($tree as $id => $row) {
            if (DiscoursePublicReader::id($row['parent_category_id'] ?? null) === $selected && is_string($row['name'] ?? null)) {
                $children[] = ['id' => (string) $id, 'name' => $this->text($row['name'], 100)];
            }
        }
        $hot = $children !== [];
        $metadata = ['subcategories' => $children, 'hot' => $hot,
            'category_name' => $selected === $parent ? null : $this->text($tree[$selected]['name'] ?? '', 100)];

        if ($hot) {
            try {
                return $this->feed($request, $path.'/l/top.json', ['period' => 'weekly'], $metadata);
            } catch (HttpExceptionInterface $error) {
                if ($error->getStatusCode() !== 404) {
                    throw $error;
                }
            }
        }

        return $this->feed($request, $path.'/l/latest.json', metadata: array_replace($metadata, ['hot' => false]));
    }

    private function feed(Request $request, ?string $path, array $filters = [], array $metadata = []): JsonResponse
    {
        $validated = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PAGE]]);
        $page = (int) ($validated['page'] ?? 1);
        if ($path === null) {
            return response()->json(['topics' => [], 'page' => $page, 'has_next' => false, 'configured' => false]);
        }

        $query = http_build_query(['page' => $page - 1, 'per_page' => self::PAGE_SIZE] + $filters);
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
            ...$metadata,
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

        $response = ['topic' => [
            'id' => $id,
            'url' => rtrim($settings['base_url'], '/').$path,
            'title' => $this->text($topic['title'], 240),
            'author' => $this->text(($first['name'] ?? '') ?: ($first['username'] ?? ''), 100),
            'body' => $this->text($first['cooked'], 12000),
            'html' => $this->sanitizeHtml($first['cooked']),
            'replies' => max(0, (int) ($topic['posts_count'] ?? 1) - 1),
        ]];
        if ($request->boolean('include_comments')) {
            try {
                $response['discussion'] = $this->discussionPage($settings['base_url'], $topic, null);
            } catch (HttpExceptionInterface $error) {
                if ($error->getStatusCode() < 500) {
                    throw $error;
                }
            }
        }

        return response()->json($response)->header('Cache-Control', 'no-store');
    }

    public function comments(Request $request, string $topic): JsonResponse
    {
        $data = $request->validate([
            'before' => ['sometimes', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/'],
            'expected' => ['sometimes', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/'],
        ]);
        $forum = DiscourseMiniAppSettings::current()['base_url'];
        $source = $this->reader->topic($forum, $topic);
        if (isset($data['expected']) && ! in_array($data['expected'], $this->reader->postIds($source), true)) {
            $source = $this->reader->topic($forum, $topic, fresh: true);
        }
        $page = $this->discussionPage($forum, $source, $data['before'] ?? null);
        return response()->json($page, isset($page['error']) ? 409 : 200)->header('Cache-Control', 'no-store');
    }

    private function discussionPage(string $forum, array $source, ?string $before): array
    {
        $firstId = DiscoursePublicReader::id($this->reader->firstPost($source)['id'] ?? null);
        $stream = array_values(array_filter($this->reader->postIds($source), fn ($id) => $id !== $firstId));
        $end = $before !== null ? array_search($before, $stream, true) : count($stream);
        if ($end === false) {
            return ['error' => 'comment_cursor_expired'];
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
                'html' => $this->sanitizeHtml($post['cooked']),
                'reply_to_number' => $replyNumber !== null ? (int) $replyNumber : null,
                'reply_to_username' => $this->text($post['reply_to_user']['username'] ?? null, 100),
            ];
        }

        return [
            'comments' => $comments,
            'before' => $start > 0 ? $ids[0] : null,
            'closed' => $this->reader->discussionClosed($source),
        ];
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

    /**
     * Sanitize HTML từ Discourse cooked content.
     * Giữ các tag an toàn, strip script/style/iframe, rewrite external img.
     */
    private function sanitizeHtml(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }

        // Xoá tag nguy hiểm cùng toàn bộ nội dung bên trong
        $html = preg_replace('#<(script|style|iframe|object|embed|form)\b[^>]*>.*?</\1\s*>#is', '', $value) ?? '';

        // Cho phép các tag an toàn, strip phần còn lại
        $allowed = '<p><br><strong><b><em><i><u><s><del><ins>'
            .'<h1><h2><h3><h4><h5><h6>'
            .'<ul><ol><li><dl><dt><dd>'
            .'<blockquote><pre><code>'
            .'<a><img><figure><figcaption>'
            .'<table><thead><tbody><tr><th><td>'
            .'<div><span><hr>';
        $html = strip_tags($html, $allowed);

        // Sanitize attributes — chỉ giữ href, src, alt, class, target, rel trên các tag cụ thể
        $html = preg_replace_callback('/<([a-z][a-z0-9]*)\b([^>]*)>/i', function (array $m): string {
            $tag = strtolower($m[1]);
            $attrs = $m[2];

            // Chỉ cho phép href/target/rel trên <a>
            if ($tag === 'a') {
                preg_match('/\bhref\s*=\s*(["\'])(.*?)\1/i', $attrs, $href);
                $url = $href[2] ?? '';
                // Chỉ http/https, bỏ javascript:
                if (! preg_match('#\Ahttps?://#i', $url)) {
                    return '';
                }

                return '<a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'" target="_blank" rel="noopener noreferrer">';
            }

            // <img>: chỉ giữ src từ domain Discourse hoặc CDN Zalo
            if ($tag === 'img') {
                preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/i', $attrs, $src);
                preg_match('/\balt\s*=\s*(["\'])(.*?)\1/i', $attrs, $alt);
                $url = $src[2] ?? '';
                $altText = htmlspecialchars($alt[2] ?? '', ENT_QUOTES, 'UTF-8');
                if (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#\Ahttps?://#i', $url)) {
                    return '';
                }

                return '<img src="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'" alt="'.$altText.'" loading="lazy" style="max-width:100%;height:auto;">';
            }

            // <code>, <pre>: không thuộc tính
            if ($tag === 'th' || $tag === 'td') {
                $cellAttributes = '';
                foreach (['colspan', 'rowspan'] as $attribute) {
                    if (preg_match('/(?:^|\s)'.$attribute.'\s*=\s*(?:"(\d{1,4})"|\'(\d{1,4})\'|(\d{1,4})(?=\s|$))/i', $attrs, $span, PREG_UNMATCHED_AS_NULL)) {
                        $value = (int) ($span[1] ?? $span[2] ?? $span[3]);
                        if ($value >= ($attribute === 'rowspan' ? 0 : 1) && $value <= 1000) {
                            $cellAttributes .= ' '.$attribute.'="'.$value.'"';
                        }
                    }
                }

                return "<{$tag}{$cellAttributes}>";
            }

            if (in_array($tag, ['code', 'pre', 'hr', 'br', 'li', 'ul', 'ol', 'dl', 'dt', 'dd',
                'table', 'thead', 'tbody', 'tr', 'figure', 'figcaption'], true)) {
                return "<{$tag}>";
            }

            // Các tag còn lại: giữ class nếu có
            preg_match('/\bclass\s*=\s*(["\'])([\w\s-]*)\1/i', $attrs, $class);
            $classAttr = isset($class[2]) && $class[2] !== '' ? ' class="'.htmlspecialchars($class[2], ENT_QUOTES, 'UTF-8').'"' : '';

            return "<{$tag}{$classAttr}>";
        }, $html) ?? $html;

        return trim($html);
    }
}

