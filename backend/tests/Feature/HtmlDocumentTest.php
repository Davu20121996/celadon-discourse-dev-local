<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\HtmlDocument;
use App\Models\ServiceConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PharData;
use Tests\TestCase;

final class HtmlDocumentTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/admin/documents';

    private const ORIGIN = 'https://mini.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.backend_admin.enabled' => true, 'app.url' => self::ORIGIN,
            'services.discourse.interactions_api_key' => null, 'bridge.discourse.callback' => '']);
    }

    private function signIn(): void
    {
        $admin = new BackendAdmin;
        $admin->forceFill(['id' => 1, 'email' => 'docs@example.test', 'password' => 'test-password-docs'])->save();
        $this->actingAs($admin, 'backend_admin');
    }

    private function forum(int $status = 200): void
    {
        $forum = 'https://forum.example.test';
        config(['services.discourse.base_url' => $forum, 'services.discourse.api_key' => 'test-key',
            'services.discourse.api_username' => 'editor']);
        ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => $forum,
            'credentials' => ['secret' => 'unused', 'categories' => ['feedback' => '/c/management/18']],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            $forum.'/site.json' => Http::response(['categories' => [
                ['id' => 18, 'name' => 'Board', 'slug' => 'management'],
                ['id' => 19, 'name' => 'Meetings', 'slug' => 'meetings', 'parent_category_id' => 18],
                ['id' => 20, 'name' => 'Unmapped', 'slug' => 'unmapped'],
                ['id' => 54, 'name' => 'Dev', 'slug' => 'dev'],
                ['id' => 55, 'name' => 'Demo', 'slug' => 'demo', 'parent_category_id' => 54],
                ['id' => 21, 'name' => 'Private', 'slug' => 'staff', 'read_restricted' => true, 'parent_category_id' => 18],
                ['id' => 22, 'name' => 'Private child', 'slug' => 'secret', 'parent_category_id' => 21],
            ]]),
            $forum.'/posts.json' => Http::response($status === 200 ? ['topic_id' => 15] : ['errors' => ['Rejected']], $status),
            $forum.'/c/management/18/l/latest.json*' => Http::response(['topic_list' => ['topics' => [['id' => 15, 'title' => 'Notice']]]]),
            $forum.'/c/management/meetings/19/l/latest.json*' => Http::response(['topic_list' => ['topics' => [['id' => 15, 'title' => 'Notice']]]]),
        ]);
    }

    public function test_mini_app_turns_only_our_document_iframe_into_one_viewer_link(): void
    {
        config(['services.discourse.base_url' => 'https://forum.example.test']);
        $path = '/documents/'.Str::uuid();
        $url = self::ORIGIN.$path;
        $cooked = '<p>Report</p><iframe width="100%" src="'.$url.'" height="1000" onload="bad()">ignored</iframe>'
            .'<iframe src="https://outside.test'.$path.'"></iframe>'
            .'<iframe src="'.self::ORIGIN.'.outside.test'.$path.'"></iframe>'
            .'<iframe src="'.self::ORIGIN.'/admin/documents"></iframe>'
            .'<iframe src="'.$url.'/preview"></iframe>'
            .'<iframe data-src="'.$url.'"></iframe>';
        Http::preventStrayRequests();
        Http::fake(['https://forum.example.test/t/122.json' => Http::response([
            'id' => 122, 'title' => 'Report', 'post_stream' => ['posts' => [['post_number' => 1, 'cooked' => $cooked]]],
        ])]);

        $this->getJson('/api/v1/forum/topics/122')->assertOk()->assertJsonPath('topic.html',
            '<p>Report</p><a href="'.$url.'" target="_blank" rel="noopener noreferrer">Xem tài liệu đính kèm</a>');
    }

    public function test_direct_cdn_iframe_and_attachment_links_survive_for_mini_app(): void
    {
        $forum = 'https://forum.example.test';
        $cdn = 'https://a6a-discourse-cdn.alnataplus.com/BCVH/report.html?year=2026&amp;month=2#summary';
        $content = app(\App\Services\PublicForumContent::class);
        $html = $content->sanitizeHtml('<iframe src="'.$cdn.'" onload="bad()"></iframe>'
            .'<iframe src="https://a6a-discourse-cdn.alnataplus.com.evil.test/report.html"></iframe>'
            .'<iframe src="https://a6a-discourse-cdn.alnataplus.com/report.pdf"></iframe>'
            .'<p>[Report.pdf|attachment] (upload://abc123.pdf) (4.6 MB)</p>'
            .'<a href="/uploads/short-url/abc123.pdf">PDF</a>'
            .'<a href="upload://xyz789.pdf">Other PDF</a>'
            .'<pre>[Example.pdf|attachment](upload://abc123.pdf)</pre>', $forum);

        $this->assertStringContainsString('href="'.$cdn.'"', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('onload', $html);
        $this->assertStringNotContainsString('evil.test', $html);
        $this->assertStringNotContainsString('cdn.alnataplus.com/report.pdf', $html);
        $this->assertStringContainsString('href="'.$forum.'/uploads/short-url/abc123.pdf" target="_blank" rel="noopener noreferrer">Report.pdf</a> (4.6 MB)', $html);
        $this->assertStringContainsString('href="'.$forum.'/uploads/short-url/xyz789.pdf"', $html);
        $this->assertStringContainsString('<pre>[Example.pdf|attachment](upload://abc123.pdf)</pre>', $html);
    }

    public function test_document_lifecycle_and_guest_post(): void
    {
        $this->get(self::ADMIN)->assertRedirect('/admin/login');
        $this->post(self::ADMIN)->assertRedirect('/admin/login');
        $this->get(self::ADMIN.'/component')->assertRedirect('/admin/login');
        $this->signIn();
        $this->get(self::ADMIN)->assertOk()->assertSee('Lưu bản nháp');
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>h1{color:green}</style>'
            .'<meta http-equiv="refresh" content="0;url=https://outside.test"></head>'
            .'<body onload="bad()"><h1>Thông báo cư dân</h1><img src="data:image/png;base64,AAAA">'
            .'<a href="https://outside.test">Text</a><script>bad()</script><iframe src="https://outside.test"></iframe>'
            .'<form><input></form><img src="https://outside.test/logo.jpg"></body></html>';
        $this->post(self::ADMIN, [
            'title' => 'Hồ bơi', 'file' => UploadedFile::fake()->createWithContent('pool.html', $html),
        ])->assertSessionHasNoErrors()->assertRedirect(self::ADMIN);
        $doc = HtmlDocument::sole();
        $path = self::ADMIN.'/'.$doc->id;
        $url = self::ORIGIN.'/documents/'.$doc->id;
        $this->get($url)->assertNotFound()->assertDontSee('Thông báo');
        $this->get($path.'/preview')->assertOk()->assertSee('Thông báo cư dân')
            ->assertSee('h1{color:green}', false)->assertSee('data:image/png;base64,AAAA', false)
            ->assertDontSee('bad()')->assertDontSee('outside.test')->assertDontSee('<form', false)
            ->assertDontSee('<iframe', false)->assertDontSee('<script', false);
        $this->forum();
        $page = $this->get(self::ADMIN)->assertSee('Board / Meetings (#19) — Mini App')->assertSee('Unmapped')
            ->assertSee('Private child (#22) — Giới hạn quyền xem');
        $this->assertMatchesRegularExpression('/<option value="22"\s+data-restricted/', $page->getContent());
        $this->post($path.'/publication', ['published' => 1])->assertSessionHasErrors('category_id');
        foreach ([21, 22, 999] as $invalid) {
            $this->post($path.'/publication', ['published' => 1, 'category_id' => $invalid])->assertSessionHasErrors('category_id');
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        $this->get($url)->assertNotFound();
        $this->post($path.'/publication', ['published' => 1, 'category_id' => 19])->assertRedirect(self::ADMIN);
        $embed = '<iframe src="'.$url.'" width="100%" height="1000" frameborder="0" style="border:none; border-radius:12px;"></iframe>';
        Http::assertSent(fn ($request) => $request->url() === 'https://forum.example.test/posts.json'
            && $request->hasHeader('Api-Username', 'editor') && $request->hasHeader('Api-Key', 'test-key')
            && $request['category'] === 19 && $request['title'] === 'Hồ bơi' && $request['raw'] === $embed);
        $this->get(self::ADMIN)->assertOk()->assertSee($url)->assertSee('Gỡ công khai')
            ->assertSee('Sao chép mã nhúng')->assertSee($embed)->assertDontSee('<iframe', false)
            ->assertSee('https://forum.example.test/t/15')->assertSee('Board / Meetings');
        $this->getJson('/api/v1/forum/categories/feedback/topics?subcategory=19&sort=latest')
            ->assertOk()->assertJsonPath('topics.0.id', '15');
        $this->post($path, [
            'title' => 'Cập nhật', 'file' => UploadedFile::fake()->createWithContent('new.htm', '<p>Updated</p>'),
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('html_documents', 1);
        auth('backend_admin')->logout();
        $this->get($path.'/preview')->assertRedirect('/admin/login');
        $this->post($path.'/publication', ['published' => 0])->assertRedirect('/admin/login');
        $this->post($path)->assertRedirect('/admin/login');
        $response = $this->get($url)->assertOk()->assertSee('Updated')->assertDontSee('Thông báo')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('X-Frame-Options');
        $this->assertStringContainsString("sandbox; default-src 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
        Http::fake(['https://forum.example.test/t/15.json' => Http::response([
            'id' => 15, 'title' => 'Notice',
            'post_stream' => ['posts' => [['post_number' => 1, 'cooked' => '<p><a class="onebox" href="'.$url.'">Notice</a></p><iframe src="https://outside.test"></iframe>']]],
        ])]);
        $topic = $this->getJson('/api/v1/forum/topics/15')->assertOk()->json('topic.html');
        $this->assertStringContainsString('href="'.$url.'"', $topic);
        $this->assertStringNotContainsString('iframe', $topic);

        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post($path.'/publication', ['published' => 0])->assertRedirect(self::ADMIN);
        $this->get($url)->assertNotFound()->assertDontSee('Updated');
        $this->post($path.'/publication', ['published' => 1])->assertRedirect(self::ADMIN);
        $this->get($url)->assertOk()->assertSee('Updated');
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_editor_can_select_dev_and_subcategories_without_any_mini_app_mapping(): void
    {
        $this->signIn();
        $this->forum();
        config(['services.discourse.interactions_api_key' => 'test-writer-key']);
        ServiceConnection::where('service', 'discourse_miniapp')->delete();
        $this->post(self::ADMIN, [
            'title' => 'Dev announcement', 'file' => UploadedFile::fake()->createWithContent('dev.html', '<p>Notice</p>'),
        ])->assertSessionHasNoErrors();
        $doc = HtmlDocument::sole();
        $this->get(self::ADMIN)->assertOk()->assertSee('Dev (#54) — Chưa gắn mục Mini App')
            ->assertSee('Dev / Demo (#55)')->assertDontSee('test-key');
        Http::assertSent(fn ($request) => $request->url() === 'https://forum.example.test/site.json'
            && $request->hasHeader('Api-Username', 'editor') && $request->hasHeader('Api-Key', 'test-key'));
        $this->post(self::ADMIN.'/'.$doc->id.'/publication', ['published' => 1, 'category_id' => 54])
            ->assertSessionHasNoErrors()->assertRedirect(self::ADMIN);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['category'] === 54
            && $request->hasHeader('Api-Key', 'test-writer-key') && $request->hasHeader('Api-Username', 'editor'));
        $this->assertSame(54, $doc->refresh()->discourse_category_id);
    }

    public function test_permission_error_identifies_writer_without_retry_or_publishing_file(): void
    {
        $this->signIn();
        $this->forum(403);
        config(['services.discourse.interactions_api_key' => 'private-test-writer']);
        $this->post(self::ADMIN, [
            'title' => 'Dev announcement', 'file' => UploadedFile::fake()->createWithContent('dev.html', '<p>Draft</p>'),
        ]);
        $doc = HtmlDocument::sole();
        $this->post(self::ADMIN.'/'.$doc->id.'/publication', ['published' => 1, 'category_id' => 54])
            ->assertSessionHasErrors('category_id');
        $this->get(self::ADMIN)->assertSee('HTTP 403')->assertSee('DISCOURSE_INTERACTIONS_API_KEY')
            ->assertSee('editor')->assertSee('Dev (#54)')->assertDontSee('private-test-writer');
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
        $this->get($doc->publicUrl())->assertNotFound();
    }

    public function test_writer_is_not_sent_to_another_forum(): void
    {
        $this->signIn();
        $this->forum();
        config(['services.discourse.interactions_api_key' => 'test-writer-key']);
        ServiceConnection::findOrFail('discourse_miniapp')->update(['base_url' => 'https://other.example.test']);
        $this->post(self::ADMIN, [
            'title' => 'Another forum', 'file' => UploadedFile::fake()->createWithContent('dev.html', '<p>Notice</p>'),
        ]);
        $this->post(self::ADMIN.'/'.HtmlDocument::sole()->id.'/publication', ['published' => 1, 'category_id' => 54])
            ->assertSessionHasNoErrors();
        Http::assertNotSent(fn ($request) => $request->hasHeader('Api-Key', 'test-writer-key'));
    }

    public function test_restricted_category_requires_explicit_public_link_confirmation(): void
    {
        $this->signIn();
        $this->forum();
        $this->post(self::ADMIN, [
            'title' => 'Public information', 'file' => UploadedFile::fake()->createWithContent('public.html', '<p>Notice</p>'),
        ]);
        $doc = HtmlDocument::sole();
        $path = self::ADMIN.'/'.$doc->id.'/publication';
        $this->post($path, ['published' => 1, 'category_id' => 22])->assertSessionHasErrors('category_id');
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        $this->post($path, ['published' => 1, 'category_id' => 22, 'confirm_public_link' => 1])
            ->assertSessionHasNoErrors()->assertRedirect(self::ADMIN);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['category'] === 22);
    }

    public function test_parent_category_has_a_latest_feed_and_failed_publication_keeps_draft_private(): void
    {
        $this->signIn();
        $this->forum(422);
        $this->getJson('/api/v1/forum/categories/feedback/topics?sort=latest')
            ->assertOk()->assertJsonPath('hot', false)->assertJsonPath('topics.0.id', '15');
        $this->post(self::ADMIN, [
            'title' => 'Notice', 'file' => UploadedFile::fake()->createWithContent('test.html', '<p>Draft</p>'),
        ])->assertSessionHasNoErrors();
        $doc = HtmlDocument::sole();
        $path = self::ADMIN.'/'.$doc->id.'/publication';
        $this->post($path, ['published' => 1, 'category_id' => 18])->assertSessionHasErrors('category_id');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['category'] === 18);
        $this->get($doc->publicUrl())->assertNotFound();
        $this->assertNull($doc->refresh()->discourse_topic_url);
    }

    public function test_legacy_report_is_readable_and_replacement_runs_only_in_isolated_viewer(): void
    {
        $this->signIn();
        $doc = new HtmlDocument;
        $doc->forceFill([
            'title' => 'Report',
            'html' => '<html><head><style>.reveal{opacity:0}</style></head><body><section class="reveal">Data</section></body></html>',
            'discourse_topic_url' => 'https://forum.example.test/t/15',
            'published' => true,
        ])->save();
        $url = $doc->publicUrl();
        $path = self::ADMIN.'/'.$doc->id;
        $this->get($url)->assertOk()->assertSee('opacity:1!important')->assertSee('Data')->assertDontSee('<script', false);

        $source = <<<'HTML'
            <html><body><button onclick="change()">Next month</button><canvas id="chart"></canvas>
            <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
            <script>function change(){ document.body.innerHTML = '<b>February</b>'; }</script>
            </body></html>
            HTML;
        $this->post($path, [
            'title' => 'Report', 'file' => UploadedFile::fake()->createWithContent('report.html', $source),
            'interactive' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame($source, $doc->refresh()->html);
        $this->assertTrue($doc->interactive);
        $this->assertSame('https://forum.example.test/t/15', $doc->discourse_topic_url);
        foreach ([$url, $path.'/preview'] as $link) {
            $response = $this->get($link)->assertOk()->assertSee('sandbox="allow-scripts"', false)->assertSee('srcdoc="', false)
                ->assertDontSee('<script', false)->assertDontSee('cdn.jsdelivr.net')
                ->assertSee('Chart.js v4.5.1')->assertSee('<b>February</b>');
            $policy = $response->headers->get('Content-Security-Policy');
            $this->assertStringContainsString('sandbox allow-scripts;', $policy);
            $this->assertStringContainsString("default-src 'none'", $policy);
            $this->assertStringNotContainsString('allow-same-origin', $policy);
        }
        $this->post($path, [
            'title' => 'Report', 'file' => UploadedFile::fake()->createWithContent('static.html', '<p>Static</p><script>run()</script>'),
        ])->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('Static')->assertDontSee('run()')->assertDontSee('srcdoc');
        $this->assertFalse($doc->refresh()->interactive);
    }

    public function test_interactive_phone_view_reveals_long_sections_without_disabling_chart_scripts(): void
    {
        $source = <<<'HTML'
            <html><head><style>.reveal{opacity:0}</style></head><body>
            <canvas id="chart"></canvas><section class="reveal">After chart</section>
            <script>document.querySelector('canvas').getContext('2d')</script>
            </body></html>
            HTML;
        $doc = new HtmlDocument;
        $doc->forceFill(['title' => 'Report', 'html' => $source, 'published' => true, 'interactive' => true])->save();
        $page = $this->get($doc->publicUrl())->assertOk();
        $viewer = new \DOMDocument;
        $viewer->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $frame = $viewer->getElementsByTagName('iframe')->item(0);
        $this->assertSame('allow-scripts', $frame->getAttribute('sandbox'));
        $srcdoc = $frame->getAttribute('srcdoc');
        $this->assertStringContainsString('@media (max-width: 768px), (pointer: coarse)', $srcdoc);
        $this->assertStringContainsString('section.reveal', $srcdoc);
        $this->assertStringContainsString('opacity: 1 !important', $srcdoc);
        $this->assertStringContainsString("getContext('2d')", $srcdoc);
        $this->assertStringNotContainsString('chart-canvas-wrap>canvas', $srcdoc);
        $this->assertSame($source, $doc->refresh()->html);
    }

    public function test_embedded_report_is_published_only_and_uses_one_isolated_document(): void
    {
        $doc = new HtmlDocument;
        $source = '<!doctype html><html><body><section class="reveal">Report</section>'
            .'<script src="https://cdn.jsdelivr.net/npm/chart.js"></script><script>changeMonth()</script></body></html>';
        $doc->forceFill(['title' => 'Report', 'html' => $source, 'published' => false, 'interactive' => true])->save();
        $url = '/api/v1/documents/'.$doc->id;
        $this->getJson($url.'?view=embed')->assertNotFound()->assertJsonMissingPath('srcdoc');
        $doc->forceFill(['published' => true])->save();
        $this->getJson($url)->assertOk()->assertJsonMissingPath('srcdoc')->assertDontSee('changeMonth()');
        $report = $this->getJson($url.'?view=embed')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->json('srcdoc');
        $this->assertStringContainsString("default-src 'none'", $report);
        $this->assertStringContainsString('celadon:document-height', $report);
        $this->assertStringContainsString('ResizeObserver', $report);
        $this->assertStringContainsString('Chart.js v4.5.1', $report);
        $this->assertStringContainsString('changeMonth()', $report);
        $this->assertStringNotContainsString('cdn.jsdelivr.net', $report);
        $this->assertStringNotContainsString('<iframe', $report);
        $this->assertSame(1, substr_count($report, '<!doctype html>'));

        $doc->forceFill(['html' => '<p>Static</p>', 'interactive' => false])->save();
        $static = $this->getJson($url.'?view=embed')->assertOk()->json('srcdoc');
        $this->assertStringContainsString("script-src 'nonce-", $static);
        $this->assertStringNotContainsString("script-src 'unsafe-inline'", $static);
        $this->assertStringContainsString('celadon:document-height', $static);
    }

    public function test_static_report_recognizes_indented_controls_after_buttons_are_removed(): void
    {
        $doc = new HtmlDocument;
        $doc->forceFill([
            'title' => 'Report', 'published' => true,
            'html' => '<html><head></head><body><nav class="toc-strip">  </nav>'
                .'<div class="filter-row" role="group">  </div><section id="sec-months">'
                .'<div class="month-grid" role="tablist">'."\n   \t".'</div>'
                .'<div class="month-detail-panel">January</div></section>'
                .'<div class="month-grid">Keep this text</div></body></html>',
        ])->save();
        $this->get($doc->publicUrl())->assertOk()
            ->assertSee('<nav class="toc-strip"></nav>', false)
            ->assertSee('<div class="filter-row" role="group"></div>', false)
            ->assertSee('<div class="month-grid" role="tablist"></div>', false)
            ->assertSee('Bản tĩnh chỉ hiển thị thông tin tháng đã lưu.')
            ->assertSee('January')->assertSee('Keep this text');
    }

    public function test_interactive_upload_cannot_escape_viewer_and_draft_is_not_public(): void
    {
        $this->signIn();
        $this->post(self::ADMIN, [
            'title' => 'Preview', 'interactive' => 1,
            'file' => UploadedFile::fake()->createWithContent('draft.html', '<p>Text</p>"></iframe><script>run()</script>'),
        ])->assertSessionHasNoErrors();
        $doc = HtmlDocument::sole();
        $this->get($doc->publicUrl())->assertNotFound()->assertDontSee('run()');
        $this->get(self::ADMIN.'/'.$doc->id.'/preview')->assertOk()
            ->assertSee('run()')->assertDontSee('</iframe><script>', false);
    }

    public function test_rejects_invalid_or_empty_uploads(): void
    {
        $this->signIn();
        foreach ([
            UploadedFile::fake()->createWithContent('file.txt', '<h1>Wrong extension</h1>'),
            UploadedFile::fake()->createWithContent('file.html', 'plain text'),
            UploadedFile::fake()->createWithContent('file.html', "<p>\xff</p>"),
            UploadedFile::fake()->createWithContent('file.html', '<script>nothing()</script>'),
            UploadedFile::fake()->create('large.html', 3073),
        ] as $file) {
            $this->post(self::ADMIN, ['title' => 'Test', 'file' => $file])->assertSessionHasErrors('file');
        }
        $this->assertDatabaseCount('html_documents', 0);
    }

    public function test_local_development_url_shows_setup_warning(): void
    {
        $this->signIn();
        config(['app.url' => 'http://localhost']);
        $this->get(self::ADMIN)->assertOk()->assertSee('VITE_API_BASE_URL');
    }

    public function test_discourse_archive_contains_initializer_scoped_to_this_server(): void
    {
        $this->signIn();
        $response = $this->get(self::ADMIN.'/component')->assertOk()->assertDownload('celadon-html-documents.zip');
        $path = sys_get_temp_dir().'/test-'.Str::uuid().'.zip';
        file_put_contents($path, $response->getContent());
        try {
            $zip = new PharData($path);
            $this->assertTrue(json_decode($zip['about.json']->getContent(), true)['component']);
            $module = $zip['javascripts/discourse/api-initializers/celadon-documents.js']->getContent();
            $this->assertStringContainsString('api.decorateCookedElement', $module);
            $this->assertStringContainsString('frame.setAttribute("sandbox", "allow-scripts")', $module);
            $this->assertStringContainsString('viewer.append(open, frame)', $module);
            $this->assertStringNotContainsString('allow-same-origin', $module);
            $this->assertStringNotContainsString('innerHTML', $module);
            $this->assertStringContainsString('embedDocuments(element, "'.self::ORIGIN.'")', $module);
            unset($zip);
        } finally {
            unlink($path);
        }
    }

    public function test_admin_can_save_publish_and_relink_an_external_html_document(): void
    {
        $this->signIn();
        $this->forum();
        $external = 'https://a6a-discourse-cdn.alnataplus.com/BCVH/A6A_Bao_cao_van_hanh_2024.html#sec-cases';

        $this->post(self::ADMIN.'/external', ['title' => 'Báo cáo vận hành 2024', 'external_url' => $external])
            ->assertSessionHasNoErrors()->assertRedirect(self::ADMIN);
        $doc = HtmlDocument::sole();
        $this->assertSame($external, $doc->external_url);
        $this->assertSame('', $doc->html);
        $this->assertFalse($doc->published);
        $this->assertSame($external, $doc->publicUrl());
        $this->get(self::ADMIN)->assertOk()->assertSee('HTML từ link ngoài')
            ->assertSee($external)->assertDontSee('Bản tĩnh · Cập nhật');

        // The link itself is embedded directly in an iframe, like library uploads.
        $embed = '<iframe src="'.$external.'" width="100%" height="1000" frameborder="0" style="border:none; border-radius:12px;"></iframe>';
        $this->assertSame($embed, $doc->discourseEmbed());

        // Drafts are not public; preview goes straight to the linked page.
        $this->get('/documents/'.$doc->id)->assertNotFound();
        $this->get(self::ADMIN.'/'.$doc->id.'/preview')->assertRedirect($external);

        // Linked documents do not depend on this backend's public APP_URL.
        config(['app.url' => 'http://localhost']);
        $this->post(self::ADMIN.'/'.$doc->id.'/publication', ['published' => 1, 'category_id' => 19])
            ->assertSessionHasNoErrors()->assertRedirect(self::ADMIN);
        Http::assertSent(fn ($request) => $request->url() === 'https://forum.example.test/posts.json'
            && $request['category'] === 19 && $request['raw'] === $embed);
        $this->assertTrue($doc->refresh()->published);
        $this->assertSame('https://forum.example.test/t/15', $doc->discourse_topic_url);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), '/posts.json')));

        $this->get('/documents/'.$doc->id)->assertRedirect($external);
        Http::fake(['https://a6a-discourse-cdn.alnataplus.com/*' => Http::response(
            '<section id="sec-cases">Full report</section>', 200, ['Content-Type' => 'text/html']
        )]);
        $embedResponse = $this->getJson('/api/v1/documents/'.$doc->id.'?view=embed')
            ->assertOk()->assertJsonPath('url', $external);
        $this->assertStringContainsString('Full report', $embedResponse->json('srcdoc'));
        $this->assertStringContainsString('celadon:document-height', $embedResponse->json('srcdoc'));
        $this->getJson('/api/v1/documents/'.$doc->id)->assertOk()
            ->assertJsonPath('url', $external)
            ->assertJsonPath('html', '<p><a href="'.$external.'" target="_blank" rel="noopener noreferrer">Xem tài liệu đính kèm</a></p>');

        // The Mini App turns the registered linked iframe into an open-document link.
        Http::fake(['https://forum.example.test/t/15.json' => Http::response([
            'id' => 15, 'title' => 'Báo cáo vận hành 2024',
            'post_stream' => ['posts' => [['post_number' => 1, 'cooked' => '<p>Report</p>'.$embed]]],
        ])]);
        $this->getJson('/api/v1/forum/topics/15')->assertOk()->assertJsonPath('topic.html',
            '<p>Report</p><a href="http://localhost/documents/'.$doc->id.'" target="_blank" rel="noopener noreferrer">Xem tài liệu đính kèm</a>');

        $this->get(self::ADMIN)->assertOk()->assertSee('Ẩn link trong Mini App');
        Http::fake();
        $this->post(self::ADMIN.'/'.$doc->id.'/publication', ['published' => 0])
            ->assertSessionHas('status', 'Đã ẩn link trong Mini App. Bài Discourse và tài liệu tại nguồn vẫn giữ nguyên.');
        $this->get('/documents/'.$doc->id)->assertNotFound();
        $this->post(self::ADMIN.'/'.$doc->id.'/publication', ['published' => 1])
            ->assertSessionHas('status', 'Đã bật lại link tài liệu cho Mini App.');
        $this->get('/documents/'.$doc->id)->assertRedirect($external);
        Http::assertNothingSent();

        // Editing the link keeps the already-posted Discourse topic untouched.
        $replacement = 'https://cdn.example.test/BCVH/bao-cao-2025.html';
        $this->post(self::ADMIN.'/'.$doc->id.'/external', ['title' => 'Báo cáo vận hành 2025', 'external_url' => $replacement])
            ->assertSessionHasNoErrors()->assertRedirect(self::ADMIN);
        $doc->refresh();
        $this->assertSame($replacement, $doc->external_url);
        $this->assertTrue($doc->published);
        $this->assertSame('https://forum.example.test/t/15', $doc->discourse_topic_url);
    }


    public function test_external_html_link_validation_rejects_unsafe_urls(): void
    {
        $this->signIn();
        foreach ([
            'http://cdn.example.test/report.html',
            'https://user:secret@cdn.example.test/report.html',
            'https://localhost/report.html',
            'https://127.0.0.1/report.html',
            'https://10.0.0.5/report.html',
            'not-a-url',
        ] as $url) {
            $this->post(self::ADMIN.'/external', ['title' => 'Test', 'external_url' => $url])
                ->assertSessionHasErrors('external_url');
        }
        $this->assertDatabaseCount('html_documents', 0);
    }
}
