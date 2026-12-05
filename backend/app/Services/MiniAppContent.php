<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class MiniAppContent
{
    public const IMAGE_PATTERN = '[a-f0-9-]{36}\.(?:jpg|png|webp|gif)';

    private const ROOT = 'miniapp/v1/';

    private const MIME_TYPES = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    public function __construct(private readonly MiniAppR2 $storage) {}

    public function enabled(): bool
    {
        return $this->storage->configured();
    }

    public function defaults(): array
    {
        $catalog = DiscourseMiniAppSettings::catalog();
        $slides = [];
        foreach ($catalog['banners'] as $banner) {
            $slides[$banner['key']] = [
                'title' => $banner['label'],
                'heading' => $banner['heading'],
                'description' => $banner['description'],
                'image' => null,
            ];
        }

        return ['revision' => null, 'hero' => $catalog['hero'] + ['logo' => null, 'image' => null], 'slides' => $slides];
    }

    public function current(): array
    {
        $defaults = $this->defaults();
        $stored = $this->enabled() ? $this->storage->read(self::ROOT.'content.json') : null;
        if ($stored === null) {
            return $defaults;
        }

        $content = json_decode($stored, true);
        if (! is_array($content) || ! is_string($content['revision'] ?? null)
            || ! is_array($content['hero'] ?? null) || ! is_array($content['slides'] ?? null)) {
            throw new RuntimeException('Invalid Mini App content on R2.');
        }

        return array_replace_recursive($defaults, $content);
    }

    public function save(array $data): void
    {
        Cache::lock('miniapp-content-r2-write', 120)->block(5, function () use ($data): void {
            $current = $this->current();
            if ($current['revision'] !== ($data['revision'] ?? null)) {
                throw ValidationException::withMessages([
                    'revision' => 'Nội dung vừa được cập nhật ở phiên khác. Hãy tải lại trang trước khi lưu.',
                ]);
            }

            $hero = $data['hero'];
            $next = [
                'revision' => (string) Str::uuid(),
                'hero' => [
                    'line1' => $hero['line1'],
                    'line2' => $hero['line2'] ?? '',
                    'logo' => $this->replaceImage($hero, 'logo', $current['hero']['logo']),
                    'image' => $this->replaceImage($hero, 'image', $current['hero']['image']),
                ],
                'slides' => [],
            ];
            foreach ($data['slides'] as $key => $slide) {
                $next['slides'][$key] = [
                    'title' => $slide['title'],
                    'heading' => $slide['heading'],
                    'description' => $slide['description'] ?? '',
                    'image' => $this->replaceImage($slide, 'image', $current['slides'][$key]['image']),
                ];
            }

            // Publish once all new images exist. The previous revision is readable if any upload fails.
            $this->storage->write(self::ROOT.'content.json', json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'application/json');
        });
    }

    public function imageUrl(?string $name): ?string
    {
        return $name !== null && preg_match('/\A'.self::IMAGE_PATTERN.'\z/', $name)
            ? route('api.miniapp.content.image', ['filename' => $name]) : null;
    }

    public function image(string $name): ?string
    {
        return $this->enabled() ? $this->storage->read(self::ROOT.'images/'.$name) : null;
    }

    public function imageType(string $name): string
    {
        return self::MIME_TYPES[pathinfo($name, PATHINFO_EXTENSION)];
    }

    private function replaceImage(array $data, string $field, ?string $current): ?string
    {
        $upload = $data[$field] ?? null;
        if (! $upload instanceof UploadedFile) {
            return ($data['reset_'.$field] ?? false) ? null : $current;
        }

        $extension = array_search($upload->getMimeType(), self::MIME_TYPES, true);
        abort_unless(is_string($extension), 422);
        $name = Str::uuid().'.'.$extension;
        $this->storage->write(self::ROOT.'images/'.$name, $upload->get(), self::MIME_TYPES[$extension]);

        return $name;
    }
}
