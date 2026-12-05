<?php

namespace App\Http\Controllers;

use App\Services\MiniAppContent;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class MiniAppContentController extends Controller
{
    public function __construct(private readonly MiniAppContent $content) {}

    public function edit(): View
    {
        $ready = $this->content->enabled();
        $message = $ready ? null : 'Điền các biến kết nối R2 trong Dockhand rồi triển khai lại backend để lưu nội dung.';
        try {
            $content = $this->content->current();
        } catch (ConnectionException|RuntimeException $error) {
            $this->reportStorageFailure($error);
            $content = $this->content->defaults();
            $ready = false;
            $message = 'Chưa đọc được nội dung từ R2. Kiểm tra endpoint, bucket và quyền đọc của khóa.';
        }

        return view('admin-miniapp-content', ['content' => $content, 'ready' => $ready, 'message' => $message, 'media' => $this->content]);
    }

    public function update(Request $request): RedirectResponse
    {
        if (! $this->content->enabled()) {
            return $this->editor()->withErrors(['r2' => 'Chưa cấu hình kết nối R2.']);
        }

        $keys = array_keys($this->content->defaults()['slides']);
        $image = ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:3072', 'dimensions:max_width=5000,max_height=5000'];
        $data = $request->validate([
            'revision' => ['nullable', 'uuid'],
            'hero' => ['required', 'array:line1,line2,logo,image,reset_logo,reset_image'],
            'hero.line1' => ['required', 'string', 'max:65'],
            'hero.line2' => ['nullable', 'string', 'max:65'],
            'hero.logo' => $image,
            'hero.image' => $image,
            'hero.reset_logo' => ['sometimes', 'boolean'],
            'hero.reset_image' => ['sometimes', 'boolean'],
            'slides' => ['required', 'array:'.implode(',', $keys), 'required_array_keys:'.implode(',', $keys)],
            'slides.*' => ['array:title,heading,description,image,reset_image'],
            'slides.*.title' => ['required', 'string', 'max:32'],
            'slides.*.heading' => ['required', 'string', 'max:72'],
            'slides.*.description' => ['nullable', 'string', 'max:120'],
            'slides.*.image' => $image,
            'slides.*.reset_image' => ['sometimes', 'boolean'],
        ]);

        try {
            $this->content->save($data);
        } catch (LockTimeoutException) {
            return $this->editor()->withErrors(['r2' => 'Đang có phiên lưu nội dung. Hãy thử lại sau ít giây.'])->withInput();
        } catch (ConnectionException|RuntimeException $error) {
            $this->reportStorageFailure($error);

            return $this->editor()->withErrors(['r2' => 'Chưa xác nhận được thao tác lưu vào R2. Hãy kiểm tra quyền ghi rồi tải lại trang.'])->withInput();
        }

        return $this->editor()->with('miniapp_content_saved', 'Đã lưu nội dung Mini App lên R2.');
    }

    public function show(): JsonResponse
    {
        try {
            $content = $this->content->current();
        } catch (ConnectionException|RuntimeException $error) {
            $this->reportStorageFailure($error);
            abort(503);
        }

        $hero = $content['hero'];
        $slides = [];
        foreach ($content['slides'] as $key => $slide) {
            $slides[$key] = [
                'title' => $slide['title'],
                'heading' => $slide['heading'],
                'description' => $slide['description'],
                'image_url' => $this->content->imageUrl($slide['image']),
            ];
        }

        return response()->json(['hero' => [
            'line1' => $hero['line1'],
            'line2' => $hero['line2'],
            'logo_url' => $this->content->imageUrl($hero['logo']),
            'image_url' => $this->content->imageUrl($hero['image']),
        ], 'slides' => $slides])->header('Cache-Control', 'public, max-age=30');
    }

    public function image(string $filename): Response
    {
        try {
            $data = $this->content->image($filename);
        } catch (ConnectionException|RuntimeException $error) {
            $this->reportStorageFailure($error);
            abort(503);
        }
        abort_if($data === null, 404);

        return response($data, 200, [
            'Content-Type' => $this->content->imageType($filename),
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function editor(): RedirectResponse
    {
        return redirect()->route('admin.miniapp-content.edit');
    }

    private function reportStorageFailure(ConnectionException|RuntimeException $error): void
    {
        Log::warning('miniapp.r2.request_failed', ['type' => $error::class]);
    }
}
