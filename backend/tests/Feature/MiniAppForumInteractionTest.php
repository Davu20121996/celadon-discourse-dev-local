<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\ForumInteraction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MiniAppForumInteractionTest extends TestCase
{
    use RefreshDatabase;

    private const FORUM = 'https://forum.example.test';

    private const API = '/api/v1/auth/zalo/miniapp/forum';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bridge.mock_mode' => false,
            'services.zalo.miniapp_app_secret' => 'miniapp-secret',
            'services.discourse.base_url' => self::FORUM,
            'services.discourse.api_key' => 'directory-key',
            'services.discourse.api_username' => 'directory-user',
            'services.discourse.interactions_api_key' => 'writer-key',
        ]);
        Http::preventStrayRequests();
    }

    public function test_verified_resident_can_queue_comments_and_hearts_under_their_discourse_account(): void
    {
        $raw = 'Một bình luận của cư dân trên bài viết.';
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => fn (Request $request) => Http::response([
                'id' => $request->hasHeader('access_token', 'another-resident') ? 'other-zalo-user' : 'zalo-resident',
            ]),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => Http::response($this->topic()),
            self::FORUM.'/posts.json' => function (Request $request) use ($raw) {
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));
                $this->assertSame(42, $request['topic_id']);
                $this->assertStringStartsWith($raw, $request['raw']);
                $this->assertStringEndsWith('<!-- miniapp:'.ForumInteraction::where('kind', 'comment')->sole()->id.' -->', $request['raw']);

                return Http::response(['id' => 77, 'topic_id' => 42, 'user_id' => 92]);
            },
            self::FORUM.'/posts/15.json' => Http::response(['id' => 15, 'topic_id' => 42, 'actions_summary' => []]),
            self::FORUM.'/post_actions.json' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));
                $this->assertSame(['id' => 15, 'post_action_type_id' => 2], $request->data());

                return Http::response(['id' => 15]);
            },
        ]);
        $credentials = ['access_token' => 'zalo-test-token'];
        $this->postJson(self::API.'/account', $credentials)->assertOk()->assertJsonPath('registered', true);
        $form = $credentials + ['request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => $raw, 'username' => 'admin'];
        $url = self::API.'/42/actions';
        $receipt = $this->postJson($url, $form)->assertAccepted()->assertJsonPath('data.status', 'queued')->json('data.id');
        $this->postJson($url, $form)->assertAccepted()->assertJsonPath('data.id', $receipt);
        $this->postJson($url, $credentials + ['request_id' => (string) Str::uuid(), 'kind' => 'heart'])->assertAccepted();
        $this->assertDatabaseCount('jobs', 2);
        $this->assertStringNotContainsString($raw, ForumInteraction::findOrFail($receipt)->getRawOriginal('body'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_starts_with($request->url(), self::FORUM));
        $this->postJson(self::API.'/42/status', ['access_token' => 'another-resident'])->assertOk()->assertExactJson(['data' => []]);

        $this->work();
        $this->work();
        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseHas('forum_interactions', ['id' => $receipt, 'status' => 'sent', 'discourse_post_id' => '77']);
        $this->assertDatabaseHas('forum_interactions', ['kind' => 'heart', 'status' => 'sent', 'discourse_post_id' => '15']);
        $this->postJson(self::API.'/42/status', $credentials)->assertOk()->assertJsonCount(2, 'data')->assertDontSee($raw);
    }

    public function test_account_gate_and_private_topic_never_enqueue(): void
    {
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::sequence()
                ->push([], 404)->push([], 404)->push(['user' => ['id' => 92, 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => Http::response([], 403),
        ]);
        $credentials = ['access_token' => 'zalo-test-token'];
        $this->postJson(self::API.'/account', $credentials)->assertOk()->assertJsonPath('registered', false);
        $action = $credentials + ['request_id' => (string) Str::uuid(), 'kind' => 'heart'];
        $this->postJson(self::API.'/42/actions', $action)->assertConflict()->assertJsonPath('error', 'forum_account_required');
        $this->postJson(self::API.'/42/actions', $action)->assertNotFound();
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_worker_reconciles_a_comment_when_upstream_replies_with_a_gateway_error(): void
    {
        $raw = 'Bình luận đã đến Discourse.';
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => Http::sequence()->push($this->topic())->push($this->topic())->push($this->topic([15, 77])),
            self::FORUM.'/posts.json' => Http::response([], 502),
            self::FORUM.'/t/42/posts.json*' => fn () => Http::response(['post_stream' => ['posts' => [[
                'id' => 77, 'user_id' => 92, 'raw' => $raw."\n\n<!-- miniapp:".ForumInteraction::sole()->id.' -->',
            ]]]]),
        ]);
        $this->postJson(self::API.'/42/actions', [
            'access_token' => 'zalo-test-token', 'request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => $raw,
        ])->assertAccepted();
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['status' => 'queued', 'last_error' => 'http_502']);
        $this->travel(21)->seconds();
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['status' => 'sent', 'discourse_post_id' => '77']);
        $writes = Http::recorded(fn (Request $request) => $request->url() === self::FORUM.'/posts.json');
        $this->assertCount(1, $writes);
    }

    public function test_reply_uses_the_verified_public_comment_number_in_the_same_topic(): void
    {
        $parent = ['id' => 40, 'topic_id' => 42, 'post_number' => 6, 'post_type' => 1, 'cooked' => 'Public comment'];
        $hidden = ['id' => 41, 'topic_id' => 42, 'post_number' => 7, 'post_type' => 1, 'hidden' => true, 'cooked' => 'Hidden'];
        $topic = $this->topic([15, 40, 41]);
        $topic['post_stream']['posts'][] = $parent;
        $topic['post_stream']['posts'][] = $hidden;
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => Http::response($topic),
            self::FORUM.'/t/42/posts.json*' => fn () => Http::response(['post_stream' => ['posts' => [$parent]]]),
            self::FORUM.'/posts.json' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));
                $this->assertSame(42, $request['topic_id']);
                $this->assertSame(6, $request['reply_to_post_number']);

                return Http::response(['id' => 89, 'topic_id' => 42, 'user_id' => 92]);
            },
        ]);
        $form = ['access_token' => 'zalo-test-token', 'kind' => 'comment', 'body' => 'Phản hồi của cư dân.'];
        $url = self::API.'/42/actions';
        foreach (['41', '109'] as $unavailableId) {
            $this->postJson($url, $form + ['request_id' => (string) Str::uuid(), 'reply_to_post_id' => $unavailableId])
                ->assertUnprocessable()->assertJsonPath('error', 'forum_reply_target_unavailable');
        }
        $this->assertDatabaseEmpty('jobs');
        $receipt = ['request_id' => (string) Str::uuid(), 'reply_to_post_id' => '40'];
        $this->postJson($url, $form + $receipt + ['reply_to_post_number' => 999])->assertAccepted()
            ->assertJsonPath('data.reply_to_post_id', '40');
        $this->postJson($url, $form + ['request_id' => $receipt['request_id']])->assertConflict();

        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['reply_to_post_id' => '40', 'status' => 'sent', 'discourse_post_id' => '89']);
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_admin_log_hides_comment_content_and_prunes_only_finalized_rows_after_three_days(): void
    {
        config(['auth.backend_admin.enabled' => true, 'auth.backend_admin.email' => 'admin@example.test',
            'auth.backend_admin.password' => 'example-admin-password']);
        $this->artisan('backend:sync-admin')->assertSuccessful();
        $base = [
            'forum_key' => hash('sha256', self::FORUM), 'discourse_user_id' => '92', 'topic_id' => '42',
            'first_post_id' => '15', 'kind' => 'comment', 'body' => 'Nội dung không có trong nhật ký.',
        ];
        $old = ForumInteraction::create($base + ['request_id' => (string) Str::uuid(), 'status' => 'sent', 'finished_at' => now()->subDays(4)]);
        $recent = ForumInteraction::create($base + ['request_id' => (string) Str::uuid(), 'status' => 'failed', 'finished_at' => now()->subDays(2)]);
        $pending = ForumInteraction::create($base + ['request_id' => (string) Str::uuid(), 'created_at' => now()->subDays(4)]);

        $this->get('/admin/forum-interactions')->assertRedirect('/admin/login');
        $this->actingAs(BackendAdmin::sole(), 'backend_admin')->get('/admin/forum-interactions?topic=42&status=failed&receipt='.$recent->id)
            ->assertOk()->assertSee($recent->id)->assertDontSee($base['body'])->assertDontSee($pending->id);
        $this->artisan('forum:prune-interactions')->assertSuccessful();
        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($pending);
    }

    private function topic(array $postIds = [15]): array
    {
        return ['id' => 42, 'title' => 'Tin cư dân', 'post_stream' => [
            'stream' => $postIds, 'posts' => [['id' => 15, 'post_number' => 1]],
        ]];
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => ForumInteraction::QUEUE, '--once' => true, '--sleep' => 0])
            ->assertSuccessful();
    }
}
