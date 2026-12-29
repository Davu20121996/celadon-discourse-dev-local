<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\ServiceConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminServiceConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_an_authenticated_admin_can_reveal_configured_api_credentials(): void
    {
        $path = '/admin/connections/discourse/reveal/api_key';
        config(['auth.backend_admin.enabled' => true, 'services.discourse.api_key' => 'discourse-test-secret',
            'bridge.discourse.secret' => 'discourse-connect-test-secret',
            'services.discourse.interactions_api_key' => 'interactions-test-secret',
            'services.authentik.provision_token' => 'authentik-test-secret',
            'services.authentik.web.client_secret' => 'oidc-test-secret',
            'services.authentik.web.signing_key' => "public-test-key\nsecond-line",
            'services.glpi.user_token' => 'glpi-user-test-secret', 'services.glpi.app_token' => 'glpi-app-test-secret']);

        $this->post($path)->assertRedirect('/admin/login');
        $this->signInAsAdmin();
        $this->get('/admin')->assertOk()->assertDontSee('test-secret')->assertDontSee('public-test-key')
            ->assertSee('Hiện Client Secret')->assertSee('Sao chép')
            ->assertSee('credential-vault', false)->assertSee('data-secret-toggle', false)
            ->assertSee('Hiện Khóa DiscourseConnect');
        $this->post($path)->assertOk()->assertContent('discourse-test-secret')->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/admin/connections/discourse/reveal/interactions_api_key')->assertOk()->assertContent('interactions-test-secret');
        $this->post('/admin/connections/authentik/reveal/api_token')->assertOk()->assertContent('authentik-test-secret');
        $this->post('/admin/connections/authentik_provider/reveal/client_secret')->assertOk()->assertContent('oidc-test-secret');
        $this->post('/admin/connections/authentik_provider/reveal/signing_key')->assertOk()->assertContent("public-test-key\nsecond-line");
        $this->post('/admin/connections/glpi/reveal/user_token')->assertNotFound();
        $this->post('/admin/connections/glpi/reveal/app_token')->assertNotFound();
        $this->post('/admin/connections/discourse_miniapp/reveal/secret')->assertOk()->assertContent('discourse-connect-test-secret');
        $this->post('/admin/connections/discourse/reveal/client_secret')->assertNotFound();
    }

    public function test_saved_token_is_encrypted_reused_and_never_rendered_or_sent_to_a_changed_url(): void
    {
        config(['auth.backend_admin.enabled' => true]);
        $url = '/admin/connections/authentik';
        $account = ['action' => 'save', 'base_url' => 'http://authentik:9000', 'api_token' => 'an-authentik-secret'];

        $this->post($url, $account)->assertRedirect('/admin/login');
        $this->signInAsAdmin();
        $this->post($url, $account)->assertRedirect('/admin')->assertSessionHas('connection_feedback.success', true);
        $this->assertStringNotContainsString($account['api_token'], DB::table('service_connections')->value('credentials'));
        $this->assertSame($account['api_token'], ServiceConnection::settings('authentik')['credentials']['api_token']);
        $this->get('/admin')->assertOk()->assertSee($account['base_url'])->assertDontSee($account['api_token']);

        Http::preventStrayRequests();
        Http::fake(['http://authentik:9000/api/v3/core/users/me/' => Http::response(['user' => ['pk' => 1]])]);
        $this->post($url, ['action' => 'test', 'base_url' => $account['base_url']])
            ->assertSessionHas('connection_feedback.success', true);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.$account['api_token']));

        $this->post($url, ['action' => 'test', 'base_url' => 'https://other.example.test'])
            ->assertSessionHasErrorsIn('authentik', ['api_token']);
        $this->post($url, array_replace($account, ['base_url' => 'not-a-url']))
            ->assertSessionHasErrorsIn('authentik', ['base_url'])
            ->assertSessionMissing('_old_input.api_token');
        Http::assertSentCount(1);
    }

    public function test_discourse_key_and_glpi_tokens_are_checked_without_saving_and_the_glpi_session_is_closed(): void
    {
        config(['auth.backend_admin.enabled' => true,
            'services.glpi.base_url' => 'https://glpi.example.test/glpi',
            'services.glpi.user_token' => 'a-glpi-user-secret',
            'services.glpi.app_token' => 'a-glpi-app-secret']);
        $this->signInAsAdmin();
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/session/current.json' => Http::response(['current_user' => ['username' => 'forumadmin']]),
            'https://glpi.example.test/glpi/apirest.php/initSession' => Http::response(['session_token' => 'glpi-demo-session']),
            'https://glpi.example.test/glpi/apirest.php/killSession' => Http::response(['session_killed' => true]),
        ]);

        $this->post('/admin/connections/discourse', [
            'action' => 'test',
            'base_url' => 'https://forum.example.test/',
            'api_key' => 'a-discourse-secret',
            'api_username' => 'forumadmin',
        ])->assertSessionHas('connection_feedback.success', true);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://forum.example.test/session/current.json'
            && $request->hasHeader('Api-Key', 'a-discourse-secret') && $request->hasHeader('Api-Username', 'forumadmin'));

        $this->post('/admin/connections/glpi', [
            'action' => 'test',
        ])->assertSessionHas('connection_feedback.success', true);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/initSession')
            && $request->hasHeader('Authorization', 'user_token a-glpi-user-secret')
            && $request->hasHeader('App-Token', 'a-glpi-app-secret'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/killSession')
            && $request->hasHeader('Session-Token', 'glpi-demo-session')
            && $request->hasHeader('App-Token', 'a-glpi-app-secret')
            && ! $request->hasHeader('Authorization'));
        $this->assertDatabaseCount('service_connections', 0);
    }

    public function test_production_glpi_allows_only_the_configured_internal_http_url(): void
    {
        config(['auth.backend_admin.enabled'=>true, 'services.glpi.base_url'=>'http://glpi_web']);
        $this->signInAsAdmin();
        $this->app->detectEnvironment(fn () => 'production');
        Http::preventStrayRequests();
        Http::fake([
            'http://glpi_web/apirest.php/initSession'=>Http::response(['session_token'=>'session-glpi']),
            'http://glpi_web/apirest.php/killSession'=>Http::response(['session_killed'=>true]),
        ]);
        $credentials = ['user_token'=>'user-glpi','app_token'=>'app-glpi'];
        $this->assertTrue(ServiceConnection::validBaseUrl('http://glpi_web','glpi'));
        $this->assertNull(app(\App\Services\ServiceConnectionCheck::class)->run('glpi','http://glpi_web',$credentials));
        $this->assertFalse(ServiceConnection::validBaseUrl('http://other-service','glpi'));
        $this->assertNotNull(app(\App\Services\ServiceConnectionCheck::class)->run('glpi','http://other-service',$credentials));
        $this->assertFalse(ServiceConnection::validBaseUrl('http://glpi_web','discourse'));
        Http::assertSentCount(2);
    }

    public function test_glpi_create_preserves_returned_id_even_if_session_cleanup_fails(): void
    {
        config(['services.glpi.base_url'=>'http://glpi_web','services.glpi.user_token'=>'user-glpi']);
        Http::preventStrayRequests();
        Http::fake([
            '*/initSession'=>Http::response(['session_token'=>'session-glpi']),
            '*/Ticket'=>Http::response(['id'=>101],201),
            '*/killSession'=>Http::response([],500),
        ]);
        $this->assertSame(101,\App\Services\GlpiClient::configured()->createItem('Ticket',['name'=>'Test']));
        Http::assertSentCount(3);
    }

    public function test_glpi_client_reads_items_using_env_credentials_and_closes_sessions_on_errors(): void
    {
        config(['services.glpi.base_url'=>'http://glpi_web','services.glpi.user_token'=>'user-glpi','services.glpi.app_token'=>'app-glpi']);
        ServiceConnection::create(['service'=>'glpi','base_url'=>'https://old.example.test','credentials'=>['user_token'=>'old-user','app_token'=>'old-app']]);
        Http::preventStrayRequests();
        Http::fake([
            'http://glpi_web/apirest.php/initSession'=>Http::response(['session_token'=>'session-glpi']),
            'http://glpi_web/apirest.php/Ticket/12'=>Http::response(['id'=>12,'name'=>'Test']),
            'http://glpi_web/apirest.php/Ticket/13'=>Http::response(['ERROR_UNKNOWN','private-upstream-detail'],403),
            'http://glpi_web/apirest.php/killSession'=>Http::response(['session_killed'=>true]),
        ]);
        $client = \App\Services\GlpiClient::configured();
        $this->assertSame(12,$client->getItem('Ticket',12)['id']);
        try {
            $client->getItem('Ticket',13);
            $this->fail('Expected sanitized GLPI API exception.');
        } catch (\App\Services\GlpiApiException $error) {
            $this->assertStringContainsString('403',$error->getMessage());
            $this->assertStringNotContainsString('private-upstream-detail',$error->getMessage());
        }
        Http::assertSent(fn (Request $request)=>str_ends_with($request->url(),'/Ticket/12')
            && $request->hasHeader('Session-Token','session-glpi') && $request->hasHeader('App-Token','app-glpi') && ! $request->hasHeader('Authorization'));
        $this->assertCount(2,Http::recorded(fn (Request $request)=>str_ends_with($request->url(),'/killSession')));
        Http::assertSentCount(6);
    }

    public function test_authentik_forbidden_keeps_the_url_and_shows_the_token_configuration_link(): void
    {
        config(['auth.backend_admin.enabled' => true]);
        $this->signInAsAdmin();
        Http::preventStrayRequests();
        Http::fake([
            'http://host.docker.internal:19000/api/v3/core/users/me/' => Http::response([], 403),
        ]);

        $this->post('/admin/connections/authentik', [
            'action' => 'test',
            'base_url' => 'http://host.docker.internal:19000',
            'api_token' => 'secret-authentik-token',
        ])->assertRedirect('/admin')
            ->assertSessionHas('connection_feedback.success', false)
            ->assertSessionHas('connection_feedback.base_url', 'http://host.docker.internal:19000')
            ->assertSessionMissing('_old_input.api_token');

        $this->get('/admin')->assertOk()
            ->assertSee('Authentik trả HTTP 403')
            ->assertSee('value="http://host.docker.internal:19000"', false)
            ->assertSee('href="http://localhost:19000/if/admin/#/core/tokens"', false)
            ->assertDontSee('secret-authentik-token');
        $this->assertDatabaseCount('service_connections', 0);
    }

    public function test_glpi_error_codes_distinguish_client_ip_and_tokens_without_echoing_upstream_details(): void
    {
        config(['auth.backend_admin.enabled' => true,
            'services.glpi.base_url' => 'https://glpi.example.test',
            'services.glpi.user_token' => 'test-glpi-user-token',
            'services.glpi.app_token' => 'test-glpi-app-token']);
        $this->signInAsAdmin();
        Http::preventStrayRequests();
        Http::fakeSequence('https://glpi.example.test/apirest.php/initSession')
            ->push(['ERROR_NOT_ALLOWED_IP', 'upstream-details-must-stay-private'], 400)
            ->push(['ERROR_WRONG_APP_TOKEN_PARAMETER', 'upstream-details-must-stay-private'], 400)
            ->push(['ERROR_GLPI_LOGIN_USER_TOKEN', 'upstream-details-must-stay-private'], 401)
            ->push(['ERROR_UNKNOWN', 'upstream-details-must-stay-private'], 400);

        $request = [
            'action' => 'test',
        ];

        $this->post('/admin/connections/glpi', $request)->assertRedirect('/admin')
            ->assertSessionHas('connection_feedback.success', false);
        $this->get('/admin')->assertSee('ERROR_NOT_ALLOWED_IP')->assertSee('IP nguồn')
            ->assertDontSee('upstream-details-must-stay-private');

        $this->post('/admin/connections/glpi', $request)->assertRedirect('/admin');
        $this->get('/admin')->assertSee('ERROR_WRONG_APP_TOKEN_PARAMETER')->assertSee('App-Token không khớp');

        $this->post('/admin/connections/glpi', $request)->assertRedirect('/admin');
        $this->get('/admin')->assertSee('ERROR_GLPI_LOGIN_USER_TOKEN')->assertSee('User Token không hợp lệ');

        $this->post('/admin/connections/glpi', $request)->assertRedirect('/admin');
        $this->get('/admin')->assertSee('HTTP 400')->assertDontSee('upstream-details-must-stay-private');

        Http::assertSentCount(4);
    }

    public function test_glpi_env_is_authoritative_and_admin_cannot_override_or_reveal_it(): void
    {
        config(['auth.backend_admin.enabled'=>true, 'services.glpi.base_url'=>'http://glpi_web',
            'services.glpi.public_base_url'=>'', 'services.glpi.user_token'=>'env-user-secret', 'services.glpi.app_token'=>'env-app-secret']);
        $legacy = ServiceConnection::create(['service'=>'glpi','base_url'=>'https://old.example.test',
            'credentials'=>['user_token'=>'legacy-secret','app_token'=>'legacy-app']]);
        $this->signInAsAdmin();
        Http::preventStrayRequests();
        $this->get('/admin')->assertOk()->assertSee('GLPI_BASE_URL')->assertSee('GLPI_PUBLIC_BASE_URL')
            ->assertSee('http://glpi_web')->assertDontSee('env-user-secret')->assertDontSee('env-app-secret')
            ->assertDontSee('https://old.example.test')->assertDontSee('name="clear_app_token"', false);
        $this->post('/admin/connections/glpi', ['action'=>'save'])->assertSessionHasErrorsIn('glpi', ['action']);
        $this->post('/admin/connections/glpi', ['action'=>'test','base_url'=>'https://other.example.test','user_token'=>'other-token'])
            ->assertSessionHasErrorsIn('glpi', ['base_url','user_token']);
        Http::assertNothingSent();
        $this->assertSame('https://old.example.test', $legacy->refresh()->base_url);
        $this->assertSame('env-user-secret', ServiceConnection::settings('glpi')['credentials']['user_token']);
        config(['services.glpi.user_token'=>'', 'services.glpi.app_token'=>'']);
        $this->assertSame(['user_token'=>'','app_token'=>''], ServiceConnection::settings('glpi')['credentials']);
        $this->post('/admin/connections/glpi', ['action'=>'test'])->assertSessionHas('connection_feedback.success', false);
        Http::assertNothingSent();
    }

    public function test_glpi_connection_badge_reflects_last_verified_result_and_invalidates_on_config_change(): void
    {
        config(['auth.backend_admin.enabled'=>true, 'services.glpi.base_url'=>'http://glpi_web',
            'services.glpi.user_token'=>'env-user-secret', 'services.glpi.app_token'=>'env-app-secret']);
        $this->signInAsAdmin();
        Http::preventStrayRequests();
        Http::fake([
            'http://glpi_web/apirest.php/initSession'=>Http::sequence()
                ->push(['session_token'=>'session-glpi'])
                ->push(['ERROR_NOT_ALLOWED_IP','private message'], 400),
            'http://glpi_web/apirest.php/killSession'=>Http::response(['session_killed'=>true]),
        ]);
        $this->get('/admin')->assertOk()->assertSee('data-state="unchecked"', false)->assertSee('Chưa kiểm tra');
        Http::assertNothingSent();
        $this->post('/admin/connections/glpi', ['action'=>'test'])->assertSessionHas('connection_feedback.success', true);
        $this->get('/admin')->assertSee('data-state="connected"', false)->assertSee('Kết nối thành công')->assertSee('Kiểm tra lần cuối');
        $this->get('/admin')->assertSee('data-state="connected"', false)->assertDontSee('env-user-secret')->assertDontSee('env-app-secret');
        $this->post('/admin/connections/glpi', ['action'=>'test'])->assertSessionHas('connection_feedback.success', false);
        $this->get('/admin')->assertSee('data-state="failed"', false)->assertSee('Kết nối lỗi')->assertSee('ERROR_NOT_ALLOWED_IP')->assertDontSee('private message');
        config(['services.glpi.app_token'=>'changed-app-secret']);
        $this->get('/admin')->assertSee('data-state="unchecked"', false)->assertDontSee('changed-app-secret');
        config(['services.glpi.app_token'=>'env-app-secret']);
        $this->travel(16)->minutes();
        $this->get('/admin')->assertSee('data-state="unchecked"', false);
        config(['services.glpi.user_token'=>'']);
        $this->get('/admin')->assertSee('data-state="missing"', false)->assertSee('Backend chưa nhận: GLPI_USER_TOKEN');
        Http::assertSentCount(3);
    }

    public function test_policy_default_preserves_previous_admin_choices_and_can_be_saved_or_cleared(): void
    {
        config(['auth.backend_admin.enabled' => true]);
        $this->signInAsAdmin();
        $forum = 'https://forum.alnataplus.com';
        $policy = $forum.'/c/chinh-sach/45';
        $connection = ServiceConnection::create([
            'service' => 'discourse_miniapp',
            'base_url' => $forum,
            'credentials' => ['secret' => '', 'category_version' => 1, 'categories' => ['law' => '/c/custom/7']],
        ]);

        $this->get('/admin')->assertOk()->assertSee('name="categories[privacy]"', false)
            ->assertSee('value="'.$policy.'"', false)->assertSee($forum.'/c/custom/7')
            ->assertDontSee($forum.'/c/bao-cao-van-hanh/4');
        $this->post('/admin/discourse-miniapp', [
            'discourse_url' => $forum, 'categories' => ['privacy' => $policy],
        ])->assertSessionHas('discourse_saved');
        $this->assertSame(['law' => '/c/custom/7', 'privacy' => '/c/chinh-sach/45', 'management' => '/c/ban-qu-n-tr/5'], $connection->refresh()->credentials['categories']);

        $this->post('/admin/discourse-miniapp', [
            'discourse_url' => $forum, 'categories' => ['privacy' => ''],
        ])->assertSessionHas('discourse_saved');
        $this->get('/admin')->assertOk()->assertDontSee($policy)->assertSee($forum.'/c/custom/7');
    }

    public function test_admin_saves_category_links_and_banner_topics_for_miniapp_launch(): void
    {
        config([
            'auth.backend_admin.enabled' => true,
            'bridge.discourse.require_authentik' => false,
        ]);
        $linkForm = [
            'discourse_url' => 'https://forum.example.test',
            'discourse_secret' => 'disc-connect-test-secret',
            'categories' => ['management' => 'https://forum.example.test/c/cong-dong/ban-quan-tri/42/l/latest?page=2'],
            'topics' => ['banner-pool' => '77'],
        ];
        $this->post('/admin/discourse-miniapp', $linkForm)->assertRedirect('/admin/login');
        $this->signInAsAdmin();
        $this->from('/admin')->post('/admin/discourse-miniapp', array_replace($linkForm, [
            'categories' => ['management' => 'https://unexpected.example.test/c/ban-quan-tri/42', 'law' => '/t/phap-luat/43'],
        ]))->assertSessionHasErrorsIn('discourse_miniapp', ['categories.management', 'categories.law'])
            ->assertSessionMissing('_old_input.discourse_secret');

        $this->post('/admin/discourse-miniapp', $linkForm)->assertRedirect('/admin');
        $this->post('/admin/discourse-miniapp', [
            'discourse_url' => $linkForm['discourse_url'],
            'categories' => $linkForm['categories'],
            'topics' => ['banner-pool' => 'https://forum.example.test/t/ho-boi/77/9'],
        ])->assertSessionHas('discourse_saved');
        $this->assertStringNotContainsString($linkForm['discourse_secret'],
            DB::table('service_connections')->where('service', 'discourse_miniapp')->value('credentials'));
        $this->get('/admin')->assertOk()->assertSee('categories[management]')->assertSee('topics[banner-pool]')
            ->assertSee('value="https://forum.example.test/c/cong-dong/ban-quan-tri/42"', false)
            ->assertSee('value="77"', false)->assertDontSee($linkForm['discourse_secret']);

        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/session/sso' => Http::response('', 302),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'test-resident', 'name' => 'Cư dân']),
        ]);
        $endpoint = '/api/v1/auth/zalo/miniapp/discourse';
        $request = ['access_token' => 'miniapp-test-token', 'return_path' => '/categories'];
        $this->postJson($endpoint, $request + ['topic_key' => 'unknown'])->assertUnprocessable();
        $launchUrl = $this->postJson($endpoint, $request + ['topic_key' => 'management'])->assertCreated()->json('launch_url');
        $this->post('/auth/discourse/miniapp', ['ticket' => parse_url($launchUrl, PHP_URL_FRAGMENT)])
            ->assertRedirect('https://forum.example.test/session/sso?return_path=%2Fc%2Fcong-dong%2Fban-quan-tri%2F42%2Fl%2Flatest');

        $launchUrl = $this->postJson($endpoint, $request + ['topic_key' => 'banner-pool'])->assertCreated()->json('launch_url');
        $this->post('/auth/discourse/miniapp', ['ticket' => parse_url($launchUrl, PHP_URL_FRAGMENT)])
            ->assertRedirect('https://forum.example.test/session/sso?return_path=%2Ft%2F77');
    }

    public function test_admin_lists_category_links_from_the_saved_discourse_api_for_manual_mapping(): void
    {
        config([
            'auth.backend_admin.enabled' => true,
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'bridge.discourse.secret' => 'existing-connect-secret',
        ]);
        ServiceConnection::create([
            'service' => 'discourse',
            'base_url' => 'http://discourse:3000',
            'credentials' => ['api_key' => 'saved-discourse-api-key', 'api_username' => 'forumadmin'],
        ]);
        Http::preventStrayRequests();
        Http::fake(['http://discourse:3000/site.json' => Http::response(['categories' => [
            [
                'id' => 42, 'name' => 'Ban Quản trị', 'slug' => 'ban-quan-tri', 'parent_category_id' => 5,
                'read_restricted' => true, 'topic_url' => '/t/private-topic/99',
            ],
            ['id' => 5, 'name' => 'Cộng đồng', 'slug' => 'cong-dong'],
            ['id' => 10, 'name' => 'Pháp luật', 'slug' => 'phap-luat'],
            ['id' => 33, 'name' => 'Invalid parent', 'slug' => 'test', 'parent_category_id' => 33],
        ]])]);
        $endpoint = '/admin/discourse-categories';
        $this->get($endpoint)->assertRedirect('/admin/login');
        $this->signInAsAdmin();
        $this->get('/admin')->assertOk()->assertSee($endpoint.'#discourse-category-directory');
        Http::assertNothingSent();

        $link = 'https://forum.example.test/c/cong-dong/ban-quan-tri/42';
        $this->get($endpoint)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Cộng đồng / Ban Quản trị')->assertSee('Giới hạn quyền xem')
            ->assertSee($link)->assertSee('https://forum.example.test/c/phap-luat/10')
            ->assertDontSee('Invalid parent')->assertDontSee('/t/private-topic/99')->assertDontSee('saved-discourse-api-key');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://discourse:3000/site.json'
            && $request->hasHeader('Api-Key', 'saved-discourse-api-key') && $request->hasHeader('Api-Username', 'forumadmin'));
        $this->assertDatabaseMissing('service_connections', ['service' => 'discourse_miniapp']);

        $this->post('/admin/discourse-miniapp', [
            'discourse_url' => 'https://forum.example.test',
            'categories' => ['management' => $link],
        ])->assertSessionHas('discourse_saved');
        $this->get('/admin')->assertOk()->assertSee('name="categories[management]"', false)
            ->assertSee('value="'.$link.'"', false);
    }

    public function test_category_directory_displays_api_errors_without_upstream_details(): void
    {
        config([
            'auth.backend_admin.enabled' => true,
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'services.discourse.base_url' => 'https://forum.example.test',
            'services.discourse.api_key' => 'test-api-key',
            'services.discourse.api_username' => 'forumadmin',
        ]);
        $this->signInAsAdmin();
        Http::preventStrayRequests();
        Http::fake(['https://forum.example.test/site.json' => Http::response(['error' => 'Internal upstream details'], 403)]);

        $this->get('/admin/discourse-categories')->assertOk()
            ->assertSee('Discourse trả HTTP 403')->assertDontSee('Internal upstream details')->assertDontSee('test-api-key');
    }

    public function test_provider_can_be_saved_disabled_and_laravel_uses_it_after_activation(): void
    {
        config(['auth.backend_admin.enabled' => true]);
        $this->signInAsAdmin();

        $opensslConfig = tempnam(sys_get_temp_dir(), 'oidc-settings-');
        try {
            file_put_contents($opensslConfig, "[req]\ndistinguished_name=dn\n[dn]\n");
            $options = ['config' => $opensslConfig, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
            $key = openssl_pkey_new($options);
            $this->assertNotFalse($key);
            $publicKey = openssl_pkey_get_details($key)['key'];
        } finally {
            unlink($opensslConfig);
        }

        $provider = [
            'oidc_url' => 'https://authentik.example.test',
            'oidc_enabled' => '0',
            'oidc_slug' => 'zalo-web',
            'oidc_client_id' => 'zalo-bridge-test',
            'oidc_client_secret' => 'oidc-test-client-secret',
            'oidc_signing_key' => $publicKey,
        ];
        $this->from('/admin')->post('/admin/authentik-provider', array_replace($provider, [
            'oidc_signing_key' => 'invalid-pem',
        ]))->assertSessionHasErrorsIn('authentik_provider', ['oidc_signing_key'])
            ->assertSessionMissing('_old_input.oidc_client_secret')
            ->assertSessionMissing('_old_input.oidc_signing_key');

        $this->post('/admin/authentik-provider', $provider)->assertSessionHas('authentik_saved');
        $this->assertFalse((new \App\Services\AuthentikWebLogin)->enabled());
        $this->get('/admin')->assertOk()->assertSee($provider['oidc_client_id'])->assertDontSee($provider['oidc_client_secret']);
        $this->assertStringNotContainsString($provider['oidc_client_secret'],
            DB::table('service_connections')->where('service', 'authentik_provider')->value('credentials'));

        unset($provider['oidc_client_secret'], $provider['oidc_signing_key']);
        $this->post('/admin/authentik-provider', array_replace($provider, ['oidc_enabled' => '1']))
            ->assertSessionHas('authentik_saved');
        $location = $this->get('/auth/zalo/redirect')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://authentik.example.test/application/o/authorize/?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($provider['oidc_client_id'], $query['client_id']);
        $this->assertSame('S256', $query['code_challenge_method']);
    }

    public function test_admin_saves_glpi_saml_launch_url_independently_of_glpi_api_credentials(): void
    {
        config(['auth.backend_admin.enabled' => true, 'services.glpi.sso_url' => 'https://glpi.example.test']);
        $endpoint = '/admin/glpi-miniapp';
        $url = 'https://glpi.example.test/sso/start?id=3';
        $this->post($endpoint, ['glpi_sso_url' => $url])->assertRedirect('/admin/login');
        $this->signInAsAdmin();
        $this->from('/admin')->post($endpoint, ['glpi_sso_url' => 'https://user:pass@glpi.example.test/sso'])
            ->assertSessionHasErrorsIn('glpi_miniapp', 'glpi_sso_url');
        $this->post($endpoint, ['glpi_sso_url' => $url])->assertSessionHas('glpi_sso_saved');
        $this->get('/admin')->assertSee($url)->assertSee('GLPI cho Mini App');
        $this->assertSame($url, \App\Services\GlpiMiniAppSettings::ssoUrl());
        $this->assertDatabaseMissing('service_connections', ['service' => 'glpi']);
    }

    private function signInAsAdmin(): void
    {
        $admin = new BackendAdmin;
        $admin->forceFill(['id' => 1, 'email' => 'admin@zalo-bridge.test', 'password' => 'admin-password-for-tests'])->save();
        $this->actingAs($admin, 'backend_admin');
    }
}
