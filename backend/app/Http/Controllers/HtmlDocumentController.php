<?php

namespace App\Http\Controllers;

use App\Models\HtmlDocument;
use App\Services\HtmlDocumentPublisher;
use App\Services\StaticHtml;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;
use PharData;

final class HtmlDocumentController extends Controller
{
    public function __construct(private readonly StaticHtml $content) {}

    public function index(HtmlDocumentPublisher $publisher): View
    {
        $documents = HtmlDocument::query()->latest('updated_at')->orderByDesc('id')
            ->simplePaginate(10, ['id', 'title', 'published', 'interactive', 'updated_at', 'discourse_topic_url', 'discourse_destination', 'external_url']);

        return view('admin-documents', [
            'documents' => $documents,
            'destinations' => $documents->getCollection()->contains('discourse_topic_url', null)
                ? $publisher->destinations() : [],
        ]);
    }

    public function save(Request $request, ?HtmlDocument $document = null): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'file' => ['required', 'file', 'extensions:html,htm', 'max:3072'],
            'interactive' => ['sometimes', 'boolean'],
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
        $document->interactive = $request->boolean('interactive');
        $document->html = $this->content->prepare($data['file']->get(), $document->interactive);
        $document->external_url = null;
        $document->save();

        return to_route('admin.documents.index')->with('status', $document->published
            ? 'Đã cập nhật tài liệu công khai. Đường dẫn vẫn giữ nguyên.'
            : 'Đã lưu bản nháp. Xem trước và chọn nơi đăng bên dưới.');
    }

    public function saveExternal(Request $request, ?HtmlDocument $document = null): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'interactive' => ['sometimes', 'boolean'],
            'external_url' => ['required', 'string', 'max:2048', 'url:https', function (string $attribute, mixed $value, \Closure $fail): void {
                $parts = is_string($value) ? parse_url($value) : false;
                $host = strtolower((string) ($parts['host'] ?? ''));
                $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
                $isPublicIp = $isIp && filter_var($host, FILTER_VALIDATE_IP,
                    (str_contains($host, ':') ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)
                    | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
                if ($parts === false || isset($parts['user']) || isset($parts['pass']) || $host === 'localhost'
                    || str_ends_with($host, '.local') || str_ends_with($host, '.internal')
                    || ($isIp && ! $isPublicIp)) {
                    $fail('Link phải là địa chỉ HTTPS công khai, không chứa tài khoản/mật khẩu.');
                }
            }],
        ], [
            'title.required' => 'Nhập tiêu đề tài liệu.',
            'title.max' => 'Tiêu đề dài tối đa 160 ký tự.',
            'external_url.required' => 'Dán link file HTML.',
            'external_url.url' => 'Link phải bắt đầu bằng https://.',
            'external_url.max' => 'Link quá dài.',
        ]);
        $document ??= new HtmlDocument;
        $document->title = $data['title'];
        $document->external_url = $data['external_url'];
        $document->interactive = $request->boolean('interactive');
        $document->html = $this->importExternal($data['external_url'], $document->interactive);
        $document->save();

        return to_route('admin.documents.index')->with('status', $document->published
            ? 'Đã cập nhật link tài liệu công khai.'
            : 'Đã lưu tài liệu theo link. Xem trước và chọn nơi đăng bên dưới.');
    }

    /** Download a linked HTML file into the library, exactly like an upload. */
    private function importExternal(string $url, bool $interactive): string
    {
        try {
            $response = \Illuminate\Support\Facades\Http::connectTimeout(4)->timeout(10)->withoutRedirecting()
                ->withHeaders(['Accept' => 'text/html', 'User-Agent' => 'Celadon-Admin-Importer'])
                ->get($url);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'external_url' => 'Không tải được file HTML từ link. Kiểm tra lại link rồi thử lại.',
            ]);
        }
        if (! $response->successful()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'external_url' => 'Link trả HTTP '.$response->status().'. Chỉ nhận file HTML truy cập trực tiếp (không chuyển hướng).',
            ]);
        }
        $contentType = (string) $response->header('Content-Type', '');
        if ($contentType !== '' && ! str_contains($contentType, 'text/html')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'external_url' => 'Link không trả file HTML (Content-Type: '.mb_substr($contentType, 0, 80).').',
            ]);
        }
        $body = $response->body();
        if (strlen($body) > 3072 * 1024) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'external_url' => 'File tại link vượt quá dung lượng tối đa 3 MB.',
            ]);
        }
        try {
            return $this->content->prepare($body, $interactive);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'external_url' => $e->getMessage(),
            ]);
        }
    }

    public function publication(Request $request, HtmlDocument $document, HtmlDocumentPublisher $publisher): RedirectResponse
    {
        $request->validate(['published' => ['required', 'boolean']]);
        $lock = Cache::lock('document-publication:'.$document->id, 30);
        if (! $lock->get()) {
            return back()->withErrors(['publication' => 'Tài liệu đang được xử lý. Vui lòng tải lại sau.']);
        }
        try {
            $document->refresh();
            if ($request->boolean('published') && ! $document->discourse_topic_url) {
                $data = $request->validate(['category_id' => ['required', 'integer', 'min:1']], [
                    'category_id.required' => 'Chọn chuyên mục hoặc chuyên mục con trước khi đăng.',
                ]);
                $publisher->publish($document, (string) $data['category_id'], $request->boolean('confirm_public_link'));

                return to_route('admin.documents.index')->with('status', 'Đã đăng bài tại '.$document->discourse_destination.'.');
            }

            $document->published = $request->boolean('published');
            $document->save();

            return to_route('admin.documents.index')->with('status', $document->published
                ? 'Đã mở lại tài liệu trong bài đã đăng.'
                : 'Đã gỡ công khai tài liệu. Bài viết trên Discourse vẫn được giữ lại.');
        } finally {
            $lock->release();
        }
    }

    public function preview(HtmlDocument $document): Response|RedirectResponse
    {
        if ($document->external_url && ! filled($document->html)) {
            return redirect()->away($document->external_url);
        }

        return $this->content->render($document->html, interactive: $document->interactive);
    }

    public function show(string $id): Response|RedirectResponse
    {
        $document = HtmlDocument::query()->whereKey($id)->where('published', true)->first(['html', 'interactive', 'external_url']);

        if ($document?->external_url && ! filled($document->html)) {
            return redirect()->away($document->external_url);
        }

        return $document === null
            ? $this->content->render('<p>Tài liệu không còn được công khai.</p>', 404)
            : $this->content->render($document->html, interactive: $document->interactive);
    }

    public function apiShow(Request $request, string $id): JsonResponse
    {
        $document = HtmlDocument::query()
            ->whereKey($id)
            ->where('published', true)
            ->first(['title', 'html', 'interactive', 'external_url']);

        if ($document === null) {
            return response()->json(['error' => 'not_found'], 404)
                ->header('Cache-Control', 'no-store');
        }

        if ($document->external_url && ! filled($document->html)) {
            if ($request->query('view') === 'embed') {
                return response()->json(['url' => $document->external_url])
                    ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
            }

            return response()->json([
                'title' => $document->title,
                'url' => $document->external_url,
                'html' => '<p><a href="'.e($document->external_url).'" target="_blank" rel="noopener noreferrer">Xem tài liệu đính kèm</a></p>',
            ])->header('Cache-Control', 'private, max-age=120')
              ->header('Vary', 'Accept');
        }

        if ($request->query('view') === 'embed') {
            return response()->json([
                'srcdoc' => $this->content->embeddedSource($document->html, $document->interactive),
            ])->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
        }

        return response()->json([
            'title' => $document->title,
            'html' => $this->content->preparedBodyHtml($document->html, $document->interactive),
        ])->header('Cache-Control', 'private, max-age=120')
          ->header('Vary', 'Accept');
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
