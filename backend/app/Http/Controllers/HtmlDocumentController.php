<?php

namespace App\Http\Controllers;

use App\Models\HtmlDocument;
use App\Services\StaticHtml;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;
use PharData;

final class HtmlDocumentController extends Controller
{
    public function __construct(private readonly StaticHtml $content) {}

    public function index(): View
    {
        return view('admin-documents', [
            'documents' => HtmlDocument::query()->latest('updated_at')->orderByDesc('id')
                ->simplePaginate(10, ['id', 'title', 'published', 'updated_at']),
        ]);
    }

    public function save(Request $request, ?HtmlDocument $document = null): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'file' => ['required', 'file', 'extensions:html,htm', 'max:3072'],
        ], [
            'title.required' => 'Nhập tiêu đề tài liệu.',
            'title.max' => 'Tiêu đề dài tối đa 160 ký tự.',
            'file.required' => 'Chọn một file HTML.',
            'file.extensions' => 'Chỉ nhận file .html hoặc .htm.',
            'file.max' => 'Dung lượng tối đa là 3 MB.',
            'file.uploaded' => 'Không thể tải file. Hãy kiểm tra giới hạn dung lượng của máy chủ.',
        ]);
        $document ??= new HtmlDocument;
        $document->title = $data['title'];
        $document->html = $this->content->prepare($data['file']->get());
        $document->save();

        return to_route('admin.documents.index')->with('status', $document->published
            ? 'Đã cập nhật tài liệu công khai. Đường dẫn vẫn giữ nguyên.'
            : 'Đã lưu bản nháp. Hãy xem trước rồi công khai để lấy link.');
    }

    public function publication(Request $request, HtmlDocument $document): RedirectResponse
    {
        $document->published = $request->validate(['published' => ['required', 'boolean']])['published'];
        $document->save();

        return to_route('admin.documents.index')->with('status', $document->published
            ? 'Đã công khai. Sao chép link và dán vào bài viết Discourse.'
            : 'Đã gỡ công khai. Đường dẫn cũ sẽ hoạt động lại khi công khai lần nữa.');
    }

    public function preview(HtmlDocument $document): Response
    {
        return $this->content->render($document->html);
    }

    public function show(string $id): Response
    {
        $html = HtmlDocument::query()->whereKey($id)->where('published', true)->value('html');

        return $html === null
            ? $this->content->render('<p>Tài liệu không còn được công khai.</p>', 404)
            : $this->content->render($html);
    }

    public function component(): Response
    {
        // Pin each downloaded Discourse component to this installation's public URL.
        $origin = json_encode(rtrim(config('app.url'), '/'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $module = file_get_contents(resource_path('js/document-embeds.mjs'));
        $initializer = <<<JS
            import { apiInitializer } from "discourse/lib/api";
            {$module}
            export default apiInitializer("1.0", (api) => {
              api.decorateCookedElement((element) => {
                embedDocuments(element, {$origin});
              }, { id: "celadon-html-documents", onlyStream: true });
            });
            JS;

        $path = sys_get_temp_dir().'/celadon-'.Str::uuid().'.zip';
        try {
            $zip = new PharData($path);
            $zip['about.json'] = json_encode(['name' => 'Celadon HTML Documents', 'component' => true], JSON_THROW_ON_ERROR);
            $zip['javascripts/discourse/api-initializers/celadon-documents.js'] = $initializer;
            unset($zip);

            return response(file_get_contents($path), 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => 'attachment; filename="celadon-html-documents.zip"',
            ]);
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }
}
