<?php

namespace App\Services;

use App\Models\HtmlDocument;
use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class HtmlDocumentPublisher
{
    public function __construct(
        private readonly DiscourseCategoryDirectory $directory,
        private readonly DiscoursePublicReader $reader,
    ) {}

    public function destinations(bool $fresh = false): array
    {
        $settings = DiscourseMiniAppSettings::current();
        $forum = rtrim($settings['base_url'], '/');
        $connection = ServiceConnection::settings('discourse');
        if (! ServiceConnection::validHttpsOrigin($forum) || $forum !== rtrim($connection['base_url'], '/')
            || blank($connection['credentials']['api_key'] ?? null) || blank($connection['credentials']['api_username'] ?? null)) {
            return ['error' => 'Kiểm tra API Key, API Username và đặt cùng URL HTTPS cho kết nối Discourse và Discourse Mini App.'];
        }
        if (! ServiceConnection::validHttpsOrigin(config('app.url'))
            || in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)) {
            return ['error' => 'Cần đặt APP_URL công khai trước khi đăng bài.'];
        }

        $roots = [];
        foreach (DiscourseMiniAppSettings::catalog()['categories'] as $item) {
            $path = $settings['categories'][$item['key']] ?? null;
            if ($path) {
                $roots[basename($path)][] = $item['label'];
            }
        }
        if (! $roots) {
            return ['error' => 'Hãy gắn link chuyên mục Discourse vào các mục của Mini App trước khi đăng.'];
        }

        // Use the same anonymous category tree as the Mini App, never the admin's private categories.
        try {
            $rows = $this->reader->fetch($forum, '/site.json', fresh: $fresh)['categories'] ?? [];
        } catch (HttpExceptionInterface) {
            return ['error' => 'Không tải được danh sách chuyên mục công khai từ Discourse. Hãy tải lại trang.'];
        }
        $options = [];
        foreach ($this->directory->links(is_array($rows) ? $rows : [], $forum) as $link) {
            if ($link['restricted']) {
                continue;
            }
            foreach ($link['lineage'] as $ancestor) {
                if (isset($roots[$ancestor])) {
                    $options[$link['id']] = implode(', ', $roots[$ancestor]).' → '.$link['name'];
                    break;
                }
            }
        }
        if (! $options) {
            return ['error' => 'Không có chuyên mục công khai nào khớp với cấu hình Mini App.'];
        }
        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return ['options' => $options, 'forum' => $forum, 'username' => $connection['credentials']['api_username']];
    }

    public function publish(HtmlDocument $document, string $category): void
    {
        $destinations = $this->destinations(fresh: true);
        $label = $destinations['options'][$category] ?? null;
        if ($label === null) {
            throw ValidationException::withMessages(['category_id' => $destinations['error']
                ?? 'Chuyên mục không còn khả dụng trên Mini App. Hãy chọn lại.']);
        }

        $forum = $destinations['forum'];
        $connection = ServiceConnection::settings('discourse');
        if ($forum !== rtrim($connection['base_url'], '/')) {
            throw ValidationException::withMessages(['category_id' => 'Kết nối Discourse vừa thay đổi. Hãy tải lại trang.']);
        }
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(10)
                ->withHeaders(['Api-Key' => $connection['credentials']['api_key'], 'Api-Username' => $destinations['username']])
                ->post($forum.'/posts.json', [
                    'title' => $document->title,
                    'category' => (int) $category,
                    'raw' => '[Xem tài liệu đính kèm]('.$document->publicUrl().')',
                    'external_id' => 'celadon-html-'.$document->id,
                ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['category_id' => 'Chưa xác nhận được kết quả. Kiểm tra Discourse trước khi đăng lại để tránh trùng bài.']);
        }
        $topicId = DiscoursePublicReader::id($response->json('topic_id'));
        if (! $response->successful() || ! $topicId) {
            $message = $response->json('errors.0');
            throw ValidationException::withMessages(['category_id' => is_string($message)
                ? 'Discourse trả lời: '.mb_substr($message, 0, 300)
                : 'Discourse chưa xác nhận tạo bài (HTTP '.$response->status().'). Kiểm tra quyền tạo chủ đề và hàng chờ duyệt bài.']);
        }

        $document->discourse_category_id = $category;
        $document->discourse_destination = $label;
        $document->discourse_topic_url = $forum.'/t/'.$topicId;
        $document->published = true;
        $document->save();
    }
}
