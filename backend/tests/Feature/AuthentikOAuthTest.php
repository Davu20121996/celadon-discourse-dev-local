<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\DiscourseConnectPayload;
use App\Support\Pkce;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthentikOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://authentik.example.test/source/oauth/callback/zalo-bridge/';

    public function test_forum_button_provisions_once_and_returns_zalo_profile_without_interactive_authentik(): void
    {
        $this->configureSource();
        $forum = 'https://forum.example.test';
        $callback = $forum.'/auth/oauth2_basic/callback';
        $secret = str_repeat('f', 40);
        $avatar = 'https://s120-ava-talk.zadn.vn/test.jpg';
        $base = 'https://authentik.example.test';
        config([
            'bridge.discourse.require_authentik' => true,
            'services.discourse.base_url' => $forum,
            'services.discourse.api_username' => 'system',
            'services.discourse.api_key' => 'test-key',
            'services.discourse.zalo_client_secret' => $secret,
            'services.discourse.interactions_api_key' => 'test-interactions',
            'services.authentik.base_url' => $base,
            'services.authentik.provision_users' => true,
            'services.authentik.provision_token' => 'test-provision',
            'services.authentik.web.enabled' => false,
        ]);
        $accounts = $users = [];
        $round = 0;
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'web-token']),
            'https://graph.zalo.me/v2.0/me*' => function (Request $request) use ($avatar, &$round) {
                if ($request['fields'] === 'id') {
                    return Http::response(['id' => 'resident-1']);
                }
                if ($round === 2) {
                    $avatar = 'https://s120-ava-talk.zadn.vn/missing.jpg';
                }
                $this->assertSame('id,name,picture', $request['fields']);
                return Http::response(['id' => 'resident-1', 'name' => 'Minh An', 'picture' => ['data' => ['url' => $avatar]]]);
            },
            $base.'/api/v3/core/users/*' => function (Request $request) use (&$accounts) {
                if ($request->method() === 'GET') {
                    return Http::response(['results' => $accounts]);
                }
                $accounts[] = $request->data() + ['pk' => 9, 'is_active' => true];

                return Http::response($accounts[0], 201);
            },
            $forum.'/u/by-external/*' => Http::response([], 404),
            $forum.'/admin/users/list/all.json*' => function () use (&$users) {
                return Http::response($users);
            },
            $forum.'/users.json' => function (Request $request) use (&$users, &$round) {
                $users[] = ['id' => ($round === 3 ? 43 : 42), 'username' => $request['username'], 'email' => $request['email'],
                    'name' => $request['name'], 'admin' => false, 'moderator' => false, 'active' => true];

                return Http::response(['user_id' => $users[0]['id'], 'success' => true]);
            },
            $forum.'/admin/users/42.json' => function () use (&$users) {
                return empty($users) ? Http::response([], 404) : Http::response($users[0]);
            },
            $forum.'/admin/users/43.json' => function () use (&$users) {
                return Http::response($users[0]);
            },
            $forum.'/groups/visitor.json' => Http::response([], 404),
            $forum.'/u/*/preferences/username.json' => function (Request $request) use (&$users, &$round) {
                $this->assertNotSame(2, $round);
                if ($round === 3 && $request['new_username'] === 'minh_an') {
                    return Http::response([], 422);
                }
                $users[0]['username'] = $request['new_username'];
                return Http::response(['success' => true]);
            },
            $forum.'/u/*.json' => function (Request $request) {
                if ($request->method() === 'PUT' && ($request->data()['name'] ?? null) === 'Minh An') {
                    return Http::response([], 403);
                }
            },
            'https://s120-ava-talk.zadn.vn/missing.jpg' => Http::response('', 404),
            $avatar => fn () => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')),
            $forum.'/uploads.json' => Http::response(['id' => 77]),
            $forum.'/u/*/preferences/avatar/pick.json' => Http::response(['success' => true]),
        ]);

        $params = ['client_id' => 'discourse-zalo', 'redirect_uri' => $callback,
            'response_type' => 'code', 'state' => 'browser-state'];
        $start = '/auth/discourse/zalo?';
        $this->get('/auth/discourse/zalo')->assertRedirect($forum.'/login')->assertSessionMissing('bridge.forum_oauth');
        $this->get($start.'client_id=discourse-zalo')->assertBadRequest();
        $this->get($start.http_build_query(['redirect_uri' => 'https://other.example.test/'] + $params))->assertBadRequest();
        foreach ([1, 2, 3, 4] as $round) {
            if ($round === 2) {
                $users[0]['name'] = 'Previous display name';
                $users[0]['username'] = 'custom_resident';
                $oldKey = 'base64:'.base64_encode(random_bytes(32));
                config(['app.previous_keys' => [$oldKey]]);
                $users[0]['email'] = 'miniapp-'.substr(hash_hmac('sha256', 'discourse:'.User::sole()->bridge_subject, $oldKey), 0, 48).'@zalo.invalid';
            }
            if ($round === 4) {
                $accounts[0]['is_active'] = false;
            }
            if ($round === 3) {
                $users = []; // Account 42 was deleted on Discourse.
            }
            $url = $this->get($start.http_build_query($params))->assertRedirect()->headers->get('Location');
            $this->assertSame('oauth.zaloapp.com', parse_url($url, PHP_URL_HOST));
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $url = $this->get('/auth/zalo/callback?'.http_build_query(['code' => 'code', 'state' => $query['state']]))
                ->assertRedirect()->headers->get('Location');
            $this->assertStringStartsWith($callback.'?', $url);
            parse_str(parse_url($url, PHP_URL_QUERY), $out);
            $this->assertSame('browser-state', $out['state']);
            $this->assertCount(1, $accounts);
            $this->assertCount(1, $users);
            if ($round === 4) {
                $this->assertSame('access_denied', $out['error']);
                $this->assertArrayNotHasKey('code', $out);
                break;
            }
            $this->assertSame($round === 3 ? '43' : '42', \App\Models\ServiceAccountLink::forAccount('discourse', $forum)->sole()->remote_id);
            $body = ['client_id' => 'discourse-zalo', 'client_secret' => $secret, 'grant_type' => 'authorization_code',
                'code' => $out['code'], 'redirect_uri' => $callback];
            $endpoint = '/api/v1/discourse/zalo/token';
            $this->post($endpoint, ['client_secret' => 'wrong'] + $body)->assertUnauthorized();
            $token = $this->post($endpoint, $body)->assertOk()->json('access_token');
            $this->post($endpoint, $body)->assertBadRequest();
            $expectedUsername = match ($round) {
                1 => 'minh_an',
                2 => 'custom_resident',
                3 => 'minh_an_'.substr(hash('sha256', User::sole()->bridge_subject), 0, 6),
            };
            $this->assertSame($expectedUsername, \App\Models\ServiceAccountLink::forAccount('discourse', $forum)->sole()->remote_username);
            $this->getJson('/api/v1/discourse/zalo/userinfo', ['Authorization' => 'Bearer '.$token])
                ->assertJsonPath('username', $expectedUsername)
                ->assertOk()->assertJsonPath('id', User::sole()->bridge_subject)
                ->assertJsonPath('email', $users[0]['email'])->assertJsonPath('name', 'Minh An')
                ->assertJsonPath('avatar_url', $round === 2 ? null : $avatar)->assertJsonMissingPath('admin');
            if ($round === 1) {
                config(['bridge.discourse.provision_via_api' => true,
                    'services.zalo.miniapp_app_id' => 'zalo-test', 'services.zalo.miniapp_app_secret' => 'test-secret']);
                $open = fn () => $this->postJson('/api/v1/auth/zalo/miniapp/session', [
                    'access_token' => 'miniapp-test-token', 'include_forum_profile' => true,
                    'request_sync_notice' => true, 'reconcile_authentik' => true,
                ])->assertOk()->assertJsonPath('verified', true);
                $users[0]['moderator'] = true;
                $open()->assertJsonPath('forum_profile', null);
                $this->assertDatabaseCount('discourse_user_contacts', 0);
                $users[0]['moderator'] = false;
                $users[0]['single_sign_on_record'] = ['external_id' => 'different-owner'];
                $open()->assertJsonPath('forum_profile', null);
                $this->assertDatabaseCount('discourse_user_contacts', 0);
                unset($users[0]['single_sign_on_record']);
                $reads = fn () => Http::recorded(fn (Request $r) => $r->url() === $forum.'/admin/users/42.json')->count();
                $before = $reads();
                foreach ([1, 2, 3] as $visit) {
                    $open()->assertJsonPath('forum_profile.display_name', $users[0]['username'])
                        ->assertJsonPath('forum_profile.phone_shared', false)->assertJsonPath('forum_profile.avatar', null);
                }
                $this->assertSame($before + 1, $reads());
                $identity = User::sole()->externalIdentities()->where('app_scope', config('bridge.zalo.miniapp_app_scope'))->sole();
                $this->assertNull($identity->forum_profile_synced_at);
                $this->assertDatabaseCount('discourse_user_contacts', 1);
                $this->assertDatabaseHas('discourse_user_contacts', ['zalo_identity_id' => $identity->id, 'discourse_user_id' => '42']);
                $this->assertDatabaseCount('forum_account_requests', 0);
            } elseif ($round === 3) {
                $open()->assertJsonPath('forum_profile.display_name', $users[0]['username']);
                $this->assertDatabaseHas('discourse_user_contacts', ['discourse_user_id' => '42', 'zalo_identity_id' => null]);
                $this->assertDatabaseHas('discourse_user_contacts', ['discourse_user_id' => '43', 'zalo_identity_id' => $identity->id]);
            }
            $this->travel(121)->seconds();
            $this->getJson('/api/v1/discourse/zalo/userinfo', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        }
        $this->assertGuest();
    }

    public function test_direct_discourse_login_uses_the_same_zalo_identity_as_the_miniapp(): void
    {
        $pem = $this->configureSource();
        $baseUrl = 'https://authentik.example.test';
        $forumCallback = 'https://forum.example.test/session/sso_login';
        $forumSecret = str_repeat('f', 40);
        $publicKey = openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'];
        config([
            'bridge.discourse.secret' => $forumSecret,
            'bridge.discourse.callback' => $forumCallback,
            'bridge.discourse.require_authentik' => true,
            'bridge.discourse.use_miniapp_zalo_session' => true,
            'services.discourse.base_url' => 'https://forum.example.test',
            'services.discourse.api_key' => 'test-forum-key',
            'services.discourse.api_username' => 'system',
            'services.authentik.base_url' => $baseUrl,
            'services.authentik.provision_users' => true,
            'services.authentik.provision_token' => 'test-provision-token',
            'services.authentik.web.enabled' => true,
            'services.authentik.web.slug' => 'zalo-web',
            'services.authentik.web.client_id' => 'bridge-web',
            'services.authentik.web.client_secret' => 'bridge-web-test-secret',
            'services.authentik.web.signing_key' => base64_encode($publicKey),
        ]);
        $jwt = Configuration::forAsymmetricSigner(new Sha256, InMemory::plainText($pem), InMemory::plainText($publicKey));
        $provisioned = [];
        $oidc = [];
        $sourceProfile = [];
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/session/sso' => Http::response('', 302),
            'https://forum.example.test/u/by-external/*' => Http::response(['user' => ['id' => 42, 'username' => 'zalo-resident']]),
            'https://forum.example.test/groups/visitor.json' => Http::response([], 404),
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'test-zalo-token']),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'zalo-test-subject', 'name' => 'Test User']),
            $baseUrl.'/api/v3/core/users/*' => function (Request $request) use (&$provisioned) {
                if ($request->method() === 'GET') {
                    return Http::response(['results' => array_values($provisioned)]);
                }

                $provisioned[$request['username']] = $request->data() + ['is_active' => true];

                return Http::response(['pk' => 9, 'is_active' => true], 201);
            },
            $baseUrl.'/application/o/token/' => function () use ($baseUrl, $jwt, &$oidc, &$sourceProfile, &$provisioned) {
                $account = $provisioned[$sourceProfile['preferred_username']];
                $token = $jwt->builder()->issuedBy($baseUrl.'/application/o/zalo-web/')->permittedFor('bridge-web')
                    ->relatedTo('authentik-user')->issuedAt(now()->subSecond()->toDateTimeImmutable())
                    ->expiresAt(now()->addMinute()->toDateTimeImmutable())->withClaim('nonce', $oidc['nonce'])
                    ->withClaim('zalo_bridge_sub', $account['attributes']['zalo_bridge_sub'])
                    ->getToken($jwt->signer(), $jwt->signingKey());

                return Http::response(['id_token' => $token->toString()]);
            },
        ]);
        $discourseRequest = fn (string $nonce) => '/auth/discourse?'.http_build_query(DiscourseConnectPayload::sign([
            'nonce' => $nonce, 'return_sso_url' => $forumCallback,
        ], $forumSecret));

        $this->postJson('/api/v1/auth/zalo/miniapp', ['access_token' => 'miniapp-test-token', 'forum_profile' => true])
            ->assertOk()->assertJsonPath('data.authentik_synced', true);
        $launch = $this->postJson('/api/v1/auth/zalo/miniapp/discourse', [
            'access_token' => 'miniapp-test-token', 'return_path' => '/t/42',
        ])->assertCreated()->json('launch_url');
        $this->post('/auth/discourse/miniapp', ['ticket' => parse_url($launch, PHP_URL_FRAGMENT)])
            ->assertRedirect('https://forum.example.test/session/sso?return_path=%2Ft%2F42');
        $miniAppLogin = $this->get($discourseRequest('miniapp-nonce'))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($forumCallback.'?', $miniAppLogin);
        $this->post('/logout')->assertRedirect('/');

        $webLogin = $this->get($discourseRequest('web-nonce'))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($baseUrl.'/application/o/authorize/?', $webLogin);
        parse_str(parse_url($webLogin, PHP_URL_QUERY), $oidc);
        $this->assertArrayNotHasKey('prompt', $oidc);

        $verifier = Pkce::verifier();
        $query = [
            'client_id' => 'authentik', 'redirect_uri' => self::CALLBACK, 'response_type' => 'code',
            'state' => 'authentik-state', 'scope' => 'profile', 'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
        ];

        $this->get('/oauth/authorize?'.http_build_query(array_replace($query, ['redirect_uri' => 'https://other.example.test/'])))
            ->assertBadRequest();
        $start = $this->get('/oauth/authorize?'.http_build_query($query))->assertRedirect();
        $zaloUrl = $start->headers->get('Location');
        $this->assertSame('oauth.zaloapp.com', parse_url($zaloUrl, PHP_URL_HOST));
        parse_str(parse_url($zaloUrl, PHP_URL_QUERY), $zaloQuery);

        $login = $this->get('/auth/zalo/callback?'.http_build_query(['code' => 'test-code', 'state' => $zaloQuery['state']]))
            ->assertRedirect();
        Http::assertSent(function (Request $request) use ($zaloQuery): bool {
            if ($request->url() !== 'https://oauth.zaloapp.com/v4/access_token') {
                return false;
            }

            $verifier = $request['code_verifier'];
            $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{43}\z/', $verifier);
            $this->assertSame($zaloQuery['code_challenge'], Pkce::challenge($verifier));

            return true;
        });

        $finish = $this->get($login->headers->get('Location'))->assertRedirect();
        $callback = $finish->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK.'?', $callback);
        parse_str(parse_url($callback, PHP_URL_QUERY), $callbackQuery);
        $this->assertSame('authentik-state', $callbackQuery['state']);

        $body = [
            'grant_type' => 'authorization_code', 'client_id' => 'authentik',
            'client_secret' => str_repeat('s', 48), 'code' => $callbackQuery['code'],
            'redirect_uri' => self::CALLBACK, 'code_verifier' => $verifier,
        ];
        $this->post('/oauth/token', array_replace($body, ['code_verifier' => Pkce::verifier()]))->assertStatus(400);
        $token = $this->post('/oauth/token', $body)->assertOk()->assertJsonMissingPath('refresh_token')->json('access_token');
        $this->post('/oauth/token', $body)->assertBadRequest();
        $this->get('/oauth/userinfo')->assertUnauthorized();
        $sourceProfile = $this->get('/oauth/userinfo', ['Authorization' => 'Bearer '.$token])->assertOk()->assertExactJson([
            'sub' => User::sole()->bridge_subject,
            'name' => 'Test User',
            'preferred_username' => 'zalo-'.User::sole()->bridge_subject,
        ])->json();

        $this->get('/auth/authentik/callback?'.http_build_query(['code' => 'oidc-code', 'state' => $oidc['state']]))
            ->assertRedirect('/auth/discourse');
        $webCallback = $this->get('/auth/discourse')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($forumCallback.'?', $webCallback);
        foreach (['miniapp-nonce' => $miniAppLogin, 'web-nonce' => $webCallback] as $nonce => $url) {
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            parse_str(base64_decode($query['sso'], true), $payload);
            $this->assertSame($nonce, $payload['nonce']);
            $this->assertSame($sourceProfile['sub'], $payload['external_id']);
        }
        $this->assertSame([$sourceProfile['preferred_username']], array_keys($provisioned));
        $this->assertDatabaseCount('users', 1);
    }

    public function test_oauth_endpoints_refuse_mock_mode(): void
    {
        config(['bridge.mock_mode' => true]);
        $this->get('/oauth/authorize')->assertNotFound();
        $this->post('/oauth/token')->assertNotFound();
        $this->get('/oauth/userinfo')->assertNotFound();
    }

    public function test_native_discourse_oidc_can_reuse_the_verified_miniapp_session_at_the_zalo_source(): void
    {
        $this->configureSource();
        config([
            'bridge.discourse.use_native_oidc' => true,
            'services.discourse.base_url' => 'https://forum.example.test',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/auth/oidc' => Http::response(),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'zalo-test-subject', 'name' => 'Test User']),
        ]);
        $launch = $this->postJson('/api/v1/auth/zalo/miniapp/discourse', [
            'access_token' => 'miniapp-test-token', 'return_path' => '/t/79',
        ])->assertCreated()->json('launch_url');
        $this->post('/auth/discourse/miniapp', ['ticket' => parse_url($launch, PHP_URL_FRAGMENT)])
            ->assertRedirect('https://forum.example.test/auth/oidc?origin=https%3A%2F%2Fforum.example.test%2Ft%2F79');

        $source = $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => 'authentik', 'redirect_uri' => self::CALLBACK, 'response_type' => 'code',
            'state' => 'native-oidc-state', 'scope' => 'profile', 'code_challenge' => Pkce::challenge(Pkce::verifier()),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK.'?', $source);
        $this->assertAuthenticatedAs(User::sole());
    }

    public function test_authentik_callbacks_keep_independent_states_in_the_same_browser_session(): void
    {
        config([
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_users' => false,
            'services.authentik.web.enabled' => true,
            'services.authentik.web.client_id' => 'bridge-web',
            'services.authentik.web.client_secret' => 'bridge-web-test-secret',
            'services.authentik.web.signing_key' => base64_encode('unused-public-key'),
        ]);
        Http::preventStrayRequests();

        $callback = '/auth/authentik/callback?error=access_denied&state=';
        $this->get($callback.Pkce::token())->assertRedirect('/login')
            ->assertSessionHas('error', fn ($message) => str_contains($message, '(session_missing)'));

        $states = [];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $location = $this->get('/auth/zalo/redirect')->assertRedirect()->headers->get('Location');
            parse_str(parse_url($location, PHP_URL_QUERY), $query);
            $states[] = $query['state'];
        }
        $this->get($callback.Pkce::token())->assertRedirect('/login')
            ->assertSessionHas('error', fn ($message) => str_contains($message, '(state_mismatch)'));
        $this->get($callback.$states[0])->assertRedirect('/login')
            ->assertSessionHas('error', fn ($message) => str_contains($message, '(authorization_denied)'));
        $this->get($callback.$states[0])->assertRedirect('/login')
            ->assertSessionHas('error', fn ($message) => str_contains($message, '(state_mismatch)'));
        $this->get($callback.$states[1])->assertRedirect('/login')
            ->assertSessionHas('error', fn ($message) => str_contains($message, '(authorization_denied)'));
    }

    public function test_bridge_login_returns_to_me_after_authentik_confirms_the_same_zalo_identity(): void
    {
        $pem = $this->configureSource();
        $baseUrl = 'https://authentik.example.test';
        $publicKey = openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'];
        config([
            'services.authentik.base_url' => $baseUrl,
            'services.authentik.web.enabled' => true,
            'services.authentik.web.slug' => 'zalo-web',
            'services.authentik.web.client_id' => 'bridge-web',
            'services.authentik.web.client_secret' => 'bridge-web-test-secret',
            'services.authentik.web.signing_key' => base64_encode($publicKey),
        ]);
        $jwt = Configuration::forAsymmetricSigner(new Sha256, InMemory::plainText($pem), InMemory::plainText($publicKey));
        $nonce = null;
        $subject = null;
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'zalo-web-test-token']),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'zalo-web-subject', 'name' => 'Zalo Web User']),
            $baseUrl.'/application/o/token/' => function () use ($jwt, $baseUrl, &$nonce, &$subject) {
                $token = $jwt->builder()->issuedBy($baseUrl.'/application/o/zalo-web/')->permittedFor('bridge-web')
                    ->relatedTo('authentik-sub')->issuedAt(now()->subSecond()->toDateTimeImmutable())
                    ->expiresAt(now()->addMinute()->toDateTimeImmutable())->withClaim('nonce', $nonce)
                    ->withClaim('zalo_bridge_sub', $subject)->getToken($jwt->signer(), $jwt->signingKey());

                return Http::response(['id_token' => $token->toString()]);
            },
        ]);

        foreach ([false, true] as $sameSubject) {
            $authentik = $this->get('/auth/zalo/redirect')->assertRedirect()->headers->get('Location');
            $this->assertStringStartsWith($baseUrl.'/application/o/authorize/?', $authentik);
            parse_str(parse_url($authentik, PHP_URL_QUERY), $query);
            $this->assertSame('S256', $query['code_challenge_method']);
            $nonce = $query['nonce'];

            $source = $this->get('/oauth/authorize?'.http_build_query([
                'client_id' => 'authentik', 'redirect_uri' => self::CALLBACK, 'response_type' => 'code',
                'state' => 'source-state', 'scope' => 'profile', 'code_challenge' => Pkce::challenge(Pkce::verifier()),
                'code_challenge_method' => 'S256',
            ]))->assertRedirect()->headers->get('Location');
            if (parse_url($source, PHP_URL_HOST) === 'oauth.zaloapp.com') {
                parse_str(parse_url($source, PHP_URL_QUERY), $zaloQuery);
                $source = $this->get('/auth/zalo/callback?'.http_build_query(['code' => 'zalo-code', 'state' => $zaloQuery['state']]))
                    ->assertRedirect()->headers->get('Location');
                $source = $this->get($source)->assertRedirect()->headers->get('Location');
            }
            $this->assertStringStartsWith(self::CALLBACK.'?', $source);
            $subject = $sameSubject ? User::sole()->bridge_subject : 'other-user';

            $callback = '/auth/authentik/callback?'.http_build_query(['code' => 'oidc-code', 'state' => $query['state']]);
            $this->get($callback)->assertRedirect($sameSubject ? '/me' : '/login');
            $this->get($callback)->assertRedirect('/login');
        }
    }

    public static function signedUsernameScenarios(): array
    {
        return [
            'bridge scope claim' => [true, null, false, true, null],
            'preferred username' => [false, 'match', false, true, null],
            'userinfo profile' => [false, null, true, true, null],
            'different zalo subject' => [false, 'mismatch', false, false, 'zalo_account_mismatch'],
            'unrelated username' => [false, 'invalid', false, false, 'missing_zalo_bridge_sub'],
        ];
    }

    #[DataProvider('signedUsernameScenarios')]
    public function test_authentik_login_accepts_a_signed_zalo_username_when_the_scope_claim_is_absent(
        bool $withBridgeClaim,
        ?string $preferred,
        bool $useUserinfo,
        bool $succeeds,
        ?string $reason,
    ): void {
        $pem = $this->configureSource();
        $baseUrl = 'https://authentik.example.test';
        $publicKey = openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'];
        config([
            'services.authentik.base_url' => $baseUrl,
            'services.authentik.provision_users' => true,
            'services.authentik.provision_token' => 'test-provision-token',
            'services.authentik.web.enabled' => true,
            'services.authentik.web.slug' => 'zalo-web',
            'services.authentik.web.client_id' => 'bridge-web',
            'services.authentik.web.client_secret' => 'bridge-web-test-secret',
            'services.authentik.web.signing_key' => base64_encode($publicKey),
        ]);
        $jwt = Configuration::forAsymmetricSigner(new Sha256, InMemory::plainText($pem), InMemory::plainText($publicKey));
        $nonce = null;
        $subject = null;
        $preferredUsername = null;
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'zalo-web-token']),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'web-zalo-id', 'name' => 'Zalo Web User']),
            'https://authentik.example.test/api/v3/core/users/*' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['results' => []])
                : Http::response(['pk' => 1, 'is_active' => true], 201),
            $baseUrl.'/application/o/token/' => function () use ($jwt, $baseUrl, &$nonce, &$subject, &$preferredUsername, $withBridgeClaim) {
                $builder = $jwt->builder()->issuedBy($baseUrl.'/application/o/zalo-web/')->permittedFor('bridge-web')
                    ->relatedTo('authentik-sub')->issuedAt(now()->subSecond()->toDateTimeImmutable())
                    ->expiresAt(now()->addMinute()->toDateTimeImmutable())->withClaim('nonce', $nonce);
                if ($withBridgeClaim) {
                    $builder = $builder->withClaim('zalo_bridge_sub', $subject);
                }
                if ($preferredUsername !== null) {
                    $builder = $builder->withClaim('preferred_username', $preferredUsername);
                }

                return Http::response([
                    'id_token' => $builder->getToken($jwt->signer(), $jwt->signingKey())->toString(),
                    'access_token' => 'authentik-access-token',
                ]);
            },
            $baseUrl.'/application/o/userinfo/' => function () use (&$subject, $useUserinfo) {
                return Http::response([
                    'sub' => 'authentik-sub',
                    'preferred_username' => $useUserinfo ? 'zalo-'.$subject : 'zalo-admin',
                ]);
            },
        ]);

        $start = $this->get('/auth/zalo/redirect')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($start, PHP_URL_QUERY), $zalo);
        $authentik = $this->get('/auth/zalo/callback?'.http_build_query(['state' => $zalo['state'], 'code' => 'test-code']))
            ->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($baseUrl.'/application/o/authorize/?', $authentik);
        parse_str(parse_url($authentik, PHP_URL_QUERY), $query);
        $nonce = $query['nonce'];
        $subject = User::sole()->bridge_subject;
        $preferredUsername = match ($preferred) {
            'match' => 'zalo-'.$subject,
            'mismatch' => 'zalo-'.Str::uuid(),
            'invalid' => 'zalo-admin',
            default => null,
        };

        $callback = '/auth/authentik/callback?'.http_build_query([
            'state' => $query['state'], 'code' => 'oidc-code',
        ]);
        if ($succeeds) {
            $this->get($callback)->assertRedirect('/me');

            return;
        }

        $this->get($callback)->assertRedirect('/login')
            ->assertSessionHas('error', fn (string $message) => str_contains($message, '('.$reason.')'));
    }

    private function configureSource(): string
    {
        $opensslConfig = tempnam(sys_get_temp_dir(), 'authentik-test-');
        try {
            file_put_contents($opensslConfig, "[req]\ndistinguished_name=dn\n[dn]\n");
            $options = ['config' => $opensslConfig, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
            $key = openssl_pkey_new($options);
            $this->assertNotFalse($key);
            $this->assertTrue(openssl_pkey_export($key, $pem, null, $options));
        } finally {
            unlink($opensslConfig);
        }

        config([
            'bridge.mock_mode' => false,
            'bridge.authentik.client_id' => 'authentik',
            'bridge.authentik.client_secret' => str_repeat('s', 48),
            'bridge.authentik.redirect_uri' => self::CALLBACK,
            'bridge.authentik.private_key' => base64_encode($pem),
            'services.zalo.app_id' => 'zalo-test',
            'services.zalo.app_secret' => 'test-secret',
            'services.zalo.redirect_uri' => 'https://bridge.example.test/auth/zalo/callback',
        ]);

        return $pem;
    }
}
