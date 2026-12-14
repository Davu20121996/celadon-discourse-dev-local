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

    public function test_privacy_tab_loads_the_policy_category_over_internal_http_for_existing_settings(): void
    {
        config(['services.discourse.internal_url' => 'http://forum_web:8080']);
        ServiceConnection::create([
            'service' => 'discourse_miniapp',
            'base_url' => 'https://forum.alnataplus.com',
            'credentials' => ['secret' => '', 'category_version' => 1, 'categories' => ['law' => '/c/phap-luat/7']],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'http://forum_web:8080/site.json' => Http::response(['categories' => []]),
            'http://forum_web:8080/c/chinh-sach/45/l/latest.json*' => Http::response(['topic_list' => ['topics' => [
                ['id' => 86, 'title' => 'Chính sách quyền riêng tư'],
            ]]]),
        ]);

        $this->getJson('/api/v1/forum/categories/privacy/topics?sort=latest')->assertOk()
            ->assertJsonPath('topics.0.id', '86');
    }

    public function test_alnata_categories_and_announcements_use_internal_http(): void
    {
        config(['services.discourse.internal_url' => 'http://forum_web:8080']);
        ServiceConnection::create([
            'service' => 'discourse_miniapp',
            'base_url' => 'https://forum.alnataplus.com',
            'credentials' => ['secret' => '', 'categories' => ['operations' => '/c/wrong/99']],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'http://forum_web:8080/site.json' => Http::response(['categories' => []]),
            'http://forum_web:8080/c/general/4/l/latest.json*' => Http::response(['topic_list' => ['topics' => []]]),
            'http://forum_web:8080/tags.json' => Http::response(['tags' => [
                ['id' => 7, 'name' => 'Thông Báo', 'slug' => 'thong-bao'],
            ]]),
            'http://forum_web:8080/tag/thong-bao/7.json?page=1&per_page=8' => Http::response(['topic_list' => ['topics' => [
                ['id' => 3, 'title' => 'News'], ['id' => 4, 'title' => 'Hidden', 'visible' => false],
            ]]]),
        ]);
        $this->getJson('/api/v1/forum/categories/operations/topics')->assertOk()->assertJsonCount(0, 'topics');
        $this->getJson('/api/v1/forum/categories/notifications/topics?page=2')->assertOk()
            ->assertJsonCount(1, 'topics')->assertJsonPath('topics.0.id', '3');
        $this->getJson('/api/v1/forum/link')->assertJsonPath('url', 'https://forum.alnataplus.com/latest');
    }

    public function test_internal_transport_rejects_public_domain_configuration(): void
    {
        config(['services.discourse.internal_url' => 'http://forum.alnataplus.com']);
        Http::preventStrayRequests();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid DISCOURSE_INTERNAL_URL');
        \App\Services\DiscourseHttp::client('https://forum.alnataplus.com');
    }

    public function test_link_returns_only_the_saved_public_forum_url(): void
    {
        config(['bridge.discourse.callback' => 'https://fallback.example.test/session/sso_login']);
        ServiceConnection::create([
            'service' => 'discourse_miniapp',
            'base_url' => 'https://forum.example.test/',
            'credentials' => ['secret' => 'unused'],
        ]);

        $this->getJson('/api/v1/forum/link')->assertOk()->assertExactJson([
            'url' => 'https://forum.example.test/latest',
        ]);
    }

    public function test_link_is_null_without_a_public_https_forum_origin(): void
    {
        config(['bridge.discourse.callback' => '', 'services.discourse.base_url' => 'http://localhost:18090']);

        $this->getJson('/api/v1/forum/link')->assertOk()->assertExactJson(['url' => null]);
    }

    public function test_feed_uses_guest_api_and_keeps_only_public_topic_fields(): void
    {
        config([
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'services.discourse.api_key' => 'test-admin-key',
            'services.discourse.api_username' => 'test-admin',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/latest.json?page=0&per_page=8' => Http::response([
                'topic_list' => ['more_topics_url' => '/latest?page=1', 'topics' => [
                    ['id' => 15, 'title' => 'Pool &amp; garden', 'posts_count' => 4, 'posters' => ['unused']],
                    ['id' => 16, 'title' => 'Unlisted', 'visible' => false],
                    ['id' => 17, 'title' => 'Direct message', 'archetype' => 'private_message'],
                ]],
            ]),
            'https://forum.example.test/latest.json?page=1&per_page=8' => Http::response([
                'topic_list' => ['topics' => [['id' => 18, 'title' => 'Page two']]],
            ]),
        ]);

        $this->getJson('/api/v1/forum/topics')->assertOk()->assertExactJson(['page' => 1, 'has_next' => true, 'topics' => [
            ['id' => '15', 'title' => 'Pool & garden', 'replies' => 3],
        ]]);
        $this->getJson('/api/v1/forum/topics?page=1')->assertOk();
        $this->getJson('/api/v1/forum/topics?page=2')->assertOk()->assertExactJson(['page' => 2, 'has_next' => false, 'topics' => [
            ['id' => '18', 'title' => 'Page two', 'replies' => 0],
        ]]);
        $this->getJson('/api/v1/forum/topics?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Api-Key')
            && ! $request->hasHeader('Api-Username') && ! $request->hasHeader('Authorization')
            && ! $request->hasHeader('Cookie'));
    }

    public function test_category_feed_uses_its_saved_link_and_has_a_separate_public_feed(): void
    {
        ServiceConnection::create([
            'service' => 'discourse_miniapp',
            'base_url' => 'https://forum.example.test',
            'credentials' => [
                'secret' => 'unused',
                'topics' => ['management' => '15'],
                'categories' => ['management' => '/c/community/management/18', 'operations' => '/c/operations/20'],
            ],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/site.json' => Http::response(['categories' => [
                ['id' => 19, 'parent_category_id' => 18, 'slug' => 'meetings', 'name' => 'Meetings'],
                ['id' => 21, 'parent_category_id' => 18, 'slug' => 'private', 'name' => 'Private', 'read_restricted' => true],
                ['id' => 22, 'parent_category_id' => 20, 'slug' => 'other', 'name' => 'Other', 'read_restricted' => true],
            ]]),
            'https://forum.example.test/c/community/management/18/l/top.json?page=0&per_page=8&period=weekly' => Http::response([
                'topic_list' => ['more_topics_url' => '/c/community/management/18/l/latest?page=1', 'topics' => [
                    ['id' => 15, 'title' => 'Notice'], ['id' => 42, 'title' => 'Meeting minutes', 'posts_count' => 5],
                ]],
            ]),
            'https://forum.example.test/c/community/management/18/l/top.json?page=1&per_page=8&period=weekly' => Http::response([
                'topic_list' => ['topics' => [['id' => 75, 'title' => 'Repairs']]],
            ]),
            'https://forum.example.test/c/community/management/meetings/19/l/latest.json?page=0&per_page=8' => Http::response([
                'topic_list' => ['topics' => [['id' => 80, 'title' => 'Next meeting']]],
            ]),
            'https://forum.example.test/c/operations/20/l/latest.json?page=0&per_page=8' => Http::response(['secret' => 'Private report'], 403),
        ]);

        $this->getJson('/api/v1/forum/categories/management/topics')->assertOk()->assertJsonCount(2, 'topics')
            ->assertJsonPath('topics.1.title', 'Meeting minutes')->assertJsonPath('has_next', true)
            ->assertJsonPath('hot', true)->assertJsonPath('subcategories', [['id' => '19', 'name' => 'Meetings']]);
        $this->getJson('/api/v1/forum/categories/management/topics?page=2')->assertOk()->assertJsonCount(1, 'topics')
            ->assertJsonPath('topics.0.title', 'Repairs')->assertJsonPath('has_next', false);
        $this->getJson('/api/v1/forum/categories/management/topics?subcategory=19')->assertOk()
            ->assertJsonPath('category_name', 'Meetings')->assertJsonPath('hot', false)
            ->assertJsonPath('topics.0.title', 'Next meeting');
        $this->getJson('/api/v1/forum/categories/management/topics?subcategory=21')->assertNotFound();
        $this->getJson('/api/v1/forum/categories/operations/topics')->assertNotFound()->assertDontSee('Private report');
        $this->getJson('/api/v1/forum/categories/law/topics')->assertOk()->assertJsonPath('configured', false);
        $this->getJson('/api/v1/forum/categories/banner-pool/topics')->assertNotFound();

        Http::assertSentCount(5);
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
                        '<p>Open daily.</p><script>hidden()</script><p>Bring your ID &amp; towel.</p>'
                        .'<table><tbody><tr><th colspan="2" onclick="hidden()"></th></tr>'
                        .'<tr><td rowspan=2></td><td colspan="-1"></td></tr></tbody></table>'],
                ]],
            ]),
        ]);

        $this->getJson('/api/v1/forum/topics/banner-pool?topic_id=16')->assertOk()->assertExactJson(['topic' => [
            'url' => 'https://forum.example.test/t/15',
            'id' => '15', 'title' => 'Pool opening hours', 'author' => 'Management', 'author_username' => '',
            'body' => "Open daily.\n\nBring your ID & towel.", 'replies' => 1,
            'html' => '<p>Open daily.</p><p>Bring your ID &amp; towel.</p>'
                .'<table><tbody><tr><th colspan="2"></th></tr>'
                .'<tr><td rowspan="2"></td><td></td></tr></tbody></table>',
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

    public function test_confirmed_comment_refreshes_a_stale_public_topic(): void
    {
        config(['bridge.discourse.callback' => 'https://forum.example.test/session/sso_login']);
        $first = ['id' => 100, 'topic_id' => 15, 'post_number' => 1, 'post_type' => 1, 'cooked' => 'Original post'];
        $reply = ['id' => 101, 'topic_id' => 15, 'post_number' => 2, 'post_type' => 1, 'cooked' => '<p>New reply</p>',
            'username' => 'resident', 'avatar_template' => '/user_avatar/forum.example.test/resident/{size}/1.png'];
        $topic = ['id' => 15, 'title' => 'Conversation'];
        Http::fake([
            'https://forum.example.test/t/15.json' => Http::sequence()
                ->push($topic + ['post_stream' => ['stream' => [100], 'posts' => [$first]]])
                ->push($topic + ['post_stream' => ['stream' => [100, 101], 'posts' => [$first, $reply]]]),
        ]);
        $this->getJson('/api/v1/forum/topics/15/comments')->assertOk()->assertJsonCount(0, 'comments');
        $this->getJson('/api/v1/forum/topics/15/comments?expected=101')->assertOk()->assertJsonPath('comments.0.id', '101');
        $this->getJson('/api/v1/forum/topics/15/comments')->assertOk()->assertJsonPath('comments.0.id', '101');
        $this->getJson('/api/v1/forum/topics/15?include_comments=1')->assertOk()
            ->assertJsonPath('discussion.comments.0.id', '101')
            ->assertJsonPath('discussion.comments.0.avatar', 'https://forum.example.test/user_avatar/forum.example.test/resident/80/1.png')
            ->assertJsonPath('discussion.comments.0.html', '<p>New reply</p>');
        Http::assertSentCount(2);
    }

    public function test_inflight_topic_read_cannot_repopulate_cache_after_comment_delivery(): void
    {
        config(['bridge.discourse.callback' => 'https://forum.example.test/session/sso_login']);
        $forum = 'https://forum.example.test';
        $reader = app(\App\Services\DiscoursePublicReader::class);
        $old = ['id' => 15, 'title' => 'Conversation', 'post_stream' => ['stream' => [100]]];
        $new = ['id' => 15, 'title' => 'Conversation', 'post_stream' => ['stream' => [100, 101]]];
        $calls = 0;
        Http::fake([$forum.'/t/15.json' => function () use (&$calls, $reader, $forum, $old, $new) {
            if (++$calls === 1) {
                $reader->forgetTopic($forum, '15');
                return Http::response($old);
            }
            return Http::response($new);
        }]);
        $this->assertSame(['100'], $reader->postIds($reader->topic($forum, '15')));
        $this->assertSame(['100', '101'], $reader->postIds($reader->topic($forum, '15')));
        $this->assertSame(['100', '101'], $reader->postIds($reader->topic($forum, '15')));
        Http::assertSentCount(2);
    }

    public function test_public_discussion_pages_visible_comments_and_preserves_reply_context(): void
    {
        config(['bridge.discourse.callback' => 'https://forum.example.test/session/sso_login']);
        $first = ['id' => 100, 'topic_id' => 15, 'post_number' => 1, 'post_type' => 1, 'cooked' => 'Original post'];
        $posts = collect(range(101, 114))->mapWithKeys(fn ($id) => [$id => [
            'id' => $id, 'topic_id' => 15, 'post_number' => $id - 99, 'post_type' => 1,
            'name' => 'Cư dân '.$id, 'username' => 'resident', 'cooked' => '<p>Bình luận '.$id.'</p>',
            'avatar_template' => '/letter_avatar_proxy/v4/letter/c/123/{size}.png',
        ]])->all();
        $posts[103]['cooked'] = '<p>Phản hồi&nbsp;hiển thị</p><script>secret()</script>';
        $posts[103]['reply_to_post_number'] = 2;
        $posts[103]['reply_to_user'] = ['username' => 'parent', 'email' => 'private@example.test'];
        $posts[104]['hidden'] = true;
        $posts[105]['topic_id'] = 29;
        $posts[106]['post_type'] = 3;
        $posts[107]['avatar_template'] = 'https://other.example.test/{size}.png';
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/t/15.json' => Http::response([
                'id' => 15, 'title' => 'Public conversation', 'post_stream' => [
                    'stream' => range(100, 114), 'posts' => [$first, $posts[101], $posts[102]],
                ],
            ]),
            'https://forum.example.test/t/15/posts.json*' => function (Request $request) use ($posts) {
                $this->assertFalse($request->hasHeader('Api-Key'));
                $this->assertFalse($request->hasHeader('Cookie'));
                $query = parse_url($request->url(), PHP_URL_QUERY);
                $this->assertStringStartsWith('post_ids%5B%5D=103&post_ids%5B%5D=104', $query);
                parse_str($query, $params);

                return Http::response(['post_stream' => ['posts' => array_values(array_intersect_key($posts, array_flip($params['post_ids'])))]]);
            },
        ]);

        $this->getJson('/api/v1/forum/topics/15/comments')->assertOk()->assertJsonCount(9, 'comments')
            ->assertJsonPath('comments.0.id', '103')->assertJsonPath('comments.0.body', 'Phản hồi hiển thị')
            ->assertJsonPath('comments.0.reply_to_number', 2)->assertJsonPath('comments.0.reply_to_username', 'parent')
            ->assertJsonPath('comments.0.avatar', 'https://forum.example.test/letter_avatar_proxy/v4/letter/c/123/80.png')
            ->assertJsonPath('comments.1.avatar', null)->assertJsonPath('before', '103')
            ->assertDontSee('private@example.test')->assertDontSee('secret()')->assertDontSee('Bình luận 104');
        $this->getJson('/api/v1/forum/topics/15/comments?before=103')->assertOk()->assertJsonCount(2, 'comments')
            ->assertJsonPath('comments.0.id', '101')->assertJsonPath('before', null);
        $this->getJson('/api/v1/forum/topics/15/comments?before=999')->assertConflict()->assertJsonPath('error', 'comment_cursor_expired');
    }
}
