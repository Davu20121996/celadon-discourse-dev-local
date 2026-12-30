<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\DiscourseUserContact;
use App\Models\ExternalIdentity;
use App\Models\ForumAccountRequest;
use App\Models\ForumInteraction;
use App\Models\ServiceAccountLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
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
            'services.discourse.demo_category_id' => '0',
        ]);
        Http::preventStrayRequests();
    }

    #[TestWith(['Cư dân', 'cu_dan', true])]
    #[TestWith(['Vũ', 'vu', false])]
    public function test_api_account_queue_uses_zalo_consent_without_email_and_recovers_an_unconfirmed_creation(
        string $displayName, string $slug, bool $plainUsernameAllowed,
    ): void
    {
        config(['bridge.discourse.provision_via_api' => true, 'bridge.discourse.use_miniapp_zalo_session' => false,
            'bridge.discourse.secret' => '', 'services.authentik.provision_users' => false, 'mail.default' => 'log',
            'services.discourse.provisioning_api_key' => 'provisioning-key']);
        $forumUser = null;
        $profileReads = 0;
        Http::fake([
            'https://graph.zalo.me/v2.0/me?*' => fn (Request $request) => Http::response([
                'id' => $request->hasHeader('access_token', 'another-resident') ? 'other-zalo-user' : 'zalo-resident',
                'name' => $displayName,
                'picture' => ['data' => ['url' => 'https://avatar.zadn.vn/resident.jpg']],
            ]),
            'https://graph.zalo.me/v2.0/me/info' => Http::response(['data' => ['number' => '0912345678']]),
            self::FORUM.'/u/by-external/*' => Http::response([], 404),
            self::FORUM.'/admin/users/list/all.json*' => function (Request $request) use (&$forumUser) {
                $this->assertTrue($request->hasHeader('Api-Key', 'directory-key'));
                parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
                $found = $forumUser !== null && ($query['filter'] ?? null) === $forumUser['username'];

                return Http::response(['users' => $found ? [$forumUser] : []]);
            },
            self::FORUM.'/users.json' => function (Request $request) use (&$forumUser) {
                $this->assertTrue($request->hasHeader('Api-Key', 'provisioning-key'));
                $this->assertTrue($request->hasHeader('Api-Username', 'directory-user'));
                $this->assertMatchesRegularExpression('/\Aminiapp-[a-f0-9]{48}@zalo\.invalid\z/', $request['email']);
                $this->assertNotSame(User::sole()->email, $request['email']);
                $this->assertTrue($request['active']);
                $this->assertArrayNotHasKey('approved', $request->data());
                $forumUser = ['id' => 92, 'groups' => [['name' => 'cu-dan']], 'email' => $request['email'], 'username' => $request['username'], 'active' => true, 'admin' => false];

                return Http::response(['success' => true, 'active' => true]);
            },
            self::FORUM.'/admin/users/92.json' => function (Request $request) use (&$forumUser, &$profileReads) {
                $this->assertTrue($request->hasHeader('Api-Key', 'directory-key'));

                return ++$profileReads === 1 ? Http::response([], 503) : Http::response($forumUser);
            },
            self::FORUM.'/groups/visitor.json' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Key', 'directory-key'));

                return Http::response(['group' => ['id' => 71, 'name' => 'visitor']]);
            },
            self::FORUM.'/groups/71/members.json' => function (Request $request) {
                $this->assertSame('PUT', $request->method());
                $this->assertTrue($request->hasHeader('Api-Key', 'provisioning-key'));
                $this->assertTrue($request->hasHeader('Api-Username', 'directory-user'));
                $this->assertSame(['user_ids' => '92', 'notify_users' => false], $request->data());

                return Http::response(['errors' => ['Already a member']], 422);
            },
            self::FORUM.'/groups/visitor/members.json*' => function (Request $request) use (&$forumUser) {
                $this->assertTrue($request->hasHeader('Api-Key', 'directory-key'));
                parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
                $this->assertSame($forumUser['username'], $query['filter'] ?? null);

                return Http::response(['members' => [['id' => 92, 'username' => $forumUser['username']]]]);
            },
            self::FORUM.'/t/42.json' => fn (Request $request) => Http::response($this->topic() + ['details' => [
                'can_create_post' => $request->hasHeader('Api-Key', 'writer-key'),
            ]]),
            'https://avatar.zadn.vn/resident.jpg' => fn () => Http::response(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7')),
            self::FORUM.'/u/*/preferences/avatar/pick.json' => function (Request $request) use (&$forumUser) {
                $this->assertTrue($request->hasHeader('Api-Username', $forumUser['username']));
                $this->assertSame(['type' => 'uploaded', 'upload_id' => 123], $request->data());

                return Http::response(['success' => 'OK']);
            },
            self::FORUM.'/u/*/preferences/username.json' => function (Request $request) use (&$forumUser, $slug, $plainUsernameAllowed) {
                $this->assertTrue($request->hasHeader('Api-Username', 'directory-user'));
                if ($plainUsernameAllowed && $request['new_username'] === $slug) {
                    return Http::response(['errors' => ['Username is taken']], 422);
                }
                $this->assertMatchesRegularExpression('/^'.$slug.'_[a-f0-9]{6}$/', $request['new_username']);
                $forumUser['username'] = $request['new_username'];

                return Http::response(['success' => 'OK']);
            },
            self::FORUM.'/u/*.json' => function (Request $request) use (&$forumUser) {
                if ($forumUser === null || $request->url() !== self::FORUM.'/u/'.$forumUser['username'].'.json') {
                    return null;
                }
                $this->assertSame('PUT', $request->method());
                $this->assertSame(['name' => User::sole()->name], $request->data());
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));
                $forumUser['name'] = $request['name'];

                return Http::response(['user' => $forumUser]);
            },
            self::FORUM.'/uploads.json' => function (Request $request) use (&$forumUser) {
                $this->assertTrue($request->hasHeader('Api-Username', $forumUser['username']));
                $this->assertStringContainsString('zalo-avatar.gif', $request->body());

                return Http::response(['id' => 123]);
            },
            self::FORUM.'/posts.json' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Username', 'updated-resident'));

                return Http::response(['id' => 77, 'topic_id' => 42, 'user_id' => 92]);
            },
        ]);
        $credentials = ['access_token' => 'zalo-test-token'];
        $miniApp = '/api/v1/auth/zalo/miniapp';
        $profile = $credentials + ['forum_profile' => true];
        $this->postJson(self::API.'/account', $credentials)->assertOk()->assertJsonPath('email_required', false);
        $this->assertDatabaseEmpty('jobs');
        $id = $this->postJson($miniApp, $profile + ['phone_token' => 'unrequested-token'])->assertAccepted()
            ->assertJsonPath('data.forum_profile_synced', false)->assertJsonPath('data.forum_email_verified', false)
            ->assertJsonPath('data.avatar', 'https://avatar.zadn.vn/resident.jpg')->assertJsonPath('data.phone_shared', false)
            ->assertJsonPath('data.forum_enrollment.status', 'queued')->json('data.forum_enrollment.id');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/me/info'));
        $this->postJson($miniApp, $credentials + ['phone_only' => true, 'share_phone' => true, 'phone_token' => 'shared-phone-token'])
            ->assertOk()->assertJsonPath('data.phone_shared', true)->assertJsonPath('data.phone_masked', '••••••678');
        $this->postJson($miniApp, $profile)->assertAccepted()->assertJsonPath('data.forum_enrollment.id', $id);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => ForumAccountRequest::QUEUE]);
        $this->assertDatabaseEmpty('discourse_user_contacts');
        $this->postJson($miniApp.'/session', $credentials + ['include_forum_profile' => true])->assertOk()
            ->assertJsonPath('forum_enrollment.id', $id)->assertJsonPath('forum_profile', null);
        $this->postJson(self::API.'/account', $credentials)->assertOk()
            ->assertJsonPath('registered', false)->assertJsonPath('forum_enrollment.status', 'queued');
        $this->postJson(self::API.'/42/actions', $credentials + ['request_id' => (string) Str::uuid(), 'kind' => 'heart'])
            ->assertConflict()->assertJsonPath('error', 'forum_account_required');
        Http::assertNotSent(fn (Request $request) => $request->url() === self::FORUM.'/users.json');

        $this->work(ForumAccountRequest::QUEUE);
        $this->assertDatabaseHas('forum_account_requests', ['id' => $id, 'status' => 'queued', 'attempts' => 1, 'finished_at' => null]);
        $this->travel(11)->seconds();
        $this->work(ForumAccountRequest::QUEUE);
        $this->assertDatabaseHas('forum_account_requests', ['id' => $id, 'status' => 'ready', 'attempts' => 2, 'discourse_user_id' => '92']);
        $this->assertDatabaseEmpty('jobs');
        $this->assertNull(User::sole()->email_verified_at);
        $this->assertDatabaseHas('discourse_user_contacts', [
            'forum_key' => hash('sha256', self::FORUM), 'discourse_user_id' => '92', 'zalo_identity_id' => ExternalIdentity::sole()->id,
        ]);
        $this->assertDatabaseHas('service_account_links', [
            'user_id' => User::sole()->id, 'service' => 'discourse', 'instance_key' => hash('sha256', self::FORUM), 'remote_id' => '92',
        ]);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::FORUM.'/users.json'));
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::FORUM.'/groups/71/members.json'));

        $this->postJson(self::API.'/account', $credentials)->assertOk()
            ->assertJsonPath('registered', true)->assertJsonPath('forum_enrollment.id', $id);
        $forumUser['name'] = 'Tên cũ trên diễn đàn';
        $this->assertNotNull(ServiceAccountLink::sole()->profile_synced_at);
        ServiceAccountLink::sole()->forceFill(['profile_synced_at' => null])->save();
        $openApp = $credentials + ['include_forum_profile' => true, 'reconcile_authentik' => true];
        $refreshId = $this->postJson($miniApp.'/session', $openApp)->assertOk()
            ->assertJsonPath('forum_enrollment.status', 'queued')->json('forum_enrollment.id');
        $this->postJson($miniApp.'/session', $openApp)->assertOk()->assertJsonPath('forum_enrollment.id', $refreshId);
        $this->assertDatabaseCount('jobs', 1);
        $this->work(ForumAccountRequest::QUEUE);
        $this->assertDatabaseHas('forum_account_requests', ['id' => $refreshId, 'status' => 'ready', 'discourse_user_id' => '92']);
        $this->assertSame(User::sole()->name, $forumUser['name']);
        $this->assertSame($forumUser['username'], ServiceAccountLink::sole()->remote_username);
        $this->assertNotNull(ServiceAccountLink::sole()->profile_synced_at);
        $this->postJson($miniApp.'/session', $openApp)->assertOk()->assertJsonPath('forum_enrollment.id', $refreshId);
        $this->assertNull(ServiceAccountLink::sole()->profile_notice_sent_at);
        $noticeRequest = $openApp + ['request_sync_notice' => true];
        $this->postJson($miniApp.'/session', $noticeRequest)->assertOk()->assertJsonPath('show_forum_sync_notice', true);
        $this->assertNotNull(ServiceAccountLink::sole()->profile_notice_sent_at);
        $this->postJson($miniApp.'/session', $noticeRequest)->assertOk()->assertJsonPath('show_forum_sync_notice', false);
        $this->assertDatabaseEmpty('jobs');
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::FORUM.'/users.json'));
        $this->postJson(self::API.'/account', ['access_token' => 'another-resident'])->assertOk()
            ->assertJsonPath('registered', false)->assertJsonMissingPath('forum_enrollment');
        $this->postJson(self::API.'/42/actions', $credentials + ['request_id' => (string) Str::uuid(), 'kind' => 'comment',
            'body' => 'Bình luận dùng tài khoản tạo từ Mini App.'])->assertAccepted();
        $forumUser['username'] = 'updated-resident';
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['status' => 'sent', 'discourse_user_id' => '92']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'sync_sso') || str_contains($request->url(), '/session/sso'));
    }

    public function test_api_account_queue_records_denied_creation_without_treating_it_as_pending_approval(): void
    {
        config(['bridge.discourse.provision_via_api' => true, 'services.authentik.provision_users' => false]);
        Http::fake([
            'https://graph.zalo.me/v2.0/me?*' => Http::response(['id' => 'zalo-resident', 'name' => 'Cư dân']),
            self::FORUM.'/u/by-external/*' => Http::response([], 404),
            self::FORUM.'/admin/users/list/all.json*' => Http::response([]),
            self::FORUM.'/users.json' => Http::response(['errors' => ['secret upstream detail']], 403),
        ]);
        $this->postJson('/api/v1/auth/zalo/miniapp', ['access_token' => 'zalo-test-token', 'forum_profile' => true])->assertAccepted();
        $this->work(ForumAccountRequest::QUEUE);

        $request = ForumAccountRequest::sole();
        $this->assertSame('failed', $request->status);
        $this->assertNull($request->discourse_user_id);
        $this->assertStringContainsString('POST /users.json trả HTTP 403', $request->last_error);
        $this->assertStringNotContainsString('secret upstream detail', $request->last_error);
        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseEmpty('service_account_links');
    }

    public function test_api_account_queue_stops_retrying_when_discourse_denies_the_link_lookup(): void
    {
        config(['bridge.discourse.provision_via_api' => true, 'services.authentik.provision_users' => false]);
        Http::fake([
            'https://graph.zalo.me/v2.0/me?*' => Http::response(['id' => 'zalo-resident', 'name' => 'Cư dân']),
            self::FORUM.'/u/by-external/*' => Http::response(['errors' => ['secret upstream detail']], 403),
        ]);
        $credentials = ['access_token' => 'zalo-test-token'];
        $this->postJson('/api/v1/auth/zalo/miniapp', $credentials + ['forum_profile' => true])->assertAccepted();
        $this->work(ForumAccountRequest::QUEUE);

        $request = ForumAccountRequest::sole();
        $this->assertSame('failed', $request->status);
        $this->assertSame(1, $request->attempts);
        $this->assertNotNull($request->finished_at);
        $this->assertNull($request->discourse_user_id);
        $this->assertStringContainsString('HTTP 403', $request->last_error);
        $this->assertStringNotContainsString('secret upstream detail', $request->last_error);
        $this->assertDatabaseEmpty('jobs');
        Http::assertNotSent(fn (Request $request) => $request->url() === self::FORUM.'/users.json');
        $this->postJson(self::API.'/account', $credentials)->assertOk()
            ->assertJsonPath('registered', false)->assertJsonPath('forum_enrollment.status', 'failed');

        $retryId = $this->postJson('/api/v1/auth/zalo/miniapp', $credentials + ['forum_profile' => true])->assertAccepted()
            ->assertJsonPath('data.forum_enrollment.status', 'queued')->json('data.forum_enrollment.id');
        $this->assertNotSame($request->id, $retryId);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_opening_miniapp_recreates_a_missing_authentik_account_for_the_same_consented_resident(): void
    {
        $authentik = 'https://auth.example.test';
        $usersEndpoint = $authentik.'/api/v3/core/users/';
        config(['bridge.discourse.provision_via_api' => true, 'services.authentik.provision_users' => true,
            'services.authentik.base_url' => $authentik, 'services.authentik.provision_token' => 'provision-test-key']);
        $remote = null;
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'zalo-resident']),
            $usersEndpoint.'501/' => function () use (&$remote) {
                return $remote === null ? Http::response([], 404) : Http::response($remote);
            },
            $usersEndpoint.'502/' => fn () => Http::response(['pk' => 502, 'username' => 'renamed', 'is_active' => false,
                'attributes' => ['zalo_bridge_sub' => User::sole()->bridge_subject]]),
            $usersEndpoint.'*' => function (Request $request) use (&$remote) {
                if ($request->method() === 'GET') {
                    return Http::response(['results' => $remote === null ? [] : [$remote]]);
                }
                $this->assertSame('external', $request['type']);
                $this->assertSame(User::sole()->bridge_subject, $request['attributes']['zalo_bridge_sub']);
                $remote = $request->data() + ['pk' => 502, 'is_active' => true];

                return Http::response($remote, 201);
            },
        ]);

        $session = ['access_token' => 'zalo-test-token', 'include_forum_profile' => true, 'reconcile_authentik' => true];
        $sessionUrl = '/api/v1/auth/zalo/miniapp/session';
        $this->postJson($sessionUrl, $session)->assertOk();
        $this->assertDatabaseEmpty('jobs');

        $identity = ExternalIdentity::sole();
        $identity->forceFill(['forum_profile_synced_at' => now()])->save();
        $user = $identity->user;
        $remote = ['pk' => 501, 'username' => 'zalo-'.$user->bridge_subject, 'is_active' => true,
            'attributes' => ['zalo_bridge_sub' => $user->bridge_subject]];
        $this->postJson($sessionUrl, $session)->assertOk();
        $this->postJson($sessionUrl, $session)->assertOk();
        $this->assertDatabaseCount('jobs', 1);
        $this->work(ForumAccountRequest::QUEUE);
        $link = ServiceAccountLink::sole();
        $this->assertSame('501', $link->remote_id);

        $remote = null;
        $this->postJson($sessionUrl, $session)->assertOk();
        $this->work(ForumAccountRequest::QUEUE);
        $this->assertSame('502', $link->fresh()->remote_id);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('external_identities', 1);

        $this->postJson($sessionUrl, $session)->assertOk();
        $this->work(ForumAccountRequest::QUEUE);
        $this->assertSame('renamed', $link->fresh()->remote_username);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === $usersEndpoint && $request->method() === 'POST'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'PATCH');
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_existing_mapping_works_in_api_mode_without_requiring_email_or_creating_another_account(): void
    {
        config(['bridge.discourse.provision_via_api' => true, 'bridge.discourse.use_miniapp_zalo_session' => false]);
        Http::fake([
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'zalo-resident']),
            self::FORUM.'/admin/users/92.json' => Http::response(['id' => 92, 'username' => 'resident', 'admin' => false]),
        ]);
        $credentials = ['access_token' => 'zalo-test-token'];
        $this->postJson('/api/v1/auth/zalo/miniapp/session', $credentials)->assertOk();
        DiscourseUserContact::create([
            'forum_key' => hash('sha256', self::FORUM), 'discourse_user_id' => '92', 'zalo_identity_id' => ExternalIdentity::sole()->id,
        ]);

        $this->postJson(self::API.'/account', $credentials)->assertOk()
            ->assertJsonPath('registered', true)->assertJsonPath('email_required', false);
        config(['services.discourse.review_category_path' => '']);
        $this->postJson('/api/v1/auth/zalo/miniapp/session', $credentials + ['include_forum_profile' => true])->assertOk()
            ->assertJsonPath('forum_profile_available', true)->assertJsonPath('forum_email_required', false)
            ->assertJsonPath('review_category_enabled', false);
        config(['services.discourse.review_category_path' => '54']);
        $this->postJson('/api/v1/auth/zalo/miniapp/session', $credentials + ['include_forum_profile' => true])->assertOk()
            ->assertJsonPath('review_category_enabled', true);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' || str_contains($request->url(), 'by-external'));
    }

    public function test_verified_resident_can_queue_comments_and_hearts_under_their_discourse_account(): void
    {
        $internal = 'http://a6a_discourse_web';
        config(['services.discourse.internal_url' => $internal.':80']);
        $raw = 'Một bình luận của cư dân trên bài viết.';
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => fn (Request $request) => Http::response([
                'id' => $request->hasHeader('access_token', 'another-resident') ? 'other-zalo-user' : 'zalo-resident',
            ]),
            $internal.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'groups' => [['name' => 'cu-dan']], 'username' => 'resident']]),
            $internal.'/t/42.json' => fn (Request $request) => Http::response($this->topic() + ['details' => [
                'can_create_post' => $request->hasHeader('Api-Key', 'writer-key'),
            ]]),
            $internal.'/posts.json' => function (Request $request) use ($raw) {
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));
                $this->assertTrue($request->hasHeader('Host', parse_url(self::FORUM, PHP_URL_HOST)));
                $this->assertTrue($request->hasHeader('X-Forwarded-Proto', 'https'));
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));
                $this->assertSame(42, $request['topic_id']);
                $this->assertStringStartsWith($raw, $request['raw']);
                $this->assertStringEndsWith('<!-- miniapp:'.ForumInteraction::where('kind', 'comment')->sole()->id.' -->', $request['raw']);

                return Http::response(['id' => 77, 'topic_id' => 42, 'user_id' => 92,
                    'post_number' => 2, 'post_type' => 1, 'username' => 'resident', 'cooked' => '<p>'.$raw.'</p>']);
            },
            $internal.'/posts/15.json' => Http::response(['id' => 15, 'topic_id' => 42, 'actions_summary' => []]),
            $internal.'/post_actions.json' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));
                $this->assertSame(['id' => 15, 'post_action_type_id' => 2], $request->data());

                return Http::response(['id' => 15]);
            },
        ]);
        $credentials = ['access_token' => 'zalo-test-token'];
        $this->postJson(self::API.'/account', $credentials)->assertOk()->assertJsonPath('registered', true)
            ->assertJsonPath('min_comment_length', 20);
        $form = $credentials + ['request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => $raw, 'username' => 'admin'];
        $url = self::API.'/42/actions';
        $this->postJson($url, array_replace($form, ['body' => 'Cảm ơn']))->assertUnprocessable()
            ->assertJsonPath('error', 'forum_comment_too_short');
        $this->assertDatabaseEmpty('jobs');
        $receipt = $this->postJson($url, $form)->assertAccepted()->assertJsonPath('data.status', 'queued')->json('data.id');
        $this->postJson($url, $form)->assertAccepted()->assertJsonPath('data.id', $receipt);
        $this->postJson($url, $credentials + ['request_id' => (string) Str::uuid(), 'kind' => 'heart'])->assertAccepted();
        $this->assertDatabaseCount('jobs', 2);
        $this->assertStringNotContainsString($raw, ForumInteraction::findOrFail($receipt)->getRawOriginal('body'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_starts_with($request->url(), $internal));
        $this->postJson(self::API.'/42/status', ['access_token' => 'another-resident'])->assertOk()->assertExactJson(['data' => []]);

        $this->work();
        $this->work();
        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseHas('forum_interactions', ['id' => $receipt, 'status' => 'sent', 'discourse_post_id' => '77']);
        $this->assertDatabaseHas('forum_interactions', ['kind' => 'heart', 'status' => 'sent', 'discourse_post_id' => '15']);
        $this->postJson(self::API.'/42/status', $credentials)->assertOk()->assertJsonCount(2, 'data')->assertDontSee($raw);
    }

    public function test_a_resident_without_reply_permission_can_like_and_recover_their_comment_draft(): void
    {
        $canReply = false;
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'groups' => [['name' => 'cu-dan']], 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => function (Request $request) use (&$canReply) {
                $residentRequest = $request->hasHeader('Api-Username', 'resident');
                $details = ['can_create_post' => $residentRequest && $canReply, 'can_edit' => false];

                return Http::response($this->topic() + ['details' => $details]);
            },
            self::FORUM.'/t/43.json' => Http::response([], 404),
            self::FORUM.'/posts/15.json' => Http::response(['id' => 15, 'topic_id' => 42, 'actions_summary' => []]),
            self::FORUM.'/post_actions.json' => Http::response(['id' => 15]),
            self::FORUM.'/posts.json' => Http::response(['id' => 89, 'topic_id' => 42, 'user_id' => 92]),
        ]);
        $credentials = ['access_token' => 'zalo-test-token'];
        $this->postJson(self::API.'/account', $credentials + ['topic_id' => '42'])->assertOk()
            ->assertJsonPath('registered', true)->assertJsonPath('can_comment', false);
        $this->postJson(self::API.'/account', $credentials + ['topic_id' => '43'])->assertOk()
            ->assertJsonPath('registered', true)->assertJsonPath('can_comment', null);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::FORUM.'/t/43.json' && $request->hasHeader('Api-Key'));
        $body = 'Bình luận chờ cư dân được cấp quyền.';
        $canReply = true;
        $commentId = $this->postJson(self::API.'/42/actions', $credentials + [
            'request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => $body,
        ])->assertAccepted()->json('data.id');
        $canReply = false;
        $this->work();
        $this->postJson(self::API.'/42/status', $credentials)->assertOk()
            ->assertJsonPath('data.0.id', $commentId)->assertJsonPath('data.0.status', 'failed')
            ->assertJsonPath('data.0.error', 'comment_reply_forbidden')->assertJsonPath('data.0.draft', $body);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::FORUM.'/posts.json');

        $this->postJson(self::API.'/42/actions', $credentials + [
            'request_id' => (string) Str::uuid(), 'kind' => 'heart',
        ])->assertAccepted();
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['kind' => 'heart', 'status' => 'sent']);
        $this->assertDatabaseEmpty('jobs');

        $canReply = true;
        $this->postJson(self::API.'/account', $credentials + ['topic_id' => '42'])->assertOk()
            ->assertJsonPath('can_comment', true);
        $allowedId = $this->postJson(self::API.'/42/actions', $credentials + [
            'request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => $body,
        ])->assertAccepted()->json('data.id');
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['id' => $allowedId, 'status' => 'sent', 'discourse_post_id' => '89']);
    }

    public function test_second_comment_waits_for_discourse_and_retries_only_when_due(): void
    {
        $this->travelTo(now()->startOfSecond());
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'groups' => [['name' => 'cu-dan']], 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => fn (Request $request) => Http::response($this->topic() + ['details' => [
                'can_create_post' => $request->hasHeader('Api-Key', 'writer-key'),
            ]]),
            self::FORUM.'/posts.json' => Http::sequence()
                ->push(['id' => 77, 'topic_id' => 42, 'user_id' => 92])
                ->push(['extras' => ['wait_seconds' => 2]], 429, ['Retry-After' => '3'])
                ->push(['id' => 78, 'topic_id' => 42, 'user_id' => 92]),
        ]);
        $auth = ['access_token' => 'zalo-test-token'];
        foreach ([1, 2] as $number) {
            $id = $this->postJson(self::API.'/42/actions', $auth + [
                'request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => 'A resident comment number '.$number,
            ])->assertAccepted()->json('data.id');
            $this->work();
        }
        $this->postJson(self::API.'/42/status', $auth)->assertOk()
            ->assertJsonFragment(['retry_after' => 3]);
        $this->travel(2)->seconds();
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['id' => $id, 'status' => 'queued', 'after_post_id' => null]);
        $this->travel(1)->seconds();
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['id' => $id, 'status' => 'sent', 'attempts' => 2,
            'last_error' => 'http_429', 'discourse_post_id' => '78', 'available_at' => null]);
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_comment_rejected_by_discourse_keeps_the_draft_for_the_resident(): void
    {
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'groups' => [['name' => 'cu-dan']], 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => fn (Request $request) => Http::response($this->topic() + ['details' => [
                'can_create_post' => $request->hasHeader('Api-Key', 'writer-key'),
            ]]),
            self::FORUM.'/posts.json' => Http::sequence()
                ->push(['errors' => ['private upstream detail']], 422)
                ->push(['errors' => ['Body is too similar to what you recently posted', 'private upstream detail']], 422)
                ->push(['errors' => ['New users are temporarily limited to 3 replies in the same topic.']], 422)
                ->push(['errors' => ['Thành viên mới bị giới hạn 3 câu trả lời trong cùng chủ đề.']], 422),
        ]);
        $credentials = ['access_token' => 'zalo-test-token'];
        $body = 'Bình luận chờ được cư dân chỉnh sửa.';
        $id = $this->postJson(self::API.'/42/actions', $credentials + [
            'request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => $body,
        ])->assertAccepted()->json('data.id');
        $this->work();

        $this->postJson(self::API.'/42/status', $credentials)->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'failed')
            ->assertJsonPath('data.0.error', 'comment_rejected_http_422')->assertJsonPath('data.0.draft', $body)
            ->assertDontSee('private upstream detail');
        $duplicateId = $this->postJson(self::API.'/42/actions', $credentials + [
            'request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => $body,
        ])->assertAccepted()->json('data.id');
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['id' => $duplicateId, 'last_error' => 'comment_duplicate']);
        $this->postJson(self::API.'/42/status', $credentials)->assertOk()
            ->assertJsonFragment(['error' => 'comment_duplicate'])->assertDontSee('private upstream detail');
        foreach (range(1, 2) as $attempt) {
            $limitedId = $this->postJson(self::API.'/42/actions', $credentials + [
                'request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => $body,
            ])->assertAccepted()->json('data.id');
            $this->work();
            $this->assertDatabaseHas('forum_interactions', ['id' => $limitedId, 'last_error' => 'comment_reply_limit']);
        }
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_heart_denied_by_discourse_records_the_endpoint_and_key_source(): void
    {
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => Http::response($this->topic()),
            self::FORUM.'/posts/15.json' => Http::response(['id' => 15, 'topic_id' => 42, 'actions_summary' => []]),
            self::FORUM.'/post_actions.json' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));

                return Http::response(['errors' => ['private upstream detail']], 403);
            },
        ]);
        $this->postJson(self::API.'/42/actions', [
            'access_token' => 'zalo-test-token', 'request_id' => (string) Str::uuid(), 'kind' => 'heart',
        ])->assertAccepted();
        $this->work();

        $this->assertDatabaseHas('forum_interactions', [
            'kind' => 'heart', 'status' => 'failed', 'attempts' => 1,
            'last_error' => 'http_403 POST /post_actions.json (interactions)',
        ]);
        $this->assertDatabaseEmpty('jobs');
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
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'groups' => [['name' => 'cu-dan']], 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => Http::sequence()->push($this->topic())
                ->push($this->topic() + ['details' => ['can_create_post' => true]])
                ->push($this->topic() + ['details' => ['can_create_post' => true]])
                ->push($this->topic([15, 77]))->push($this->topic([15, 77])),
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
        $reply = ['id' => 43, 'topic_id' => 42, 'post_number' => 8, 'post_type' => 1,
            'reply_to_post_number' => 6, 'cooked' => 'Public reply'];
        $topic = $this->topic([15, 40, 41, 43]);
        $topic['post_stream']['posts'][] = $parent;
        $topic['post_stream']['posts'][] = $hidden;
        $topic['post_stream']['posts'][] = $reply;
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'groups' => [['name' => 'cu-dan']], 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => fn (Request $request) => Http::response($topic + ['details' => [
                'can_create_post' => $request->hasHeader('Api-Key', 'writer-key'),
            ]]),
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
        foreach (['41', '43', '109'] as $unavailableId) {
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
        $recent = ForumInteraction::create($base + ['request_id' => (string) Str::uuid(), 'status' => 'failed',
            'last_error' => 'comment_reply_forbidden', 'finished_at' => now()->subDays(2)]);
        $pending = ForumInteraction::create($base + ['request_id' => (string) Str::uuid(), 'created_at' => now()->subDays(4)]);
        $account = ['forum_key' => hash('sha256', self::FORUM)];
        $oldAccount = ForumAccountRequest::create($account + ['status' => 'ready', 'finished_at' => now()->subDays(4)]);
        $recentAccount = ForumAccountRequest::create($account + ['status' => 'failed', 'finished_at' => now()->subDays(2)]);
        $pendingAccount = ForumAccountRequest::create($account + ['created_at' => now()->subDays(4)]);

        DB::table('forum_comment_images')->insert([
            'interaction_id' => $recent->id, 'position' => 0, 'extension' => 'jpg', 'content' => 'private-image-data',
        ]);
        $this->get('/admin/forum-interactions')->assertRedirect('/admin/login');
        $this->actingAs(BackendAdmin::sole(), 'backend_admin')->get('/admin/forum-interactions?topic=42&status=failed&receipt='.$recent->id)
            ->assertSee('1 ảnh')->assertDontSee('private-image-data')
            ->assertOk()->assertSee($recent->id)->assertSee('Tài khoản thiếu quyền Trả lời trong chuyên mục.')
            ->assertSee('Chỉnh sửa chuyên mục → Bảo mật')->assertDontSee($base['body'])->assertDontSee($pending->id);
        $this->get('/admin/forum-interactions?receipt='.$recentAccount->id)->assertOk()->assertSee($recentAccount->id);
        $this->artisan('forum:prune-interactions')->assertSuccessful();
        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($pending);
        $this->assertModelMissing($oldAccount);
        $this->assertModelExists($recentAccount);
        $this->assertModelExists($pendingAccount);
    }

    public function test_image_reply_reuses_uploads_and_reads_only_new_guest_comments(): void
    {
        $topic = $this->topic([15, 40]);
        $topic['post_stream']['posts'][0]['cooked'] = 'Original';
        $topic['post_stream']['posts'][] = ['id' => 40, 'topic_id' => 42, 'post_number' => 3, 'post_type' => 1, 'cooked' => 'Parent'];
        $uploads = 0;
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'groups' => [['name' => 'cu-dan']], 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => fn (Request $request) => Http::response($topic + ['details' => [
                'can_create_post' => $request->hasHeader('Api-Username', 'resident'),
            ]]),
            self::FORUM.'/uploads.json' => function (Request $request) use (&$uploads) {
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));
                $this->assertStringContainsString('composer', $request->body());
                $this->assertStringContainsString('GIF89a', $request->body());
                return ++$uploads === 2 ? Http::response([], 429) : Http::response(['short_url' => 'upload://abc'.$uploads.'.gif']);
            },
            self::FORUM.'/posts.json' => function (Request $request) {
                $this->assertSame(3, $request['reply_to_post_number']);
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));
                $this->assertStringContainsString('**Chào** @resident 😊', $request['raw']);
                $this->assertStringContainsString('](upload://abc1.gif)', $request['raw']);
                $this->assertStringContainsString('](upload://abc3.gif)', $request['raw']);
                return Http::response(['topic_id' => 42, 'id' => 77, 'user_id' => 92]);
            },
            self::FORUM.'/t/42/posts.json*' => function (Request $request) {
                $this->assertFalse($request->hasHeader('Api-Key'));
                $this->assertStringEndsWith('post_ids%5B%5D=77', $request->url());
                return Http::response(['post_stream' => ['posts' => [[
                    'id' => 77, 'topic_id' => 42, 'post_type' => 1, 'post_number' => 4, 'reply_to_post_number' => 3,
                    'username' => 'resident', 'avatar_template' => '/avatar/{size}/r.png',
                    'cooked' => '<p>Public<img src="/uploads/abc.gif"><img class="emoji" src="/images/emoji/test.png"></p>',
                ]]]]);
            },
        ]);
        $auth = ['access_token' => 'zalo-test-token'];
        $this->postJson(self::API.'/account', $auth + ['topic_id' => '42'])->assertJsonPath('can_comment', true);
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $form = $auth + ['kind' => 'comment', 'request_id' => (string) Str::uuid(), 'reply_to_post_id' => '40',
            'body' => '**Chào** @resident 😊', 'images' => [UploadedFile::fake()->createWithContent('a.gif', $gif),
                UploadedFile::fake()->createWithContent('b.gif', $gif)]];
        $id = $this->postJson(self::API.'/42/actions', $form)->assertAccepted()->json('data.id');
        $this->postJson(self::API.'/42/actions', $form)->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('forum_comment_images', 2);
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['status' => 'queued', 'after_post_id' => null]);
        $this->travel(6)->seconds();
        $this->work();
        $this->assertSame(3, $uploads);
        $this->assertDatabaseMissing('forum_comment_images', ['interaction_id' => $id, 'short_url' => null]);
        $result = $this->postJson(self::API.'/42/status', $auth + ['watch' => [$id]])->assertOk()
            ->assertJsonPath('data.0.status', 'sent')->assertJsonPath('discussion.comments.1.id', '77')
            ->assertJsonPath('discussion.comments.1.avatar', self::FORUM.'/avatar/80/r.png');
        $html = $result->json('discussion.comments.1.html');
        $this->assertStringContainsString(self::FORUM.'/uploads/abc.gif', $html);
        $this->assertStringContainsString('class="emoji"', $html);
        $this->getJson('/api/v1/forum/topics/42?include_comments=1')->assertJsonCount(2, 'discussion.comments');
        $this->getJson('/api/v1/forum/topics/42/comments?version='.$result->json('discussion.version'))->assertExactJson(['unchanged' => true]);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/t/42/posts.json')));
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::FORUM.'/t/42.json' && ! $r->hasHeader('Api-Key')));
        $this->assertCount(5, Http::recorded(fn (Request $r) => $r->url() === self::FORUM.'/t/42.json' && $r->hasHeader('Api-Key')));
    }

    public function test_image_only_comment_stops_on_denial_and_never_publishes_moderated_content(): void
    {
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $auth = ['access_token' => 'zalo-test-token'];
        $url = self::API.'/42/actions';
        $form = $auth + ['kind' => 'comment', 'request_id' => (string) Str::uuid()];
        $this->postJson($url, $form + ['images' => [UploadedFile::fake()->createWithContent('a.gif', '<svg/>')]])
            ->assertUnprocessable()->assertJsonValidationErrors(['images.0']);
        $this->postJson($url, $form + ['images' => array_fill(0, 4, UploadedFile::fake()->createWithContent('a.gif', $gif))])
            ->assertUnprocessable()->assertJsonValidationErrors(['images']);
        $this->assertDatabaseEmpty('jobs');
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'groups' => [['name' => 'cu-dan']], 'username' => 'resident']]),
            self::FORUM.'/t/42.json' => Http::response($this->topic() + ['details' => ['can_create_post' => true]]),
            self::FORUM.'/uploads.json' => Http::sequence()->push([], 403)->push(['short_url' => 'upload://abc.gif']),
            self::FORUM.'/posts.json' => Http::response(['action' => 'enqueued', 'success' => true]),
        ]);
        $form['images'] = [UploadedFile::fake()->createWithContent('a.gif', $gif)];
        $id = $this->postJson($url, $form)->assertAccepted()->json('data.id');
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['id' => $id, 'status' => 'failed', 'last_error' => 'image_upload_http_403']);
        Http::assertNotSent(fn (Request $r) => $r->url() === self::FORUM.'/posts.json');
        $form['request_id'] = (string) Str::uuid();
        $id = $this->postJson($url, $form)->assertAccepted()->json('data.id');
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['id' => $id, 'status' => 'moderation', 'discourse_post_id' => null]);
        $this->postJson(self::API.'/42/status', $auth + ['watch' => [$id]])->assertJsonMissingPath('discussion')
            ->assertDontSee('upload://')->assertDontSee('GIF89a');
        $this->getJson('/api/v1/forum/topics/42/comments')->assertOk()->assertJsonCount(0, 'comments');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_same_topic_shows_discussion_according_to_each_discourse_account(bool $private): void
    {
        \App\Models\ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => self::FORUM,
            'credentials' => ['secret' => '', 'category_version' => 3, 'categories' => ['experts' => '/c/experts/14']],
        ]);
        $member = true;
        $topic = $this->topic([15, 40]) + ['category_id' => 14, 'details' => ['can_create_post' => true]];
        $topic['post_stream']['posts'][0]['cooked'] = 'Readable topic';
        $topic['post_stream']['posts'][] = ['id' => 40, 'topic_id' => 42, 'post_number' => 2,
            'post_type' => 1, 'cooked' => 'Resident discussion'];
        Http::fake([
            'https://graph.zalo.me/v2.0/me*' => fn (Request $request) => Http::response([
                'id' => $request->hasHeader('access_token', 'resident-token') ? 'zalo-A' : 'zalo-B',
            ]),
            self::FORUM.'/admin/users/92.json' => function () use (&$member) {
                return Http::response(['id' => 92, 'username' => 'resident', 'admin' => false,
                    'groups' => $member ? [['name' => 'cu-dan']] : []]);
            },
            self::FORUM.'/admin/users/93.json' => Http::response(['id' => 93, 'username' => 'visitor',
                'admin' => false, 'groups' => [['name' => 'cu-dan-khac']]]),
            self::FORUM.'/groups/cu-dan/members.json*' => Http::response(['members' => [
                ['id' => 931, 'username' => 'visitor2'],
            ]]),
            self::FORUM.'/t/42.json' => function (Request $request) use ($topic, $private) {
                if (! $request->hasHeader('Api-Key')) {
                    return $private ? Http::response([], 404) : Http::response($topic);
                }
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));
                $this->assertContains($request->header('Api-Username')[0], ['resident', 'visitor']);

                // Both accounts have Discourse reply permission. Only verified members pass the spam gate.
                return Http::response($topic);
            },
        ]);
        $a = ['access_token' => 'resident-token'];
        $b = ['access_token' => 'visitor-token', 'username' => 'resident', 'groups' => [['name' => 'cu-dan']], 'can_comment' => true];
        foreach ([92 => $a, 93 => $b] as $id => $auth) {
            $this->postJson('/api/v1/auth/zalo/miniapp/session', $auth)->assertOk();
            DiscourseUserContact::create(['forum_key' => hash('sha256', self::FORUM), 'discourse_user_id' => (string) $id,
                'zalo_identity_id' => ExternalIdentity::where('external_subject', $id === 92 ? 'zalo-A' : 'zalo-B')->sole()->id]);
        }
        $commentsUrl = self::API.'/read/comments?topic_id=42'.($private ? '' : '&public=1');
        foreach ([[$a, true], [$b, false], [$a, true]] as [$auth, $allowed]) {
            $this->postJson(self::API.'/account?topic_id=42', $auth)->assertOk()->assertJsonPath('can_comment', $allowed);
            $view = $this->postJson(self::API.'/read/topic?topic_id=42&include_comments=1', $auth)
                ->assertOk()->assertJsonPath('topic.body', 'Readable topic');
            $comments = $this->postJson($commentsUrl, $auth);
            if ($allowed) {
                $view->assertJsonPath('discussion.comments.0.id', '40');
                $comments->assertOk()->assertJsonPath('comments.0.id', '40');
            } else {
                $view->assertJsonMissingPath('discussion')->assertJsonMissingPath('topic.replies');
                $comments->assertForbidden()->assertDontSee('Resident discussion');
            }
        }
        $form = ['kind' => 'comment', 'body' => 'Resident group permission check.', 'request_id' => (string) Str::uuid()];
        $this->postJson(self::API.'/42/actions', $b + $form)->assertForbidden()->assertJsonPath('error', 'forum_reply_forbidden');
        $this->assertDatabaseEmpty('jobs');
        $this->postJson(self::API.'/42/actions', $a + $form)->assertAccepted();
        $member = false;
        $this->postJson($commentsUrl, $a)->assertForbidden()->assertDontSee('Resident discussion');
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['status' => 'failed', 'last_error' => 'comment_reply_forbidden']);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::FORUM.'/posts.json');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_visitor_reads_but_only_resident_can_send_comments_when_discourse_allows_it(bool $private): void
    {
        config(['services.discourse.demo_category_id' => '54']);
        $account = ['id' => 92, 'username' => 'reviewer', 'groups' => [['name' => 'visitor']]];
        $topic = $this->topic([15, 40]) + ['category_id' => 54, 'details' => ['can_create_post' => true]];
        $topic['post_stream']['posts'][0]['cooked'] = 'A demo topic';
        $topic['post_stream']['posts'][] = ['id' => 40, 'topic_id' => 42, 'post_number' => 2,
            'post_type' => 1, 'cooked' => 'Demo reply'];
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'reviewer-zalo']),
            self::FORUM.'/u/by-external/*' => function () use (&$account) {
                return Http::response(['user' => $account]);
            },
            self::FORUM.'/groups/cu-dan/members.json*' => Http::response(['members' => []]),
            self::FORUM.'/groups/visitor/members.json?filter=reviewer' => function () use (&$account) {
                return Http::response(['members' => [isset($account['groups'])
                    ? ['id' => 921, 'username' => 'reviewer2'] : ['id' => 92, 'username' => 'reviewer']]]);
            },
            self::FORUM.'/t/42.json' => function (Request $request) use (&$topic, $private) {
                if (! $request->hasHeader('Api-Key')) {
                    return $private ? Http::response([], 404) : Http::response($topic);
                }
                $this->assertTrue($request->hasHeader('Api-Username', 'reviewer'));

                return Http::response($topic);
            },
            self::FORUM.'/t/43.json' => Http::response(['id' => 43, 'details' => ['can_create_post' => false], 'category_id' => 14] + $topic),
            self::FORUM.'/posts.json' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Username', 'reviewer'));
                $this->assertSame(42, $request['topic_id']);

                return Http::response(['id' => 77, 'topic_id' => 42, 'user_id' => 92]);
            },
        ]);
        $auth = ['access_token' => 'review-token', 'category_id' => '54', 'groups' => [['name' => 'cu-dan']]];
        $form = $auth + ['kind' => 'comment', 'body' => 'Reply from the Zalo demo reviewer.'];
        $permission = self::API.'/account?topic_id=42';
        $comments = self::API.'/read/comments?topic_id=42'.($private ? '' : '&public=1');
        $this->postJson(self::API.'/read/topic?topic_id=42', $auth)->assertOk()->assertJsonPath('topic.body', 'A demo topic');
        $this->postJson($permission, $auth)->assertOk()->assertJsonPath('can_comment', false);
        $this->postJson($comments, $auth)->assertForbidden();
        $this->postJson(self::API.'/42/actions', $form + ['request_id' => (string) Str::uuid()])->assertForbidden();
        $account['groups'] = [['name' => 'visitor'], ['name' => 'cu-dan']];
        $this->postJson($permission, $auth)->assertOk()->assertJsonPath('can_comment', true);
        $this->postJson($comments, $auth)->assertOk()->assertJsonPath('comments.0.id', '40');
        $this->postJson(self::API.'/42/actions', $form + ['request_id' => (string) Str::uuid()])->assertAccepted();
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['status' => 'sent', 'discourse_post_id' => '77']);

        $this->postJson(self::API.'/account?topic_id=43', $auth)->assertOk()->assertJsonPath('can_comment', false);
        $this->postJson(self::API.'/read/comments?topic_id=43&public=1', $auth)->assertForbidden();
        $this->postJson(self::API.'/43/actions', $form + ['request_id' => (string) Str::uuid()])->assertForbidden();
        $this->assertDatabaseEmpty('jobs');

        $topic['details']['can_create_post'] = false;
        $this->postJson($permission, $auth)->assertOk()->assertJsonPath('can_comment', false);
        $this->postJson($comments, $auth)->assertForbidden();
        $topic['details']['can_create_post'] = true;
        $account['groups'] = [['name' => 'visitor-other']];
        $this->postJson($permission, $auth)->assertOk()->assertJsonPath('can_comment', false);
        unset($account['groups']);
        $this->postJson($permission, $auth)->assertOk()->assertJsonPath('can_comment', false);
        $account['groups'] = [['name' => 'cu-dan']];
        $this->postJson($permission, $auth)->assertOk()->assertJsonPath('can_comment', true);
        $this->postJson(self::API.'/42/actions', $form + ['request_id' => (string) Str::uuid()])->assertAccepted();
        $account['groups'] = [['name' => 'visitor']]; // permission revoked before delivery
        $topic['details']['can_create_post'] = false;
        $topic['category_id'] = 14;
        $this->work();
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::FORUM.'/posts.json'));
        $this->assertDatabaseHas('forum_interactions', ['status' => 'failed']);
    }

    public function test_only_resident_group_can_reply_even_in_demo_or_other_privileged_groups(): void
    {
        \App\Models\ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => self::FORUM,
            'credentials' => ['secret' => '', 'category_version' => 3, 'categories' => [
                'management' => '/c/board/5', 'maintenance' => '/c/general/checks/46',
            ]],
        ]);
        Http::fake([self::FORUM.'/groups/cu-dan/members.json*' => Http::response(['members' => []])]);
        $reader = app(\App\Services\DiscoursePublicReader::class)->forMember(self::FORUM, [
            'id' => 92, 'username' => 'reviewer', 'groups' => [['name' => 'visitor']],
        ], app(\App\Services\DiscourseUserDirectory::class));
        $topic = ['details' => ['can_create_post' => true]];
        config(['services.discourse.demo_category_id' => '54']);
        $this->assertFalse($reader->replyPermission(['category_id' => 54] + $topic));
        $this->assertFalse($reader->replyPermission(['category_id' => 54, 'closed' => true] + $topic));
        foreach ([5, 46] as $protected) {
            config(['services.discourse.demo_category_id' => (string) $protected]);
            $this->assertFalse($reader->replyPermission(['category_id' => $protected] + $topic));
        }
        config(['services.discourse.demo_category_id' => '0']);
        $this->assertFalse($reader->replyPermission(['category_id' => 54] + $topic));
        $this->assertFalse($reader->replyPermission($topic));

        foreach (['cu-dan', 'ban-quan-tri', 'chuyen-gia', 'visitor', 'other'] as $group) {
            $actor = app(\App\Services\DiscoursePublicReader::class)->forMember(self::FORUM, [
                'id' => 92, 'username' => 'reviewer', 'groups' => [['name' => $group]],
            ], app(\App\Services\DiscourseUserDirectory::class));
            $this->assertSame($group === 'cu-dan',
                $actor->replyPermission(['category_id' => 14] + $topic));
            $this->assertFalse($actor->replyPermission(['details' => ['can_create_post' => false]]));
            $this->assertNull($actor->replyPermission([]));
        }
    }

    public function test_private_expert_replies_use_the_linked_account_and_recheck_permissions_before_upload(): void
    {
        $internal = 'http://forum_web:8080';
        config(['services.discourse.internal_url' => $internal]);
        \App\Models\ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => self::FORUM,
            'credentials' => ['secret' => '', 'category_version' => 3, 'categories' => [
                'experts' => '/c/experts/14', 'management' => '/c/board/5',
            ]],
        ]);
        $topic = $this->topic([15, 40]) + ['category_id' => 14, 'details' => ['can_create_post' => true]];
        $topic['post_stream']['posts'][0]['cooked'] = 'Private expert discussion';
        $topic['post_stream']['posts'][] = ['id' => 40, 'topic_id' => 42, 'post_number' => 2, 'post_type' => 1, 'cooked' => 'Question'];
        $denied = false;
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'expert-zalo']),
            $internal.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'groups' => [['name' => 'chuyen-gia'], ['name' => 'cu-dan']], 'username' => 'expert']]),
            $internal.'/c/experts/14/l/latest.json*' => function (Request $request) use ($topic) {
                return $request->hasHeader('Api-Username', 'expert')
                    ? Http::response(['topic_list' => ['topics' => [$topic, ['id' => 99, 'category_id' => 5] + $topic]]])
                    : Http::response([], 403);
            },
            $internal.'/site.json' => Http::response(['categories' => []]),
            $internal.'/t/42.json' => function (Request $request) use (&$topic, &$denied) {
                if (! $request->hasHeader('Api-Key')) {
                    return Http::response([], 404);
                }
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));
                $this->assertTrue($request->hasHeader('Api-Username', 'expert'));

                return $denied ? Http::response([], 403) : Http::response($topic);
            },
            $internal.'/posts.json' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Username', 'expert'));
                $this->assertSame(2, $request['reply_to_post_number']);

                return Http::response(['id' => 77, 'topic_id' => 42, 'user_id' => 92]);
            },
        ]);
        $auth = ['access_token' => 'expert-token', 'username' => 'system', 'can_create_post' => true];
        $account = self::API.'/account?topic_id=42';
        $action = self::API.'/42/actions';
        $form = $auth + ['kind' => 'comment', 'body' => 'Expert answer to the private question.', 'reply_to_post_id' => '40'];
        $this->getJson('/api/v1/forum/categories/experts/topics')->assertNotFound();
        $this->postJson(self::API.'/read/category?category=experts', $auth)->assertOk()
            ->assertJsonCount(1, 'topics')->assertJsonPath('topics.0.id', '42');
        $this->postJson(self::API.'/read/topic?topic_id=42', $auth)->assertOk()
            ->assertJsonPath('topic.body', 'Private expert discussion')->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson(self::API.'/read/comments?topic_id=42', $auth)->assertOk()->assertJsonPath('comments.0.id', '40');
        $this->postJson($account, $auth)->assertJsonPath('can_comment', true);
        $this->postJson($action, $form + ['request_id' => (string) Str::uuid()])->assertAccepted();
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['status' => 'sent', 'discourse_post_id' => '77']);
        $this->getJson('/api/v1/forum/topics/42')->assertNotFound();

        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $this->postJson($action, $form + ['request_id' => (string) Str::uuid(),
            'images' => [UploadedFile::fake()->createWithContent('a.gif', $gif)]])->assertAccepted();
        $topic['details'] = ['can_create_post' => false, 'can_edit' => true, 'can_reply_as_new_topic' => true];
        $this->work();
        $this->assertDatabaseHas('forum_interactions', ['status' => 'failed', 'last_error' => 'comment_reply_forbidden']);
        $this->postJson($account, $auth)->assertJsonPath('can_comment', false);
        $this->postJson(self::API.'/read/topic?topic_id=42&include_comments=1', $auth)
            ->assertOk()->assertJsonPath('topic.body', 'Private expert discussion')
            ->assertJsonMissingPath('discussion')->assertJsonMissingPath('topic.replies')->assertDontSee('Question');
        $this->postJson(self::API.'/read/comments?topic_id=42', $auth)->assertForbidden()
            ->assertJsonPath('error', 'forum_reply_forbidden')->assertDontSee('Question');
        $this->postJson($action, $form + ['request_id' => (string) Str::uuid()])->assertForbidden()->assertJsonPath('error', 'forum_reply_forbidden');
        unset($topic['details']);
        $this->postJson(self::API.'/read/comments?topic_id=42', $auth)->assertForbidden();
        $this->postJson($account, $auth)->assertJsonPath('can_comment', null);
        $this->postJson($action, $form + ['request_id' => (string) Str::uuid()])->assertStatus(503);
        $topic['details'] = ['can_create_post' => true];
        $topic['closed'] = true;
        $this->postJson(self::API.'/read/topic?topic_id=42&include_comments=1', $auth)->assertOk()->assertJsonMissingPath('discussion');
        $this->postJson($account, $auth)->assertJsonPath('can_comment', false);
        $this->postJson($action, $form + ['request_id' => (string) Str::uuid()])->assertConflict();
        $topic['closed'] = false;
        $topic['archetype'] = 'private_message';
        $this->postJson(self::API.'/read/topic?topic_id=42', $auth)->assertNotFound();
        unset($topic['archetype']);
        $denied = true;
        $this->postJson($account, $auth)->assertJsonPath('can_comment', null);
        $this->postJson(self::API.'/read/comments?topic_id=42', $auth)->assertNotFound()
            ->assertJsonPath('error', 'forum_actor_denied');
        $this->assertDatabaseEmpty('jobs');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/uploads.json') || str_contains($r->url(), '/groups/'));
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === $internal.'/posts.json'));
    }

    public function test_resident_reads_only_the_two_mapped_categories_as_the_linked_user_until_discourse_denies_access(): void
    {
        $internal = 'http://forum_web:8080';
        config(['services.discourse.internal_url' => $internal]);
        \App\Models\ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => self::FORUM,
            'credentials' => ['secret' => '', 'category_version' => 3, 'categories' => [
                'management' => '/c/board/5', 'maintenance' => '/c/general/checks/46',
            ]],
        ]);
        $allowed = false;
        $topic = $this->topic() + ['category_id' => 46, 'details' => ['can_create_post' => true]];
        $topic['post_stream']['posts'][0]['cooked'] = 'Members only';
        $event = [
            'name' => 'Diễn tập PCCC', 'category_id' => 46, 'post' => ['topic' => ['id' => 42, 'title' => 'Training']],
            'starts_at' => '2026-12-05T01:00:00Z', 'ends_at' => '2026-12-05T03:00:00Z',
        ];
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            $internal.'/u/by-external/*' => Http::response(['user' => ['id' => 92, 'username' => 'resident']]),
            $internal.'/groups/cu-dan/members.json?filter=resident' => Http::response([
                'members' => [['id' => 92, 'username' => 'resident']],
            ]),
            $internal.'/c/board/5/l/latest.json*' => function (Request $request) use (&$allowed) {
                if (! $allowed) {
                    return Http::response([], 403);
                }
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));

                return Http::response(['topic_list' => ['topics' => [
                    ['id' => 91, 'title' => 'Board', 'category_id' => 5],
                    ['id' => 92, 'title' => 'Staff', 'category_id' => 3],
                ]]]);
            },
            $internal.'/c/general/checks/46/l/latest.json*' => function () use (&$allowed, $topic) { return ! $allowed ? Http::response([], 403) : Http::response(['topic_list' => ['topics' => [$topic]]]); },
            $internal.'/discourse-post-event/events.json*' => function (Request $request) use ($event, &$allowed) {
                if (! $allowed) {
                    return Http::response([], 403);
                }
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));
                $this->assertSame('46', $request['category_id']);

                return Http::response(['events' => [$event, ['category_id' => 3, 'name' => 'Other'] + $event,
                    ['is_private' => true, 'name' => 'Private'] + $event,
                    ['starts_at' => '2027-01-01T01:00:00Z'] + $event]]);
            },
            $internal.'/t/42.json' => function () use (&$allowed, $topic) { return ! $allowed ? Http::response([], 403) : Http::response($topic); },
            $internal.'/t/100.json' => Http::response(['category_id' => 3, 'id' => 100] + $topic),
            $internal.'/t/101.json' => Http::response([], 403),
            $internal.'/latest.json*' => Http::response(['topic_list' => ['topics' => [$topic]]]),
        ]);
        $auth = ['access_token' => 'valid-resident-token', 'username' => 'system', 'groups' => ['cu-dan']];
        $read = self::API.'/read/';
        foreach (['management', 'maintenance'] as $category) {
            $this->getJson('/api/v1/forum/categories/'.$category.'/topics')->assertForbidden();
            $this->postJson($read.'category', $auth + ['category' => $category])->assertNotFound();
        }
        $this->postJson($read.'events', $auth + ['month' => '2026-12'])->assertNotFound();
        $this->postJson($read.'events', $auth + ['month' => '2026-13'])->assertUnprocessable();
        $this->postJson($read.'category?category=management', [])->assertUnprocessable();
        $allowed = true;
        $this->postJson($read.'category', $auth + ['category' => 'management'])->assertOk()
            ->assertJsonCount(1, 'topics')->assertJsonPath('topics.0.id', '91');
        $this->postJson($read.'category', $auth + ['category' => 'maintenance'])->assertOk()->assertJsonPath('topics.0.id', '42');
        $this->postJson($read.'events?month=2026-12', $auth)->assertOk()->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.title', 'Diễn tập PCCC')->assertJsonPath('events.0.topic_id', '42')
            ->assertJsonPath('events.0.start', '2026-12-05 08:00')->assertJsonPath('events.0.end', '2026-12-05 10:00');
        $this->postJson($read.'topic?topic_id=42&include_comments=1', $auth)
            ->assertOk()->assertJsonPath('topic.body', 'Members only')->assertJsonCount(0, 'discussion.comments')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($read.'topic', $auth + ['topic_id' => '100'])->assertNotFound();
        $this->postJson($read.'topic', $auth + ['topic_id' => '101'])->assertNotFound();
        $this->postJson($read.'comments?topic_id=42', $auth)->assertOk()->assertJsonCount(0, 'comments');
        $this->postJson(self::API.'/account?topic_id=42', $auth)->assertOk()->assertJsonPath('can_comment', true);
        $this->getJson('/api/v1/forum/topics')->assertOk()->assertJsonCount(0, 'topics');
        $this->getJson('/api/v1/forum/topics/42')->assertNotFound();
        $this->getJson('/api/v1/forum/topics/42/comments')->assertNotFound();
        $allowed = false;
        $this->postJson($read.'topic', $auth + ['topic_id' => '42'])->assertNotFound();
        $this->postJson($read.'comments', $auth + ['topic_id' => '42'])->assertNotFound();
        $this->postJson(self::API.'/account?topic_id=42', $auth)->assertOk()->assertJsonPath('can_comment', null);
        $this->postJson(self::API.'/42/actions', $auth + [
            'request_id' => (string) Str::uuid(), 'kind' => 'comment', 'body' => 'Group membership has been revoked.',
        ])->assertNotFound();
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_member_access_uses_discourse_category_without_local_group_checks(): void
    {
        \App\Models\ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => self::FORUM,
            'credentials' => ['secret' => '', 'category_version' => 3, 'categories' => ['management' => '/c/board/5']],
        ]);
        $groups = [['name' => 'cu-dan']];
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'resident']),
            self::FORUM.'/u/by-external/*' => function () use (&$groups) {
                return Http::response(['user' => ['id' => 92, 'username' => 'resident', 'groups' => $groups]]);
            },
            self::FORUM.'/c/board/5/l/latest.json*' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Username', 'resident'));

                return Http::response(['topic_list' => ['topics' => [['id' => 93, 'title' => 'Board', 'category_id' => 5]]]]);
            },
        ]);
        $path = self::API.'/read/category?category=management&page=1';
        $auth = ['access_token' => 'resident-token', 'groups' => [['name' => 'cu-dan']], 'admin' => true];
        $this->postJson($path, $auth)->assertOk()->assertJsonPath('topics.0.id', '93');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/groups/'));

        $groups = [['name' => 'cu-dan-khac'], ['name' => 'chung-cu']];
        $this->postJson($path, $auth)->assertOk()->assertJsonPath('topics.0.id', '93');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/groups/'));

    }

    public function test_review_category_requires_configured_path_and_real_discourse_actor_permission(): void
    {
        config(['services.discourse.review_category_path' => '']);
        \App\Models\ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => self::FORUM,
            'credentials' => ['secret' => '', 'category_version' => 3, 'categories' => ['management' => '/c/board/5']],
        ]);
        $this->getJson('/api/v1/forum/categories/review/topics')->assertNotFound();
        config(['services.discourse.review_category_path' => '54']);
        $this->assertSame('/c/dev/54', \App\Services\DiscourseMiniAppSettings::current()['categories']['review']);
        config(['services.discourse.review_category_path' => '/c/miniapp-review/54']);
        $this->getJson('/api/v1/forum/categories/review/topics')->assertForbidden();
        $allowed = false;
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'reviewer']),
            self::FORUM.'/u/by-external/*' => Http::response(['user'=>['id'=>92,'username'=>'reviewer','active'=>true,'groups'=>[]]]),
            self::FORUM.'/c/miniapp-review/54/l/latest.json*' => function (Request $request) use (&$allowed) {
                $this->assertTrue($request->hasHeader('Api-Key','writer-key'));
                $this->assertTrue($request->hasHeader('Api-Username','reviewer'));
                return $allowed ? Http::response(['topic_list'=>['topics'=>[
                    ['id'=>93,'title'=>'Sample image','category_id'=>54],
                    ['id'=>94,'title'=>'Other category','category_id'=>5],
                ]]]) : Http::response([],403);
            },
            self::FORUM.'/t/93.json' => fn (Request $request) => Http::response([
                'id'=>93,'title'=>'Sample image','category_id'=>54,
                'post_stream'=>['stream'=>[15],'posts'=>[['id'=>15,'post_number'=>1,'cooked'=>'<p>Sample image</p>']]],
            ]),
        ]);
        $path = self::API.'/read/category?category=review';
        config(['services.discourse.review_category_path' => '']);
        $this->postJson($path,['access_token'=>'reviewer-token'])->assertNotFound()
            ->assertJsonPath('error', 'forum_review_not_configured');
        config(['services.discourse.review_category_path' => '/c/miniapp-review/54']);
        $this->postJson($path,['access_token'=>'reviewer-token','admin'=>true])->assertNotFound()
            ->assertJsonPath('error', 'forum_review_access_denied');
        $allowed = true;
        $this->postJson($path,['access_token'=>'reviewer-token'])->assertOk()
            ->assertJsonCount(1,'topics')->assertJsonPath('topics.0.id','93');
        $this->getJson('/api/v1/forum/topics/93')->assertNotFound();
        $this->postJson(self::API.'/read/topic?topic_id=93',['access_token'=>'reviewer-token'])
            ->assertOk()->assertJsonPath('topic.id','93');
    }

    public function test_review_check_command_uses_reviewer_actor_without_changes(): void
    {
        config(['services.discourse.review_category_path' => '']);
        $this->artisan('forum:check-review', ['discourse_user_id' => '92'])
            ->expectsOutput('Review category not configured. Check DISCOURSE_MINIAPP_REVIEW_CATEGORY_PATH.')
            ->assertExitCode(1);
        config(['services.discourse.review_category_path' => '54']);
        \App\Models\ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => self::FORUM,
            'credentials' => ['secret' => '', 'category_version' => 3, 'categories' => ['management' => '/c/board/5']],
        ]);
        $allowed = false;
        Http::fake([
            self::FORUM.'/admin/users/92.json' => Http::response(['id'=>92,'username'=>'reviewer','admin'=>false,'active'=>true]),
            self::FORUM.'/c/dev/54/l/latest.json*' => function (Request $request) use (&$allowed) {
                $this->assertTrue($request->hasHeader('Api-Username', 'reviewer'));
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));
                return $allowed ? Http::response(['topic_list'=>['topics'=>[
                    ['id'=>121,'title'=>'Demo','category_id'=>54],
                    ['id'=>93,'title'=>'Other','category_id'=>5],
                ]]]) : Http::response([],403);
            },
        ]);
        $this->artisan('forum:check-review', ['discourse_user_id' => '92'])->assertExitCode(1);
        $allowed = true;
        $this->artisan('forum:check-review', ['discourse_user_id' => '92'])
            ->expectsOutput('Review category read OK. Visible topics on first page: 1.')
            ->assertExitCode(0);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_alnata_maintenance_uses_canonical_slug_after_parent_rename(): void
    {
        $forum = 'https://forum.alnataplus.com';
        config(['services.discourse.base_url' => $forum]);
        $saved = \App\Models\ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => $forum,
            'credentials' => ['secret' => '', 'category_version' => 3, 'categories' => [
                'operations' => '/c/general/4',
                'maintenance' => '/c/general/lich-bao-tri-dien-tap/46',
                'law' => '/c/custom/7',
            ]],
        ]);
        $settings = \App\Services\DiscourseMiniAppSettings::current();
        $this->assertSame('/c/bao-cao-van-hanh/4', $settings['categories']['operations']);
        $this->assertSame('/c/bao-cao-van-hanh/lich-bao-tri-dien-tap/46', $settings['categories']['maintenance']);
        $this->assertSame('/c/custom/7', $settings['categories']['law']);
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id'=>'maintenance-reader']),
            $forum.'/u/by-external/*' => Http::response(['user'=>['id'=>92,'username'=>'reader','active'=>true,'groups'=>[]]]),
            $forum.'/c/general/lich-bao-tri-dien-tap/46/l/latest.json*' => Http::response([],301,[
                'Location'=>$forum.'/c/bao-cao-van-hanh/lich-bao-tri-dien-tap/46/l/latest.json',
            ]),
            $forum.'/c/bao-cao-van-hanh/lich-bao-tri-dien-tap/46/l/latest.json*' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Username', 'reader'));
                return Http::response(['topic_list'=>['topics'=>[
                    ['id'=>89,'title'=>'Maintenance introduction','category_id'=>46],
                    ['id'=>88,'title'=>'Fire drill','category_id'=>46],
                    ['id'=>99,'title'=>'Other category','category_id'=>4],
                ]]]);
            },
        ]);
        $this->postJson(self::API.'/read/category', ['category'=>'maintenance','access_token'=>'maintenance-token'])
            ->assertOk()->assertJsonCount(2,'topics')->assertJsonPath('topics.0.id','89');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/c/general/lich-bao-tri-dien-tap/'));
        $credentials = $saved->credentials;
        $credentials['categories']['maintenance'] = '/c/custom/maintenance/99';
        $saved->update(['credentials' => $credentials]);
        $this->assertSame('/c/custom/maintenance/99', \App\Services\DiscourseMiniAppSettings::current()['categories']['maintenance']);
    }

    public function test_review_feature_is_runtime_only_and_public_preview_respects_discourse_acl(): void
    {
        \App\Models\ServiceConnection::create([
            'service' => 'discourse_miniapp', 'base_url' => self::FORUM,
            'credentials' => ['secret' => '', 'category_version' => 3, 'categories' => ['management' => '/c/board/5']],
        ]);
        config(['services.discourse.review_category_path' => '']);
        $this->getJson('/api/v1/miniapp/features')->assertOk()
            ->assertExactJson(['review_category_enabled'=>false])->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/v1/forum/categories/review/topics?review_preview=1')->assertNotFound();
        config(['services.discourse.review_category_path' => '54']);
        $this->getJson('/api/v1/miniapp/features')->assertOk()->assertExactJson(['review_category_enabled'=>true]);

        $public = true;
        Http::fake([
            self::FORUM.'/c/dev/54/l/latest.json*' => function (Request $request) use (&$public) {
                $this->assertFalse($request->hasHeader('Api-Key'));
                $this->assertFalse($request->hasHeader('Api-Username'));
                return $public ? Http::response(['topic_list'=>['topics'=>[
                    ['id'=>121,'title'=>'Demo','category_id'=>54],
                    ['id'=>99,'title'=>'Outside','category_id'=>5],
                ]]]) : Http::response([],403);
            },
            self::FORUM.'/t/121.json' => function (Request $request) use (&$public) {
                $this->assertFalse($request->hasHeader('Api-Key'));
                return $public ? Http::response([
                    'id'=>121,'title'=>'Demo','category_id'=>54,
                    'post_stream'=>['stream'=>[15],'posts'=>[['id'=>15,'post_number'=>1,'cooked'=>'<p>Demo</p>']]],
                ]) : Http::response([],404);
            },
            self::FORUM.'/t/99.json' => Http::response(['id'=>99,'title'=>'Outside','category_id'=>5]),
        ]);
        $list = '/api/v1/forum/categories/review/topics?review_preview=1';
        $topic = '/api/v1/forum/topics/121?review_preview=1';
        $this->getJson($list)->assertOk()->assertJsonCount(1,'topics')->assertJsonPath('topics.0.id','121');
        $this->getJson($topic)->assertOk()->assertJsonPath('topic.id','121');
        $this->getJson('/api/v1/forum/topics/99?review_preview=1')->assertNotFound();
        $public = false;
        $this->getJson($list)->assertNotFound();
        $this->getJson($topic)->assertNotFound();
        config(['services.discourse.review_category_path' => '']);
        $this->getJson('/api/v1/miniapp/features')->assertOk()->assertExactJson(['review_category_enabled'=>false]);
        $this->getJson($list)->assertNotFound();
        $this->getJson($topic)->assertNotFound();
    }

    public function test_dedicated_review_api_only_reads_category_60_and_is_disabled_by_env(): void
    {
        $forum = 'https://forum.alnataplus.com';
        config(['services.discourse.base_url' => $forum,
            'services.discourse.review_category_path' => '/c/miniapp-review/60',
            'services.discourse.review_api_key' => '',
            'services.discourse.review_api_username' => 'miniapp-review-reader']);
        $list = '/api/v1/forum/categories/review/topics?review_preview=1';
        $topic = '/api/v1/forum/topics/162?review_preview=1';
        Http::fake([
            $forum.'/c/miniapp-review/60/l/latest.json*' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Key', 'review-only-key'));
                $this->assertTrue($request->hasHeader('Api-Username', 'miniapp-review-reader'));
                return Http::response(['topic_list' => ['topics' => [
                    ['id'=>162,'title'=>'Demo','category_id'=>60],
                    ['id'=>93,'title'=>'Outside','category_id'=>54],
                    ['id'=>164,'title'=>'Private','category_id'=>60,'archetype'=>'private_message'],
                ]]]);
            },
            $forum.'/t/162.json' => function (Request $request) {
                $this->assertTrue($request->hasHeader('Api-Key', 'review-only-key'));
                return Http::response(['id'=>162,'title'=>'Demo','category_id'=>60,
                    'post_stream'=>['stream'=>[15,16],'posts'=>[['id'=>15,'post_number'=>1,'cooked'=>'<p>Demo</p>']]]]);
            },
            $forum.'/t/93.json' => Http::response(['id'=>93,'title'=>'Outside','category_id'=>54]),
        ]);
        $this->getJson('/api/v1/miniapp/features')->assertJsonPath('review_category_enabled', false);
        $this->getJson($list)->assertNotFound();
        Http::assertNothingSent();
        config(['services.discourse.review_api_key' => 'review-only-key']);
        $this->getJson('/api/v1/miniapp/features')->assertJsonPath('review_category_enabled', true);
        $this->getJson($list)->assertOk()->assertJsonCount(1, 'topics')->assertJsonPath('topics.0.id', '162');
        $this->getJson($topic.'&include_comments=1')->assertOk()->assertJsonPath('topic.id', '162')
            ->assertJsonMissingPath('discussion')->assertJsonMissingPath('topic.replies');
        $this->getJson('/api/v1/forum/topics/93?review_preview=1')->assertNotFound();
        $this->getJson($list.'&subcategory=54')->assertNotFound();
        $this->getJson('/api/v1/forum/categories/review/topics')->assertNotFound();
        $this->artisan('forum:check-review-api')->expectsOutput('Review API OK. Visible topics: 1.')->assertExitCode(0);
        config(['services.discourse.review_category_path' => '']);
        $this->getJson('/api/v1/miniapp/features')->assertJsonPath('review_category_enabled', false);
        $this->getJson($list)->assertNotFound();
        $this->getJson($topic)->assertNotFound();
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_legacy_demo_env_reads_actual_dev_only_as_linked_actor(): void
    {
        $forum = 'https://forum.alnataplus.com';
        config(['services.discourse.base_url' => $forum,
            'services.discourse.review_category_path' => '/c/miniapp-review/60',
            'services.discourse.review_api_key' => '',
            'services.discourse.demo_category_id' => '54']);
        $allowed = true;
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id'=>'demo-guest']),
            $forum.'/u/by-external/*' => Http::response(['user'=>['id'=>92,'username'=>'demo-visitor','active'=>true,'groups'=>[['name'=>'visitor']]]]),
            $forum.'/c/dev/54/l/latest.json*' => function (Request $request) use (&$allowed) {
                $this->assertTrue($request->hasHeader('Api-Key', 'writer-key'));
                $this->assertTrue($request->hasHeader('Api-Username', 'demo-visitor'));
                return $allowed ? Http::response(['topic_list'=>['topics'=>[
                    ['id'=>130,'title'=>'Dev demo','category_id'=>54], ['id'=>162,'title'=>'Outside','category_id'=>60],
                ]]]) : Http::response([],403);
            },
            $forum.'/t/130.json' => function (Request $request) use (&$allowed) {
                if (! $request->hasHeader('Api-Key')) return Http::response([],404);
                $this->assertTrue($request->hasHeader('Api-Username', 'demo-visitor'));
                return $allowed ? Http::response(['id'=>130,'category_id'=>54,'title'=>'Dev demo','details'=>['can_create_post'=>true],
                    'post_stream'=>['stream'=>[15],'posts'=>[['id'=>15,'post_number'=>1,'cooked'=>'<p>Demo</p>']]]]) : Http::response([],403);
            },
            $forum.'/t/162.json' => Http::response(['id'=>162,'category_id'=>60,'title'=>'Outside']),
        ]);
        $list = '/api/v1/forum/categories/review/topics?review_preview=1';
        $topic = '/api/v1/forum/topics/130?review_preview=1';
        $this->getJson('/api/v1/miniapp/features')->assertJsonPath('review_category_enabled', true);
        $this->getJson($list)->assertForbidden();
        $this->getJson($topic)->assertForbidden();
        Http::assertNothingSent();
        $auth = ['access_token'=>'visitor-token'];
        $this->postJson(self::API.'/read/category?category=review', $auth)->assertOk()->assertJsonCount(1,'topics')->assertJsonPath('topics.0.id','130');
        $this->postJson(self::API.'/read/topic?topic_id=130&review_preview=1', $auth)->assertOk()->assertJsonPath('topic.id','130')->assertJsonMissingPath('topic.replies');
        $this->postJson(self::API.'/account?topic_id=130', $auth)->assertOk()->assertJsonPath('can_comment', false);
        $this->postJson(self::API.'/read/topic?topic_id=162&review_preview=1', $auth)->assertNotFound();
        $allowed = false;
        $this->postJson(self::API.'/read/category?category=review', $auth)->assertNotFound();
        $this->postJson(self::API.'/read/topic?topic_id=130&review_preview=1', $auth)->assertNotFound();
        config(['services.discourse.demo_category_id'=>'0','services.discourse.review_category_path'=>'']);
        $this->getJson('/api/v1/miniapp/features')->assertJsonPath('review_category_enabled', false);
        $this->getJson($list)->assertNotFound();
        $this->getJson($topic)->assertNotFound();
    }

    private function topic(array $postIds = [15]): array
    {
        return ['id' => 42, 'title' => 'Tin cư dân', 'post_stream' => [
            'stream' => $postIds, 'posts' => [['id' => 15, 'post_number' => 1]],
        ]];
    }

    private function work(string $queue = ForumInteraction::QUEUE): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true, '--sleep' => 0])
            ->assertSuccessful();
    }
}
