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

    private const MANIFEST = self::ROOT.'content.json';


    private const MIME_TYPES = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    public function __construct(
        private readonly MiniAppR2 $r2,
        private readonly MiniAppDatabase $database,
    ) {}

    public function storageLabel(): string
    {
        return $this->r2->configured() ? 'R2' : 'cơ sở dữ liệu';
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
        $stored = $this->read(self::MANIFEST);
        if ($stored === null) {
            return $defaults;
        }

        $content = json_decode($stored, true);
        if (! is_array($content) || ! is_string($content['revision'] ?? null)
            || ! is_array($content['hero'] ?? null) || ! is_array($content['slides'] ?? null)) {
            throw new RuntimeException('Invalid stored Mini App content.');
        }

        return array_replace_recursive($defaults, $content);
    }

    public function save(array $data): void
    {
        $save = function () use ($data): void {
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
                    'contact_topic' => $hero['contact_topic'] ?? null,
                    'logo' => $this->replaceImage($hero, 'logo', $current['hero']['logo']),
                    'image' => $this->replaceImage($hero, 'image', $current['hero']['image']),
                ],
                'slides' => [],
            ];
            foreach ($data['slides'] as $key => $slide) {
                $next['slides'][$key] = [
                    'title' => $slide['title'],
                    'topic' => $slide['topic'] ?? null,
                    'heading' => $slide['heading'],
                    'description' => $slide['description'] ?? '',
                    'image' => $this->replaceImage($slide, 'image', $current['slides'][$key]['image']),
                ];
            }

            // Publish once all new images exist. The previous revision is readable if any upload fails.
            $this->write(self::MANIFEST, json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'application/json');
        };

        if ($this->r2->configured()) {
            Cache::lock('miniapp-content-r2-write', 120)->block(5, $save);
        } else {
            $this->database->publish(self::MANIFEST, $save);
        }
    }

    public function imageUrl(?string $name): ?string
    {
        return $name !== null && preg_match('/\A'.self::IMAGE_PATTERN.'\z/', $name)
            ? route('api.miniapp.content.image', ['filename' => $name]) : null;
    }

    public function image(string $name): ?string
    {
        return $this->read(self::ROOT.'images/'.$name);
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
        $this->write(self::ROOT.'images/'.$name, $upload->get(), self::MIME_TYPES[$extension]);

        return $name;
    }

    private function read(string $object): ?string
    {
        $remote = $this->r2->configured() ? $this->r2->read($object) : null;

        return $remote ?? $this->database->read($object);
    }

    private function write(string $object, string $contents, string $type): void
    {
        if ($this->r2->configured()) {
            $this->r2->write($object, $contents, $type);
        } else {
            $this->database->write($object, $contents);
        }
    }
}
