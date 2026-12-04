<?php

namespace Tests\Feature;

use App\Models\ServiceConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PublicForumTest extends TestCase
{
    use RefreshDatabase;

    public function test_feed_uses_guest_api_and_keeps_only_public_topic_fields(): void
    {
        config([
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'services.discourse.api_key' => 'test-admin-key',
            'services.discourse.api_username' => 'test-admin',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/latest.json?per_page=20' => Http::response([
                'topic_list' => ['topics' => [
                    ['id' => 15, 'title' => 'Pool &amp; garden', 'posts_count' => 4, 'posters' => ['unused']],
                    ['id' => 16, 'title' => 'Unlisted', 'visible' => false],
                    ['id' => 17, 'title' => 'Direct message', 'archetype' => 'private_message'],
                ]],
            ]),
        ]);

        $this->getJson('/api/v1/forum/topics')->assertOk()->assertExactJson(['topics' => [
            ['id' => '15', 'title' => 'Pool & garden', 'replies' => 3],
        ]]);
        $this->getJson('/api/v1/forum/topics')->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Api-Key')
            && ! $request->hasHeader('Api-Username') && ! $request->hasHeader('Authorization')
            && ! $request->hasHeader('Cookie'));
    }

    public function test_configured_banner_loads_only_the_first_post_as_text(): void
    {
        ServiceConnection::create([
            'service' => 'discourse_miniapp',
            'base_url' => 'https://forum.example.test',
            'credentials' => ['secret' => 'unused', 'topics' => ['banner-pool' => '15']],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/t/15.json' => Http::response([
                'id' => 15, 'title' => 'Pool opening hours', 'posts_count' => 2,
                'post_stream' => ['posts' => [
                    ['post_number' => 2, 'cooked' => '<p>A reply</p>'],
                    ['post_number' => 1, 'name' => 'Management', 'cooked' =>
                        '<p>Open daily.</p><script>hidden()</script><p>Bring your ID &amp; towel.</p>'],
                ]],
            ]),
        ]);

        $this->getJson('/api/v1/forum/topics/banner-pool?topic_id=16')->assertOk()->assertExactJson(['topic' => [
            'id' => '15', 'title' => 'Pool opening hours', 'author' => 'Management',
            'body' => "Open daily.\n\nBring your ID & towel.", 'replies' => 1,
        ]]);
    }

    public function test_guest_forbidden_topic_does_not_fall_back_to_authenticated_api(): void
    {
        config(['bridge.discourse.callback' => 'https://forum.example.test/session/sso_login']);
        Http::preventStrayRequests();
        Http::fake(['https://forum.example.test/t/15.json' => Http::response(['secret' => 'Restricted topic'], 403)]);

        $this->getJson('/api/v1/forum/topics/15')->assertNotFound()->assertDontSee('Restricted topic');
        $this->getJson('/api/v1/forum/topics/not-in-catalog?topic_id=15')->assertNotFound();

        Http::assertSentCount(1);
    }
}
