<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Services\MiniAppContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MiniAppContentTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://testacct.r2.cloudflarestorage.com/miniapp-test/miniapp/v1/';

    public function test_admin_publishes_content_and_images_to_r2(): void
    {
        config([
            'auth.backend_admin.enabled' => true,
            'miniapp.r2' => [
                'endpoint' => 'https://testacct.r2.cloudflarestorage.com',
                'bucket' => 'miniapp-test',
                'key' => 'testaccess',
                'secret' => 'fake-test-secret',
            ],
        ]);
        $this->travelTo(now()->setDate(2026, 12, 5)->setTime(3, 4, 5));
        $objects = [];
        $rejectManifestWrite = false;
        Http::preventStrayRequests();
        Http::fake([self::BASE.'*' => function (Request $request) use (&$objects, &$rejectManifestWrite) {
            $key = substr($request->url(), strlen(self::BASE));
            if ($request->method() === 'GET') {
                return isset($objects[$key])
                    ? Http::response($objects[$key])
                    : Http::response('<Error><Code>NoSuchKey</Code></Error>', 404);
            }

            if ($key === 'content.json' && $rejectManifestWrite) {
                return Http::response('<Error><Code>InternalError</Code></Error>', 500);
            }
            $objects[$key] = $request->body();

            return Http::response('', 200);
        }]);

        $path = '/admin/miniapp-content';
        $this->get($path)->assertRedirect('/admin/login');
        $this->post($path, [])->assertRedirect('/admin/login');
        $admin = new BackendAdmin;
        $admin->forceFill(['id' => 1, 'email' => 'content@example.test', 'password' => 'test-password-content'])->save();
        $this->actingAs($admin, 'backend_admin');
        $this->get('/admin')->assertSee('Chỉnh giao diện Mini App');
        $this->get($path)->assertOk()->assertSee('Chữ vàng dòng 1')->assertSee('Ảnh nền header')
            ->assertSee('slides[banner-events][image]')->assertDontSee('fake-test-secret');

        $content = app(MiniAppContent::class)->defaults();
        $tooLong = $content;
        $tooLong['slides']['banner-events']['heading'] = str_repeat('a', 41);
        $tooLong['slides']['banner-events']['description'] = str_repeat('b', 71);
        $this->post($path, $tooLong)->assertSessionHasErrors([
            'slides.banner-events.heading', 'slides.banner-events.description',
        ]);
        config(['bridge.discourse.callback' => 'https://forum.example.test/session/sso_login']);
        $content['slides']['banner-events']['topic'] = 'https://other.test/t/test/123';
        $this->post($path, $content)->assertSessionHasErrors('slides.banner-events.topic');
        $content['slides']['banner-events']['topic'] = 'https://forum.example.test/t/test/123/2';
        $content['hero']['contact_topic'] = 'https://other.test/t/contact/456';
        $this->post($path, $content)->assertSessionHasErrors('hero.contact_topic');
        $content['hero']['contact_topic'] = 'https://forum.example.test/t/contact/456';
        $content['hero']['line1'] = 'Chào cư dân';
        $content['hero']['logo'] = UploadedFile::fake()->image('logo.png', 80, 25);
        $content['slides']['banner-events']['heading'] = 'Lịch sinh hoạt mới';
        $content['slides']['banner-events']['image'] = UploadedFile::fake()->image('events.jpg', 120, 70);
        $this->post($path, $content)->assertRedirect($path)->assertSessionHas('miniapp_content_saved');
        $this->assertCount(3, $objects);
        $stored = json_decode($objects['content.json'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Chào cư dân', $stored['hero']['line1']);

        $public = $this->getJson('/api/v1/miniapp/content')->assertOk()
            ->assertJsonPath('slides.banner-events.topic_id', '123')
            ->assertJsonPath('hero.contact_topic_id', '456')
            ->assertJsonPath('slides.banner-events.heading', 'Lịch sinh hoạt mới')
            ->assertJsonPath('hero.line1', 'Chào cư dân')->assertJsonMissingPath('revision')
            ->assertDontSee('fake-test-secret');
        $logoPath = parse_url($public->json('hero.logo_url'), PHP_URL_PATH);
        $this->get($logoPath)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertContent($objects['images/'.$stored['hero']['logo']]);
        $this->get('/api/v1/miniapp/content/images/content.json')->assertNotFound();

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === self::BASE.'content.json'
            && $request->hasHeader('Authorization', 'AWS4-HMAC-SHA256 Credential=testaccess/20261205/auto/s3/aws4_request, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=061859b9ae1e722becd9e2f388ebe03f73488b8ef0367e433694862f584c17d1'));
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->hasHeader('Content-Type', 'image/png')
            && $request->hasHeader('X-Amz-Content-Sha256', hash('sha256', $request->body())));

        $this->from($path)->post($path, $content)->assertSessionHasErrors('revision');
        $next = app(MiniAppContent::class)->defaults();
        $next['revision'] = $stored['revision'];
        $next['hero']['line1'] = 'Nội dung thử cập nhật';
        $next['hero']['reset_logo'] = true;
        $next['hero']['contact_topic'] = '';
        $rejectManifestWrite = true;
        $this->post($path, $next)->assertSessionHasErrors('storage');
        $this->assertSame($stored, json_decode($objects['content.json'], true, flags: JSON_THROW_ON_ERROR));

        $rejectManifestWrite = false;
        $this->post($path, $next)->assertSessionHas('miniapp_content_saved');
        $this->getJson('/api/v1/miniapp/content')->assertOk()->assertJsonPath('hero.logo_url', null)
            ->assertJsonPath('hero.contact_topic_id', null)
            ->assertJsonPath('hero.line1', 'Nội dung thử cập nhật');
    }

    public function test_public_content_uses_defaults_without_r2(): void
    {
        config(['miniapp.r2.endpoint' => '']);
        Http::preventStrayRequests();

        $this->getJson('/api/v1/miniapp/content')->assertOk()
            ->assertJsonPath('hero.line1', 'Kết nối cư dân · Chia sẻ giá trị')
            ->assertJsonPath('hero.logo_url', null)
            ->assertJsonPath('slides.banner-events.title', 'Sự kiện cư dân');
        Http::assertNothingSent();
    }

    public function test_admin_publishes_content_and_images_without_r2(): void
    {
        config(['auth.backend_admin.enabled' => true, 'miniapp.r2.endpoint' => '']);
        Http::preventStrayRequests();
        $admin = new BackendAdmin;
        $admin->forceFill(['id' => 1, 'email' => 'content@example.test', 'password' => 'test-password-content'])->save();
        $this->actingAs($admin, 'backend_admin');

        $path = '/admin/miniapp-content';
        $this->get($path)->assertOk()->assertSee('lưu vào cơ sở dữ liệu')->assertSee('hiệu ứng sáng vàng')
            ->assertDontSee('disabled');

        $data = app(MiniAppContent::class)->defaults();
        $data['hero']['logo'] = UploadedFile::fake()->image('brand.png', 400, 120);
        $data['hero']['line1'] = 'Chào mừng cư dân';
        $data['slides']['banner-events']['image'] = UploadedFile::fake()->image('events.jpg', 180, 100);
        $logo = $data['hero']['logo']->get();
        $banner = $data['slides']['banner-events']['image']->get();
        $this->post($path, $data)->assertRedirect($path)->assertSessionHas('miniapp_content_saved');

        $public = $this->getJson('/api/v1/miniapp/content')->assertOk()
            ->assertJsonPath('hero.line1', 'Chào mừng cư dân')->assertJsonMissingPath('revision');
        $logoPath = parse_url($public->json('hero.logo_url'), PHP_URL_PATH);
        $bannerPath = parse_url($public->json('slides.banner-events.image_url'), PHP_URL_PATH);
        $this->get($logoPath)->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent($logo);
        $this->get($bannerPath)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertContent($banner);
        $this->from($path)->post($path, $data)->assertSessionHasErrors('revision');
        $this->assertDatabaseCount('miniapp_content_objects', 3);
        Http::assertNothingSent();

        // Keep the published layout and its images readable when a new R2 bucket is configured.
        config(['miniapp.r2' => [
            'endpoint' => 'https://testacct.r2.cloudflarestorage.com',
            'bucket' => 'miniapp-test',
            'key' => 'testaccess',
            'secret' => 'fake-test-secret',
        ]]);
        Http::fake([self::BASE.'*' => Http::response('<Error><Code>NoSuchKey</Code></Error>', 404)]);
        $this->getJson('/api/v1/miniapp/content')->assertOk()->assertJsonPath('hero.logo_url', $public->json('hero.logo_url'));
        $this->get($logoPath)->assertOk()->assertContent($logo);
    }
}
