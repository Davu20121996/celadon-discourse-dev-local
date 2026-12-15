<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ForumEmojiTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'http://forum_web/emojis.json';
    private const API = '/api/v1/forum/emojis';

    protected function setUp(): void
    {
        parent::setUp();
        config(['bridge.discourse.callback' => '', 'services.discourse.base_url' => 'https://forum.example.test',
            'services.discourse.internal_url' => 'http://forum_web:80']);
        Http::preventStrayRequests();
    }

    public function test_catalog_uses_internal_http_deduplicates_and_serves_all_pages_without_upstream_calls(): void
    {
        $this->getJson(self::API)->assertStatus(503);
        Http::assertNothingSent();
        $faces = array_map(fn ($i) => ['name' => 'face_'.$i, 'url' => '/images/emoji/twitter/face_'.$i.'.png?v=16',
            'group' => 'smileys_&_emotion', 'tonable' => false, 'animated' => true], range(1, 1892));
        $faces[] = $faces[0];
        Http::fake([self::SOURCE => Http::response([
            'smileys_&_emotion' => $faces,
            'activities' => [['name' => 'piñata', 'url' => '/images/emoji/twitter/piñata.png?v=16']],
            'custom' => [['name' => 'logo', 'url' => '//cdn.example.test/logo.png']],
        ])]);
        $this->artisan('forum:sync-emojis --if-due')->assertSuccessful();
        $this->artisan('forum:sync-emojis --if-due')->assertSuccessful();
        $this->assertDatabaseCount('discourse_emojis', 1894);
        $this->assertDatabaseHas('discourse_emojis', ['position' => 0, 'name' => 'face_1', 'animated' => true]);
        $first = $this->getJson(self::API)->assertOk()->assertJsonCount(56, 'items')
            ->assertJsonPath('groups', ['smileys_&_emotion', 'activities', 'custom'])
            ->assertJsonPath('items.0.url', 'https://forum.example.test/images/emoji/twitter/face_1.png?v=16')
            ->assertJsonPath('more', true)->json();
        $names = array_column($first['items'], 'name');
        for ($i = 2; $i <= 34; $i++) {
            $next = $this->getJson(self::API.'?page='.$i)->assertOk()->assertJsonPath('more', $i < 34)
                ->assertJsonPath('version', $first['version'])->json();
            array_push($names, ...array_column($next['items'], 'name'));
        }
        $this->assertCount(1894, array_unique($names));
        $this->getJson(self::API.'?q=pinata')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.url', 'https://forum.example.test/images/emoji/twitter/pi%C3%B1ata.png?v=16');
        $this->getJson(self::API.'?group=custom')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.url', 'https://cdn.example.test/logo.png');
        $this->getJson(self::API.'?group=smileys_%26_emotion&q=logo')->assertOk()->assertJsonCount(0, 'items');
        $this->getJson(self::API.'?q=%25')->assertOk()->assertJsonCount(0, 'items');
        $this->getJson(self::API.'?page=0')->assertUnprocessable();
        $this->getJson(self::API.'?group=invalid')->assertUnprocessable();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === self::SOURCE && $r->hasHeader('Host', 'forum.example.test')
            && ! $r->hasHeader('Api-Key') && ! $r->hasHeader('Api-Username'));
    }

    public function test_bad_sync_keeps_last_catalog_and_success_replaces_old_cached_pages(): void
    {
        $old = ['name' => '+1', 'url' => '/images/emoji/like.png'];
        $new = ['name' => 'heart', 'url' => '/images/emoji/heart.png'];
        Http::fake([self::SOURCE => Http::sequence()->push(['faces' => [$old]])->push([], 503)
            ->push(['faces' => []])->push(['faces' => [$new, ['name' => 'bad', 'url' => 'javascript:x']]])
            ->push(['faces' => [$new]])]);
        $this->artisan('forum:sync-emojis')->assertSuccessful();
        $version = $this->getJson(self::API)->assertOk()->json('version');
        for ($i = 0; $i < 3; $i++) {
            $this->artisan('forum:sync-emojis')->assertFailed();
            $this->getJson(self::API)->assertOk()->assertJsonPath('items.0.name', '+1');
        }
        $this->travel(7)->hours();
        $this->artisan('forum:sync-emojis --if-due')->assertSuccessful();
        $this->assertDatabaseCount('discourse_emojis', 1);
        $this->assertNotSame($version, $this->getJson(self::API)->assertOk()->assertJsonPath('items.0.name', 'heart')->json('version'));
        config(['services.discourse.base_url' => 'https://another.example.test']);
        $this->getJson(self::API)->assertStatus(503);
    }

    public function test_cooked_comment_keeps_the_emoji_image_for_accented_filenames(): void
    {
        $html = app(\App\Services\PublicForumContent::class)->sanitizeHtml(
            '<img class="emoji" src="/images/emoji/twitter/piñata.png?v=16" alt=":piñata:">', 'https://forum.example.test');
        $this->assertStringContainsString('src="https://forum.example.test/images/emoji/twitter/pi%C3%B1ata.png?v=16"', $html);
        $this->assertStringContainsString('class="emoji"', $html);
    }
}
