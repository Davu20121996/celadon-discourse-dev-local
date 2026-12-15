<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class PublicForumContent
{
    private const COMMENTS_PAGE_SIZE = 12;

    public function __construct(private readonly DiscoursePublicReader $reader) {}

    public function discussionPage(string $forum, array $source, ?string $before): array
    {
        $firstId = DiscoursePublicReader::id($this->reader->firstPost($source)['id'] ?? null);
        $stream = array_values(array_filter($this->reader->postIds($source), fn ($id) => $id !== $firstId));
        $end = $before !== null ? array_search($before, $stream, true) : count($stream);
        if ($end === false) {
            return ['error' => 'comment_cursor_expired'];
        }
        $start = max(0, $end - self::COMMENTS_PAGE_SIZE);
        $ids = array_slice($stream, $start, $end - $start);
        $key = 'forum-page:'.hash('sha256', implode('|', [$forum, $source['id'], $source['_snapshot'] ?? '',
            $start, $end, implode(',', $ids)]));
        if (! $this->reader->isMember() && ($cached = Cache::get($key)) !== null) {
            return $cached;
        }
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
                'username' => $this->text($post['username'] ?? '', 100),
                'avatar' => $this->avatar($forum, $post['avatar_template'] ?? null),
                'created_at' => is_string($post['created_at'] ?? null) ? $post['created_at'] : null,
                'body' => $this->text($post['cooked'], 12000),
                'html' => $this->sanitizeHtml($post['cooked'], $forum),
                'reply_to_number' => $replyNumber !== null ? (int) $replyNumber : null,
                'reply_to_username' => $this->text($post['reply_to_user']['username'] ?? null, 100),
            ];
        }

        $page = [
            'comments' => $comments,
            'before' => $start > 0 ? $ids[0] : null,
            'closed' => $this->reader->discussionClosed($source),
            'replies' => $start + count($comments),
        ];
        $page['version'] = hash('sha256', serialize($page));
        if (! $this->reader->isMember() && count($comments) === count($ids)) {
            Cache::put($key, $page, 30);
        }

        return $page;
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

    public function text(mixed $value, int $limit): string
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
    public function sanitizeHtml(mixed $value, string $forum = ''): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }

        // The Mini App builds its own isolated, auto-sized viewer from a document link.
        // Never forward the original iframe, its attributes or its contents.
        $html = preg_replace_callback('#<(script|style|iframe|object|embed|form)\b([^>]*)>.*?</\1\s*>#is', static function (array $tag): string {
            if (strtolower($tag[1]) !== 'iframe' || ! preg_match('/\ssrc\s*=\s*(["\'])(.*?)\1/i', $tag[2], $src)) {
                return '';
            }
            $prefix = rtrim(config('app.url'), '/').'/documents/';
            if (str_starts_with($src[2], $prefix) && Str::isUuid(substr($src[2], strlen($prefix)))) {
                return '<a href="'.e($src[2]).'">Xem tài liệu đính kèm</a>';
            }
            // Linked HTML documents are embedded by their source URL; only
            // admin-registered links become a viewer link in the Mini App.
            $srcUrl = html_entity_decode($src[2], ENT_QUOTES, 'UTF-8');
            if (str_starts_with($srcUrl, 'https://') && ! str_contains($srcUrl, '\\')
                && ($id = \App\Models\HtmlDocument::query()->where('published', true)
                    ->where(fn ($query) => $query->where('external_url', $srcUrl)
                        ->orWhere('external_url', strtok($srcUrl, '#') ?: $srcUrl))->value('id'))) {
                return '<a href="'.e($prefix.$id).'">Xem tài liệu đính kèm</a>';
            }

            return '';
        }, $value) ?? '';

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
        $html = preg_replace_callback('/<([a-z][a-z0-9]*)\b([^>]*)>/i', function (array $m) use ($forum): string {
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
                if (str_starts_with($url, '/') && ! str_starts_with($url, '//') && ! str_contains($url, '\\')) {
                    $url = rtrim($forum, '/').$url;
                }
                $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $altText = htmlspecialchars($alt[2] ?? '', ENT_QUOTES, 'UTF-8');
                $emoji = preg_match('/\bclass\s*=\s*(["\'])[^"\']*\bemoji\b[^"\']*\1/i', $attrs);
                if ($emoji) {
                    $url = preg_replace_callback('/[^\x00-\x7f]+/', static fn ($m) => rawurlencode($m[0]), $url);
                }
                if (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#\Ahttps://#i', $url)) {
                    return $altText;
                }

                return '<img src="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'" alt="'.$altText.'"'
                    .($emoji ? ' class="emoji"' : '').' loading="lazy" referrerpolicy="no-referrer">';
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

