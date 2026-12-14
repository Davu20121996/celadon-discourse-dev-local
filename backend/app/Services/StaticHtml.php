<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class StaticHtml
{
    public function prepare(string $source): string
    {
        if (! mb_check_encoding($source, 'UTF-8') || str_contains($source, "\0")
            || ! preg_match('/<[a-z][a-z0-9-]*(?:\s|>)/i', $source)) {
            throw ValidationException::withMessages(['file' => 'Hãy chọn tài liệu HTML có nội dung, lưu ở dạng UTF-8.']);
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $source = str_starts_with($source, "\xEF\xBB\xBF") ? substr($source, 3) : $source;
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

    public function render(string $html, int $status = 200): Response
    {
        return response($html, $status, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; base-uri 'none'; form-action 'none'",
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }
}
