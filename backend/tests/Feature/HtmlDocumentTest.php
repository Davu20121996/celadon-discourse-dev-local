<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\HtmlDocument;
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
        config(['auth.backend_admin.enabled' => true, 'app.url' => self::ORIGIN]);
    }

    private function signIn(): void
    {
        $admin = new BackendAdmin;
        $admin->forceFill(['id' => 1, 'email' => 'docs@example.test', 'password' => 'test-password-docs'])->save();
        $this->actingAs($admin, 'backend_admin');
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
        $this->post($path.'/publication', ['published' => 1])->assertRedirect(self::ADMIN);
        $this->get(self::ADMIN)->assertOk()->assertSee($url)->assertSee('Gỡ công khai');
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

        config(['bridge.discourse.callback' => 'https://forum.example.test/session/sso_login']);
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
            $this->assertStringContainsString('embedDocuments(element, "'.self::ORIGIN.'")', $module);
            unset($zip);
        } finally {
            unlink($path);
        }
    }
}
