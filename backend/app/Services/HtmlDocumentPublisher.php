<?php

namespace App\Services;

use App\Models\HtmlDocument;
use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;

final class HtmlDocumentPublisher
{
    public function __construct(private readonly DiscourseCategoryDirectory $directory) {}

    public function destinations(): array
    {
        $settings = DiscourseMiniAppSettings::current();
        $connection = ServiceConnection::settings('discourse');
        $forum = rtrim($connection['base_url'], '/');
        if (! ServiceConnection::validHttpsOrigin($forum)
            || blank($connection['credentials']['api_key'] ?? null) || blank($connection['credentials']['api_username'] ?? null)) {
            return ['error' => 'Kiểm tra URL HTTPS, API Key và API Username trong kết nối Discourse.'];
        }
        $directory = $this->directory->load($forum);
        if (isset($directory['error'])) {
            return $directory;
        }

        $roots = [];
        foreach (DiscourseMiniAppSettings::catalog()['categories'] as $item) {
            $path = $settings['categories'][$item['key']] ?? null;
            if ($path && $forum === rtrim($settings['base_url'], '/')) {
                $roots[basename($path)][] = $item['label'];
            }
        }
        // Mini App mappings describe placement, not which categories the editor can see.
        $options = [];
        $restricted = [];
        foreach ($directory['links'] as $link) {
            $id = $link['id'];
            $placement = 'Chưa gắn mục Mini App';
            foreach ($link['lineage'] as $ancestor) {
                if (isset($roots[$ancestor])) {
                    $placement = 'Mini App · '.implode(', ', $roots[$ancestor]);
                    break;
                }
            }
            if ($link['restricted']) {
                $restricted[$id] = true;
                $placement = 'Giới hạn quyền xem trên Discourse';
            }
            $options[$id] = $link['name'].' (#'.$id.') — '.$placement;
        }
        if (! $options) {
            return ['error' => 'Discourse không trả về chuyên mục nào cho tài khoản API này.'];
        }
        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return ['options' => $options, 'restricted' => $restricted, 'forum' => $forum, 'username' => $connection['credentials']['api_username']];
    }

    public function publish(HtmlDocument $document, string $category, bool $confirmPublicLink): void
    {
        if (! ($document->external_url && ! filled($document->html))
            && (! ServiceConnection::validHttpsOrigin(config('app.url'))
            || in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true))) {
            throw ValidationException::withMessages(['category_id' => 'Cần đặt APP_URL công khai trước khi đăng bài.']);
        }
        $destinations = $this->destinations();
        $label = $destinations['options'][$category] ?? null;
        if ($label === null) {
            throw ValidationException::withMessages(['category_id' => $destinations['error']
                ?? 'Chuyên mục không còn khả dụng trên Discourse. Hãy chọn lại.']);
        }
        if (isset($destinations['restricted'][$category]) && ! $confirmPublicLink) {
            throw ValidationException::withMessages(['category_id' => 'Chuyên mục giới hạn người xem. Hãy xác nhận tài liệu được phép chia sẻ công khai.']);
        }

        $forum = $destinations['forum'];
        $connection = ServiceConnection::settings('discourse');
        if ($forum !== rtrim($connection['base_url'], '/') || $destinations['username'] !== ($connection['credentials']['api_username'] ?? null)) {
            throw ValidationException::withMessages(['category_id' => 'Kết nối Discourse vừa thay đổi. Hãy tải lại trang.']);
        }
        // The directory credential can be read-only. Use the existing post writer only on its configured forum.
        $writer = config('services.discourse.interactions_api_key');
        $useWriter = filled($writer) && $forum === rtrim(DiscourseMiniAppSettings::current()['base_url'], '/');
        $key = $useWriter ? $writer : $connection['credentials']['api_key'];
        try {
            $response = DiscourseHttp::client($forum)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(10)
                ->withHeaders(['Api-Key' => $key, 'Api-Username' => $destinations['username']])
                ->post('/posts.json', [
                    'title' => $document->title,
                    'category' => (int) $category,
                    'raw' => $document->discourseEmbed(),
                    'external_id' => 'celadon-html-'.$document->id,
                ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['category_id' => 'Chưa xác nhận được kết quả. Kiểm tra Discourse trước khi đăng lại để tránh trùng bài.']);
        }
        $topicId = DiscoursePublicReader::id($response->json('topic_id'));
        if (! $response->successful() || ! $topicId) {
            if ($response->unauthorized() || $response->forbidden()) {
                $source = $useWriter ? 'DISCOURSE_INTERACTIONS_API_KEY' : 'khóa trong Kết nối Discourse';
                throw ValidationException::withMessages(['category_id' => sprintf(
                    'Discourse từ chối đăng bài (HTTP %d). Kiểm tra quyền POST /posts.json của %s và quyền tạo chủ đề của tài khoản %s tại %s.',
                    $response->status(), $source, $destinations['username'], $label
                )]);
            }
            $message = $response->json('errors.0');
            throw ValidationException::withMessages(['category_id' => is_string($message)
                ? 'Discourse (HTTP '.$response->status().') · '.mb_substr($message, 0, 300)
                : 'Discourse chưa xác nhận tạo bài (HTTP '.$response->status().'). Kiểm tra quyền tạo chủ đề và hàng chờ duyệt bài.']);
        }

        $document->discourse_category_id = $category;
        $document->discourse_destination = $label;
        $document->discourse_topic_url = $forum.'/t/'.$topicId;
        $document->published = true;
        $document->save();
    }
}
