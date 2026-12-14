<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class StaticHtml
{
    public function prepare(string $source, bool $interactive = false): string
    {
        if (! mb_check_encoding($source, 'UTF-8') || str_contains($source, "\0")
            || ! preg_match('/<[a-z][a-z0-9-]*(?:\s|>)/i', $source)) {
            throw ValidationException::withMessages(['file' => 'Hãy chọn tài liệu HTML có nội dung, lưu ở dạng UTF-8.']);
        }

        $source = str_starts_with($source, "\xEF\xBB\xBF") ? substr($source, 3) : $source;
        if ($interactive) {
            // DOMDocument's HTML4 parser corrupts JS templates containing closing HTML tags.
            // Only display this source inside a sandboxed frame.
            return $source;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML('<?xml encoding="UTF-8">'.$source,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NODEFDTD);
        $xpath = new DOMXPath($dom);
        // Keep a static document. The HTTP sandbox also applies when opened directly.
        $remove = '//script|//noscript|//iframe|//frame|//object|//embed|//base|//meta|//link'
            .'|//form|//input|//button|//textarea|//select|//template|//animate|//set|//processing-instruction()|//comment()';
        foreach ($xpath->query($remove) as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach ($xpath->query('//@*') as $attribute) {
            $name = strtolower($attribute->nodeName);
            if (str_starts_with($name, 'on') || in_array($name, ['srcset', 'ping', 'srcdoc', 'action', 'formaction', 'background', 'autofocus'], true)
                || (str_ends_with($name, 'href') && ! str_starts_with($attribute->value, '#'))
                || ($name === 'src' && ! preg_match('~^data:image/(png|jpeg|gif|webp|avif|svg\+xml)[;,]~i', $attribute->value))) {
                $attribute->ownerElement->removeAttributeNode($attribute);
            }
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        if (! $body || $body->parentNode !== $dom->documentElement
            || (trim($body->textContent) === '' && ! $xpath->query('//body//img[@src]|//body//svg')->length)) {
            throw ValidationException::withMessages(['file' => 'Không tìm thấy nội dung tĩnh. Hãy nhúng ảnh vào file và xuất HTML không cần JavaScript.']);
        }

        $head = $dom->getElementsByTagName('head')->item(0);
        if (! $head) {
            $head = $dom->documentElement->insertBefore($dom->createElement('head'), $body);
        }
        $viewport = $dom->createElement('meta');
        $viewport->setAttribute('name', 'viewport');
        $viewport->setAttribute('content', 'width=device-width, initial-scale=1');
        $head->appendChild($viewport);
        $head->insertBefore($dom->createElement('style', 'img,svg,video{max-width:100%}img{height:auto}body{overflow-wrap:anywhere}'), $head->firstChild);

        return '<!doctype html>'.$dom->saveHTML($dom->documentElement);
    }

    private function interactiveSource(string $source): string
    {
        // A tall section may never reach the report's IntersectionObserver threshold
        // inside a phone WebView. Keep the actual report visible even if the observer stalls.
        if (str_contains($source, 'reveal')) {
            $style = <<<'HTML'
                <style>
                  @media (max-width: 768px), (pointer: coarse), (prefers-reduced-motion: reduce) {
                    section.reveal, .page-grid > .reveal {
                      opacity: 1 !important;
                      visibility: visible !important;
                      content-visibility: visible !important;
                      transform: none !important;
                      transition: none !important;
                      animation: none !important;
                    }
                  }
                </style>
                HTML;
            $headEnd = stripos($source, '</head>');
            $source = $headEnd === false ? $source.$style : substr_replace($source, $style, $headEnd, 0);
        }

        // Resolve common Chart.js imports locally. Never fetch a URL from an upload.
        return preg_replace_callback(
            '~<script\b[^>]*\bsrc\s*=\s*(["\x27])(?:https:)?//(?:cdn\.jsdelivr\.net/npm/chart\.js|unpkg\.com/chart\.js|cdnjs\.cloudflare\.com/ajax/libs/Chart\.js)(?:[@/?][^"\x27]*)?\1[^>]*>\s*</script\s*>~i',
            static fn () => "<script>\n".file_get_contents(resource_path('chartjs/chart.umd.min.js'))."\n</script>",
            $source, 1
        ) ?? $source;
    }

    /** Only for a sandboxed iframe's srcdoc. Never serve this as a standalone HTML response. */
    public function embeddedSource(string $html, bool $interactive): string
    {
        $source = $interactive ? $this->interactiveSource($html) : $this->staticFallback($html);
        $nonce = base64_encode(random_bytes(18));
        // A static upload may run only our own size observer.
        $scripts = $interactive ? "'unsafe-inline'" : "'nonce-{$nonce}'";
        $policy = "default-src 'none'; script-src {$scripts}; style-src 'unsafe-inline'; img-src data:; font-src data:; base-uri 'none'; form-action 'none'";
        $observer = file_get_contents(resource_path('js/document-size.js'));

        return '<!doctype html><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="'.$policy.'">'
            .'<meta name="referrer" content="no-referrer">'
            .'<script nonce="'.$nonce.'">'.$observer.'</script>'
            .(preg_replace('/^\s*<!doctype\s+html\s*>/i', '', $source) ?? $source);
    }

    private function interactiveViewer(string $source): string
    {
        // The upload must never become markup in the top-level page, even on a direct link.
        $escaped = htmlspecialchars($this->interactiveSource($source), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        return '<!doctype html><html lang="vi"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<title>Báo cáo tương tác</title><style>html,body,iframe{display:block;margin:0;width:100%;height:100%;border:0}</style>'
            .'</head><body><iframe title="Báo cáo tương tác" sandbox="allow-scripts" referrerpolicy="no-referrer" srcdoc="'
            .$escaped.'"></iframe></body></html>';
    }

    private function staticFallback(string $html): string
    {
        // Older uploads were stored without the script that reveals sections as the reader scrolls.
        if (! str_contains($html, 'reveal') && ! str_contains($html, '<canvas') && ! str_contains($html, 'month-grid')) {
            return $html;
        }
        // Stripping controls leaves indentation as text nodes, which prevents :empty from matching.
        $html = preg_replace(
            '~(<(nav|div)\b[^>]*\sclass="(?:toc-strip|filter-row|month-grid)"[^>]*>)\s*(</\2>)~i',
            '$1$3',
            $html
        ) ?? $html;
        $css = <<<'HTML'
            <style>
              .reveal { opacity:1!important; visibility:visible!important; transform:none!important; animation:none!important }
              .toc-strip:empty,.filter-row:empty { display:none!important }
              #sec-months:has(> .month-grid:empty + .month-detail-panel) > :is(.section-heading,.prose) { display:none!important }
              .chart-canvas-wrap:has(>canvas) { height:auto!important; min-height:0!important; aspect-ratio:auto!important }
              .chart-canvas-wrap>canvas { display:none!important }
              .chart-canvas-wrap:has(>canvas)::before,.month-grid:empty::before {
                display:block; grid-column:1/-1; padding:1rem; border:1px dashed currentColor; border-radius:.6rem; font-size:.9rem;
                content:"Bản tĩnh không có biểu đồ tương tác. Vui lòng xem số liệu trong phần nội dung."
              }
              .month-grid:empty::before { content:"Bản tĩnh chỉ hiển thị thông tin tháng đã lưu." }
            </style>
            HTML;

        return str_replace('</head>', $css.'</head>', $html);
    }

    /**
     * Trả innerHTML của <body> để render inline trong Zalo Mini App.
     *
     * - interactive=false: HTML đã sanitize khi lưu → chỉ cần extract <body>.
     * - interactive=true:  HTML gốc có script/chart → sanitize lại (strip script,
     *   giữ text/bảng/ảnh) rồi extract <body>. Biểu đồ sẽ không chạy được nhưng
     *   nội dung văn bản và bảng số liệu vẫn đọc được.
     */
    public function preparedBodyHtml(string $html, bool $interactive = false): string
    {
        $source = $html;

        if ($interactive) {
            // Strip toàn bộ script, style, noscript và các thẻ nhúng nguy hiểm
            $source = preg_replace(
                '#<(script|style|noscript|iframe|frame|object|embed|canvas|svg)\b[^>]*>.*?</\1\s*>#is',
                '',
                $source
            ) ?? $source;
            // Strip self-closing script/style còn sót
            $source = preg_replace('#<(script|style|link|meta|base)\b[^>]*/?\s*>#i', '', $source) ?? $source;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML('<?xml encoding="UTF-8">'.$source,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NODEFDTD);

        if ($interactive) {
            // Lần 2: dùng DOMXPath để chắc chắn không còn script nào
            $xpath = new DOMXPath($dom);
            $remove = '//script|//noscript|//iframe|//frame|//object|//embed|//canvas|//base|//meta|//link'
                .'|//form|//input|//button|//textarea|//select|//template';
            foreach ($xpath->query($remove) as $node) {
                $node->parentNode?->removeChild($node);
            }
            // Strip event handler attributes
            foreach ($xpath->query('//@*') as $attr) {
                $name = strtolower($attr->nodeName);
                if (str_starts_with($name, 'on') || in_array($name, ['srcdoc', 'action', 'formaction'], true)) {
                    $attr->ownerElement->removeAttributeNode($attr);
                }
            }
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        if (! $body) {
            return '';
        }

        $inner = '';
        foreach ($body->childNodes as $child) {
            $inner .= $dom->saveHTML($child);
        }

        return trim($inner);
    }

    public function render(string $html, int $status = 200, bool $interactive = false): Response
    {
        $sandbox = $interactive ? "sandbox allow-scripts; script-src 'unsafe-inline';" : 'sandbox;';
        $body = $interactive ? $this->interactiveViewer($html) : $this->staticFallback($html);

        return response($body, $status, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => $sandbox." default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; base-uri 'none'; form-action 'none'",
            'Cache-Control' => 'private, no-store, no-transform',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }
}
