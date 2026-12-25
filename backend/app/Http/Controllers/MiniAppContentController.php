<?php

namespace App\Http\Controllers;

use App\Services\DiscourseMiniAppSettings;
use App\Services\MiniAppContent;
use App\MiniAppContent\CampaignText;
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
        $ready = true;
        $message = null;
        try {
            $content = $this->content->current();
        } catch (ConnectionException|RuntimeException $error) {
            $this->reportStorageFailure($error);
            $content = $this->content->defaults();
            $ready = false;
            $message = 'Chưa tải được giao diện đã lưu. Vui lòng thử lại.';
        }

        return view('admin-miniapp-content', ['content' => $content, 'ready' => $ready, 'message' => $message, 'media' => $this->content, 'bannerLimits'=>CampaignText::limits('banner')]);
    }

    public function update(Request $request): RedirectResponse
    {
        $keys = array_keys($this->content->defaults()['slides']);
        $bannerLimits=CampaignText::limits('banner');
        $image = ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:3072', 'dimensions:max_width=5000,max_height=5000'];
        $data = $request->validate([
            'revision' => ['nullable', 'uuid'],
            'hero' => ['required', 'array:line1,line2,contact_topic,logo,image,reset_logo,reset_image'],
            'hero.contact_topic' => ['nullable', 'string', 'max:1024'],
            'hero.line1' => ['required', 'string', 'max:65'],
            'hero.line2' => ['nullable', 'string', 'max:65'],
            'hero.logo' => $image,
            'hero.image' => $image,
            'hero.reset_logo' => ['sometimes', 'boolean'],
            'hero.reset_image' => ['sometimes', 'boolean'],
            'slides' => ['required', 'array:'.implode(',', $keys), 'required_array_keys:'.implode(',', $keys)],
            'slides.*' => ['array:title,heading,description,topic,image,reset_image'],
            'slides.*.title' => ['required', 'string', 'max:32'],
            'slides.*.heading' => ['required', 'string', 'max:'.$bannerLimits['title']],
            'slides.*.description' => ['nullable', 'string', 'max:'.$bannerLimits['body']],
            'slides.*.topic' => ['nullable', 'string', 'max:1024'],
            'slides.*.image' => $image,
            'slides.*.reset_image' => ['sometimes', 'boolean'],
        ], ['slides.*.heading.max'=>'Tiêu đề banner tối đa :max ký tự.','slides.*.description.max'=>'Mô tả banner tối đa :max ký tự.']);

        $forum = DiscourseMiniAppSettings::current()['base_url'];
        if (filled($data['hero']['contact_topic'] ?? null)) {
            $id = DiscourseMiniAppSettings::topicId($data['hero']['contact_topic'], $forum);
            if ($id === null) {
                return $this->editor()->withErrors(['hero.contact_topic' => 'Liên hệ cần link bài viết trên diễn đàn đã cấu hình hoặc ID topic.'])->withInput();
            }
            $data['hero']['contact_topic'] = $id;
        }
        foreach ($data['slides'] as $key => $slide) {
            if (filled($slide['topic'] ?? null)) {
                $id = DiscourseMiniAppSettings::topicId($slide['topic'], $forum);
                if ($id === null) {
                    return $this->editor()->withErrors(['slides.'.$key.'.topic' => 'Nhập ID hoặc link bài viết trên diễn đàn đã cấu hình.'])->withInput();
                }
                $data['slides'][$key]['topic'] = $id;
            }
        }

        try {
            $this->content->save($data);
        } catch (LockTimeoutException) {
            return $this->editor()->withErrors(['storage' => 'Đang có phiên lưu nội dung. Hãy thử lại sau ít giây.'])->withInput();
        } catch (ConnectionException|RuntimeException $error) {
            $this->reportStorageFailure($error);

            return $this->editor()->withErrors(['storage' => 'Chưa lưu được giao diện Mini App. Vui lòng tải lại trang và thử lại.'])->withInput();
        }

        return $this->editor()->with('miniapp_content_saved', 'Đã lưu giao diện Mini App.');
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
                'topic_id' => $slide['topic'] ?? null,
                'image_url' => $this->content->imageUrl($slide['image']),
            ];
        }

        return response()->json(['hero' => [
            'line1' => $hero['line1'],
            'line2' => $hero['line2'],
            'contact_topic_id' => $hero['contact_topic'] ?? null,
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
        Log::warning('miniapp.content.storage_failed', ['type' => $error::class]);
    }
}
