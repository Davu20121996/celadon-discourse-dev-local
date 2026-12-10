<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MiniAppSso;
use App\Support\Pkce;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MiniAppEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    public static function firstLoginChannels(): array
    {
        return ['Mini App first' => [true], 'Web first' => [false]];
    }

    #[DataProvider('firstLoginChannels')]
    public function test_shared_zalo_app_reuses_one_authentik_and_discourse_identity(bool $miniAppFirst): void
    {
        $this->configureIdentityReuse();
        $provisioned = [];
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'web-test-token']),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'same-zalo-id', 'name' => 'Test Resident']),
            'https://authentik.example.test/api/v3/core/users/*' => function (Request $request) use (&$provisioned) {
                if ($request->method() === 'GET') {
                    return Http::response(['results' => array_values($provisioned)]);
                }

                $provisioned[$request['username']] = $request->data();

                return Http::response(['is_active' => true], 201);
            },
        ]);

        $miniAppLogin = fn () => $this->postJson('/api/v1/auth/zalo/miniapp/session', ['access_token' => 'miniapp-test-token'])->assertOk();
        if ($miniAppFirst) {
            $miniAppLogin();
            $this->completeWebLogin();
        } else {
            $this->completeWebLogin();
            $miniAppLogin();
        }

        $member = User::sole();
        $payload = $this->discoursePayload($this->discourseRequest('shared-identity'));
        $this->assertSame($member->bridge_subject, $payload['external_id']);
        $this->assertSame(['miniapp', 'web'], $member->externalIdentities()->orderBy('app_scope')->pluck('app_scope')->all());
        $this->assertSame(['zalo-'.$member->bridge_subject], array_keys($provisioned));
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://authentik.example.test/api/v3/core/users/'));
    }

    public static function duplicateForumHistories(): array
    {
        return ['one forum profile' => [false], 'two forum profiles' => [true]];
    }

    #[DataProvider('duplicateForumHistories')]
    public function test_existing_duplicates_preserve_established_forum_profiles(bool $bothHaveForumAccess): void
    {
        $this->configureIdentityReuse();
        config(['services.zalo.miniapp_app_id' => 'independent-app', 'services.authentik.provision_users' => false]);
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'web-test-token']),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'same-zalo-id', 'name' => 'Test Resident']),
        ]);
        $path = '/api/v1/auth/zalo/miniapp';
        $credentials = ['access_token' => 'miniapp-test-token'];
        $miniAppSubject = $this->postJson($path, $credentials)->assertOk()->json('data.user_id');
        $this->completeWebLogin();
        $forumSubject = $this->discoursePayload($this->discourseRequest('establish-forum-account'))['external_id'];
        $this->assertNotSame($forumSubject, $miniAppSubject);

        $formerUser = User::where('bridge_subject', $miniAppSubject)->sole();
        if ($bothHaveForumAccess) {
            $formerUser->forceFill(['forum_access_granted_at' => now()])->save();
        }

        config(['services.zalo.miniapp_app_id' => 'shared-app']);
        if ($bothHaveForumAccess) {
            $this->postJson($path, $credentials)->assertOk()->assertJsonPath('data.user_id', $miniAppSubject);
            $this->assertDatabaseHas('audit_events', ['event' => 'identity.link_conflict']);
            $this->assertTrue($formerUser->externalIdentities()->exists());

            return;
        }

        $this->postJson($path, $credentials)->assertOk()->assertJsonPath('data.user_id', $forumSubject)
            ->assertJsonPath('data.created', false);
        $this->assertDatabaseHas('audit_events', ['event' => 'identity.reconciled']);
        $this->assertFalse($formerUser->externalIdentities()->exists());
        $this->actingAs($formerUser)->withSession(['bridge.live_zalo_user' => $miniAppSubject]);
        $this->get($this->discourseRequest('stale-session'))->assertRedirect('/auth/zalo/redirect?redirect=%2Fauth%2Fdiscourse');
    }

    public function test_default_mini_app_session_uses_only_the_zalo_id_with_app_secret_proof(): void
    {
        $token = 'session-test-token';
        $secret = 'miniapp-parent-app-secret';
        config([
            'bridge.mock_mode' => false,
            'bridge.zalo.miniapp_app_scope' => 'miniapp',
            'services.zalo.app_secret' => 'web-app-secret',
            'services.zalo.miniapp_app_secret' => $secret,
            'services.authentik.provision_users' => false,
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_token' => 'test-provision-token',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://graph.zalo.me/v2.0/me?fields=id' => function (Request $request) use ($token, $secret) {
                $this->assertTrue($request->hasHeader('access_token', $token));
                $this->assertTrue($request->hasHeader('appsecret_proof', hash_hmac('sha256', $token, $secret)));

                return Http::response(['id' => 'miniapp-subject', 'name' => 'Unrequested name', 'phone' => '0900000000']);
            },
        ]);

        $url = '/api/v1/auth/zalo/miniapp/session';
        $this->postJson($url, ['phone_token' => 'ignored-phone-token'])->assertUnprocessable();
        $this->postJson($url, ['access_token' => $token, 'phone_token' => 'ignored-phone-token'])
            ->assertOk()->assertExactJson(['verified' => true]);
        $user = User::sole();
        $identity = $user->externalIdentities()->sole();
        $this->assertSame('miniapp-subject', $identity->external_subject);
        $this->assertNull($identity->phone_encrypted);
        $this->assertNotSame('Unrequested name', $user->name);

        $user->update(['name' => 'Existing resident']);
        $this->postJson($url, ['access_token' => $token])->assertOk();
        $this->assertSame('Existing resident', User::sole()->name);
        Http::assertSentCount(2);
    }

    public function test_existing_zalo_identities_can_still_link_and_use_their_verified_email(): void
    {
        config([
            'services.zalo.app_id' => 'test-web',
            'services.zalo.miniapp_app_id' => 'test-miniapp',
            'services.zalo.app_secret' => 'test-zalo-secret',
            'services.zalo.redirect_uri' => 'https://bridge.example.test/auth/zalo/callback',
            'bridge.zalo.web_app_scope' => 'web',
            'bridge.zalo.miniapp_app_scope' => 'miniapp',
            'bridge.discourse.secret' => str_repeat('s', 40),
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_token' => 'test-provision-token',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'web-test-token']),
            'https://graph.zalo.me/v2.0/me*' => fn (Request $request) => Http::response([
                'id' => $request->hasHeader('access_token', 'web-test-token') ? 'web-zalo-id' : 'miniapp-zalo-id',
                'name' => 'A6A test user',
            ]),
            'https://authentik.example.test/api/v3/core/users/*' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['results' => []])
                : Http::response(['pk' => 100], 201),
        ]);

        $start = $this->get('/auth/zalo/redirect')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($start, PHP_URL_QUERY), $zalo);
        $this->get('/auth/zalo/callback?'.http_build_query(['state' => $zalo['state'], 'code' => 'test-code']))
            ->assertRedirect('/me');
        $member = User::sole();

        $api = '/api/v1/auth/zalo/miniapp';
        $credentials = ['access_token' => 'miniapp-test-token'];
        $email = 'member@example.test';
        $this->postJson($api.'/register', $credentials + ['email' => $email])->assertConflict();
        $linkCode = $this->postJson($api.'/link-code', $credentials)->assertCreated()->json('link_code');
        $this->post('/auth/zalo/miniapp/link', ['link_code' => $linkCode])->assertRedirect('/me');
        $this->postJson('/auth/zalo/miniapp/link', ['link_code' => $linkCode])->assertUnprocessable();
        $this->postJson($api, $credentials)->assertJsonPath('data.user_id', $member->bridge_subject);

        $verificationCode = '';
        Mail::shouldReceive('raw')->once()->withArgs(function (string $body) use (&$verificationCode): bool {
            preg_match('/[A-Za-z0-9_-]{43}/', $body, $matches);
            $verificationCode = $matches[0] ?? '';

            return $verificationCode !== '';
        });

        $this->postJson($api.'/register', $credentials + ['email' => $email])->assertAccepted();
        $this->postJson($api.'/verify-email', $credentials + ['verification_code' => str_repeat('a', 43)])
            ->assertUnprocessable();
        config(['services.authentik.provision_users' => true]);
        $verification = $credentials + ['verification_code' => $verificationCode];
        $this->postJson($api.'/verify-email', $verification)->assertOk()->assertJsonPath('authentik_synced', true);
        $this->postJson($api.'/verify-email', $verification)->assertConflict();
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://authentik.example.test/api/v3/core/users/'
            && $request['username'] === 'zalo-'.$member->bridge_subject
            && $request['attributes']['zalo_bridge_sub'] === $member->bridge_subject
            && $request['email'] === $email);

        $this->assertDatabaseHas('users', ['id' => $member->id, 'email' => $email]);
        $this->actingAs($member->fresh())->withSession(['bridge.authentik_web_verified_user' => $member->bridge_subject]);

        $payload = $this->discoursePayload($this->discourseRequest('after-enrollment'));
        $this->assertSame($member->bridge_subject, $payload['external_id']);
        $this->assertSame($email, $payload['email']);
        $this->assertSame('false', $payload['require_activation']);
    }

    public function test_miniapp_requires_provisioning_and_authentik_session_before_discourse_sso(): void
    {
        config([
            'bridge.discourse.secret' => str_repeat('s', 40),
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_token' => 'test-provision-token',
            'services.authentik.web.enabled' => true,
            'services.authentik.web.client_id' => 'discourse-bridge',
            'services.authentik.web.client_secret' => 'test-client-secret',
            'services.authentik.web.signing_key' => base64_encode('test-public-key'),
        ]);
        $opensslConfig = tempnam(sys_get_temp_dir(), 'authentik-test-');
        try {
            file_put_contents($opensslConfig, "[req]\ndistinguished_name=dn\n[dn]\n");
            $options = ['config' => $opensslConfig, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
            $key = openssl_pkey_new($options);
            $this->assertNotFalse($key);
            $this->assertTrue(openssl_pkey_export($key, $privateKey, null, $options));
        } finally {
            unlink($opensslConfig);
        }
        $publicKey = openssl_pkey_get_details($key)['key'];
        $sourceCallback = 'https://authentik.example.test/source/oauth/callback/zalo-bridge/';
        config([
            'services.authentik.web.signing_key' => base64_encode($publicKey),
            'bridge.authentik.client_id' => 'authentik-source',
            'bridge.authentik.client_secret' => str_repeat('s', 48),
            'bridge.authentik.redirect_uri' => $sourceCallback,
            'bridge.authentik.private_key' => base64_encode($privateKey),
        ]);
        $jwt = Configuration::forAsymmetricSigner(new Sha256, InMemory::plainText($privateKey), InMemory::plainText($publicKey));
        $nonce = null;
        $subject = null;
        $provisioned = [];
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/session/sso' => Http::response('', 302),
            'https://graph.zalo.me/v2.0/me*' => fn (Request $request) => $request->hasHeader('access_token', 'valid-zalo-token')
                ? Http::response(['id' => 'miniapp-only-zalo-id', 'name' => 'Cư dân Diamond A6'])
                : Http::response(['error' => -1]),
            'https://authentik.example.test/api/v3/core/users/*' => function (Request $request) use (&$provisioned) {
                if ($request->method() === 'GET') {
                    return Http::response(['results' => array_values($provisioned)]);
                }
                $provisioned[$request['username']] = $request->data();

                return Http::response(['pk' => 42], 201);
            },
            'https://authentik.example.test/application/o/token/' => function () use ($jwt, &$nonce, &$subject) {
                $idToken = $jwt->builder()
                    ->issuedBy('https://authentik.example.test/application/o/zalo-web/')
                    ->permittedFor('discourse-bridge')
                    ->relatedTo('authentik-user')
                    ->issuedAt(now()->subSecond()->toDateTimeImmutable())
                    ->expiresAt(now()->addMinute()->toDateTimeImmutable())
                    ->withClaim('nonce', $nonce)
                    ->withClaim('zalo_bridge_sub', $subject)
                    ->getToken($jwt->signer(), $jwt->signingKey());

                return Http::response(['id_token' => $idToken->toString()]);
            },
        ]);
        Mail::shouldReceive('raw')->never();

        $api = '/api/v1/auth/zalo/miniapp';
        $launch = $api.'/discourse';
        $credentials = ['access_token' => 'valid-zalo-token'];
        $subject = $this->postJson($api, $credentials)->assertOk()
            ->assertJsonPath('data.registration_complete', true)
            ->assertJsonPath('data.discourse_requires_authentik', true)->json('data.user_id');
        $this->postJson($launch, $credentials + ['return_path' => '//external.example.test'])->assertUnprocessable();
        $this->postJson($launch, $credentials + ['return_path' => '/\external.example.test'])->assertUnprocessable();
        $this->postJson($launch, ['access_token' => 'invalid-zalo-token', 'return_path' => '/latest'])->assertUnauthorized();

        config(['services.authentik.provision_users' => false]);
        $this->postJson($launch, $credentials + ['return_path' => '/latest'])->assertServiceUnavailable();
        config(['services.authentik.provision_users' => true]);

        $launchUrl = $this->postJson($launch, $credentials + [
            'return_path' => '/search?q=Diamond+A6',
            'email' => 'unverified-admin@example.test',
        ])->assertCreated()->json('launch_url');
        $this->assertSame($subject, $provisioned['zalo-'.$subject]['attributes']['zalo_bridge_sub']);
        $ticket = parse_url($launchUrl, PHP_URL_FRAGMENT);
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $ticket);
        $this->assertSame('/auth/discourse/miniapp', parse_url($launchUrl, PHP_URL_PATH));
        $launchPage = $this->get('/auth/discourse/miniapp')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('<div id="loader" class="service-spinner"', false)
            ->assertSee('<p id="status" role="alert" hidden>', false)->assertDontSee('Đang chuyển sang dịch vụ');
        $csp = $launchPage->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/style-src 'nonce-[A-Za-z0-9_-]{43}'/", $csp);
        preg_match("/style-src 'nonce-([A-Za-z0-9_-]+)'/", $csp, $matches);
        $launchPage->assertSee('<style nonce="'.$matches[1].'">', false);
        $this->post('/auth/discourse/miniapp', ['ticket' => $ticket])
            ->assertRedirect('https://forum.example.test/session/sso?return_path=%2Fsearch%3Fq%3DDiamond%2BA6');
        $this->post('/auth/discourse/miniapp', ['ticket' => $ticket])->assertGone();

        $request = $this->discourseRequest('miniapp-nonce', 'https://forum.example.test/session/sso_login');
        $oidc = $this->get($request)->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://authentik.example.test/application/o/authorize/?', $oidc);
        $this->assertNull(User::sole()->forum_access_granted_at);
        $this->assertAuthenticatedAs(User::sole());
        parse_str(parse_url($oidc, PHP_URL_QUERY), $authorize);
        $nonce = $authorize['nonce'];
        $callback = '/auth/authentik/callback?'.http_build_query(['state' => $authorize['state'], 'code' => 'authentik-test-code']);
        $this->get($callback)->assertRedirect('/auth/discourse');
        $payload = $this->discoursePayload('/auth/discourse');
        $this->assertSame('miniapp-nonce', $payload['nonce']);
        $this->assertSame($subject, $payload['external_id']);
        $this->assertSame($subject.'@zalo.invalid', $payload['email']);
        $this->assertSame('false', $payload['require_activation']);
        $this->assertNull(User::sole()->email_verified_at);
        $this->assertNotNull(User::sole()->forum_access_granted_at);
        $this->get('/auth/discourse')->assertBadRequest();

        $glpi = 'https://glpi.example.test/sso/start?id=1';
        config(['services.glpi.sso_url' => $glpi]);
        $this->post('/logout')->assertRedirect('/');
        $this->get('/auth/glpi')->assertGone();
        $glpiLaunch = $this->postJson($api.'/glpi', $credentials + ['return_url' => 'https://external.example.test'])
            ->assertCreated()->json('launch_url');
        $glpiTicket = parse_url($glpiLaunch, PHP_URL_FRAGMENT);
        $this->assertSame('/auth/glpi/miniapp', parse_url($glpiLaunch, PHP_URL_PATH));
        $this->get('/auth/glpi/miniapp')->assertOk()
            ->assertSee('<div id="loader" class="service-spinner"', false)
            ->assertDontSee('Đang chuyển sang dịch vụ');
        $this->post('/auth/discourse/miniapp', ['ticket' => $glpiTicket])->assertGone();
        $this->post('/auth/glpi/miniapp', ['ticket' => $glpiTicket])->assertRedirect(route('auth.glpi'));
        $this->post('/auth/glpi/miniapp', ['ticket' => $glpiTicket])->assertGone();

        $glpiOidc = $this->get('/auth/glpi')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://authentik.example.test/application/o/authorize/?', $glpiOidc);
        parse_str(parse_url($glpiOidc, PHP_URL_QUERY), $glpiAuthorize);
        $this->assertSame('none', $glpiAuthorize['prompt']);

        $interactiveOidc = $this->get('/auth/authentik/callback?'.http_build_query([
            'state' => $glpiAuthorize['state'], 'error' => 'login_required',
        ]))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://authentik.example.test/application/o/authorize/?', $interactiveOidc);
        parse_str(parse_url($interactiveOidc, PHP_URL_QUERY), $glpiAuthorize);
        $this->assertArrayNotHasKey('prompt', $glpiAuthorize);

        $sourceRedirect = $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => 'authentik-source',
            'redirect_uri' => $sourceCallback,
            'response_type' => 'code',
            'scope' => 'profile',
            'state' => 'glpi-source-state',
            'code_challenge' => Pkce::challenge(Pkce::verifier()),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($sourceCallback.'?', $sourceRedirect);
        parse_str(parse_url($sourceRedirect, PHP_URL_QUERY), $sourceResponse);
        $this->assertSame('glpi-source-state', $sourceResponse['state']);
        $this->assertNotEmpty($sourceResponse['code']);

        $nonce = $glpiAuthorize['nonce'];
        $glpiCallback = '/auth/authentik/callback?'.http_build_query([
            'state' => $glpiAuthorize['state'], 'code' => 'glpi-test-code',
        ]);
        $this->get($glpiCallback)->assertRedirect('/auth/glpi');
        $this->get('/auth/glpi')->assertRedirect($glpi);
        $this->get('/auth/glpi')->assertGone();
        $this->assertCount(1, $provisioned);
    }

    public function test_glpi_opens_from_a_verified_miniapp_ticket_without_authentik_web_login(): void
    {
        $destination = 'https://glpi.example.test/a6a-zalo.php';
        $key = str_repeat('a', 64);
        config([
            'services.glpi.zalo_login_url' => $destination,
            'services.glpi.handoff_key' => $key,
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_users' => true,
            'services.authentik.provision_token' => 'test-provision-token',
            'services.authentik.web.enabled' => false,
        ]);

        $account = [];
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'glpi-test-user', 'name' => 'Cư dân']),
            'https://authentik.example.test/api/v3/core/users/*' => function (Request $request) use (&$account) {
                if ($request->method() === 'GET') {
                    return Http::response(['results' => $account === [] ? [] : [$account]]);
                }

                $account = $request->data() + ['is_active' => true];

                return Http::response($account, 201);
            },
        ]);

        $launchApi = '/api/v1/auth/zalo/miniapp/glpi';
        $exchangeApi = '/api/v1/auth/glpi/handoff';
        $credentials = ['access_token' => 'valid-zalo-token'];
        $header = ['Authorization' => 'Bearer '.$key];
        $launch = $this->postJson($launchApi, $credentials)->assertCreated()
            ->assertJsonMissingPath('direct_launch_url')->json('launch_url');
        $this->assertSame('/auth/glpi/miniapp', parse_url($launch, PHP_URL_PATH));
        $ticket = ['ticket' => parse_url($launch, PHP_URL_FRAGMENT)];

        $this->get('/auth/glpi/miniapp')->assertOk()
            ->assertHeader('Referrer-Policy', 'strict-origin')
            ->assertSee('<div id="loader" class="service-spinner"', false)
            ->assertSee('action="'.$destination.'"', false)
            ->assertDontSee('Đang chuyển sang dịch vụ')
            ->assertDontSee('name="_token"', false);
        $this->postJson($exchangeApi, $ticket)->assertForbidden();
        $this->post('/auth/glpi/miniapp', $ticket)->assertNotFound();
        $this->postJson($exchangeApi, $ticket, $header)->assertOk()
            ->assertExactJson(['username' => 'zalo-'.User::sole()->bridge_subject]);
        $this->postJson($exchangeApi, $ticket, $header)->assertGone();

        $this->postJson($launchApi, $credentials)->assertCreated();
        Http::assertSentCount(5);
        $account['is_active'] = false;
        $this->postJson($launchApi, $credentials)->assertServiceUnavailable();
    }

    public function test_web_zalo_login_can_enter_discourse_without_a_miniapp_or_email(): void
    {
        config([
            'services.zalo.app_id' => 'test-web',
            'services.zalo.app_secret' => 'test-zalo-secret',
            'services.zalo.redirect_uri' => 'https://bridge.example.test/auth/zalo/callback',
            'bridge.discourse.secret' => str_repeat('s', 40),
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'services.authentik.web.enabled' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'web-test-token']),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'web-only-zalo-id', 'name' => 'Cư dân']),
        ]);

        $this->get('/auth/discourse?sso=missing-signature')->assertBadRequest()->assertSee('Yêu cầu đăng nhập từ Discourse chưa đầy đủ.');
        $this->get('/auth/discourse?sso=payload&sig=wrong-key')->assertBadRequest()->assertSee('Không xác thực được chữ ký DiscourseConnect.')
            ->assertDontSee(config('bridge.discourse.secret'));
        $this->get($this->discourseRequest('web-nonce', 'https://other.example.test/session/sso_login'))
            ->assertBadRequest()->assertSee('Địa chỉ phản hồi DiscourseConnect không khớp.')->assertDontSee('other.example.test');
        $this->get($this->discourseRequest('web-nonce'))
            ->assertRedirect(route('auth.zalo.redirect', ['redirect' => '/auth/discourse']));
        $url = $this->get('/auth/zalo/redirect?redirect=%2Fauth%2Fdiscourse')->assertRedirect()->headers->get('Location');
        $this->assertSame('oauth.zaloapp.com', parse_url($url, PHP_URL_HOST));
        parse_str(parse_url($url, PHP_URL_QUERY), $zalo);
        $this->get('/auth/zalo/callback?'.http_build_query(['state' => $zalo['state'], 'code' => 'test-code']))
            ->assertRedirect('/auth/discourse');

        $member = User::sole();
        $this->get('/auth/discourse')->assertServiceUnavailable();
        config([
            'bridge.discourse.require_authentik' => false,
            'services.authentik.web.enabled' => false,
        ]);
        $payload = $this->discoursePayload('/auth/discourse');
        $this->assertSame($member->bridge_subject, $payload['external_id']);
        $this->assertSame($member->bridge_subject.'@zalo.invalid', $payload['email']);
        $this->assertSame('false', $payload['require_activation']);
        $this->assertNull($member->email_verified_at);
    }

    public function test_verified_miniapp_user_can_enter_discourse_when_authentik_is_disabled(): void
    {
        config([
            'bridge.discourse.secret' => str_repeat('s', 40),
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'bridge.discourse.require_authentik' => false,
            'services.authentik.provision_users' => false,
            'services.authentik.web.enabled' => false,
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/session/sso' => Http::response('', 302),
            'https://graph.zalo.me/v2.0/me*' => fn (Request $request) => $request->hasHeader('access_token', 'valid-zalo-token')
                ? Http::response(['id' => 'miniapp-zalo-id', 'name' => 'Cư dân'])
                : Http::response(['error' => -1]),
        ]);

        $api = '/api/v1/auth/zalo/miniapp';
        $this->postJson($api, ['access_token' => 'valid-zalo-token'])
            ->assertOk()->assertJsonPath('data.authentik_synced', null)
            ->assertJsonPath('data.discourse_requires_authentik', false);
        $endpoint = $api.'/discourse';
        $this->postJson($endpoint, ['access_token' => 'invalid-zalo-token', 'return_path' => '/latest'])
            ->assertUnauthorized();
        $launchUrl = $this->postJson($endpoint, ['access_token' => 'valid-zalo-token', 'return_path' => '/latest'])
            ->assertCreated()->json('launch_url');

        $ticket = parse_url($launchUrl, PHP_URL_FRAGMENT);
        $this->post('/auth/discourse/miniapp', ['ticket' => $ticket])
            ->assertRedirect('https://forum.example.test/session/sso?return_path=%2Flatest');
        $this->post('/auth/discourse/miniapp', ['ticket' => $ticket])->assertGone();

        $payload = $this->discoursePayload($this->discourseRequest('miniapp-zalo-nonce'));
        $this->assertSame('miniapp-zalo-nonce', $payload['nonce']);
        $this->assertSame(User::sole()->bridge_subject, $payload['external_id']);
    }

    public function test_miniapp_uses_stable_zalo_identity_for_discourse_even_after_a_name_change(): void
    {
        config([
            'services.zalo.miniapp_app_secret' => 'test-miniapp-app-secret',
            'bridge.discourse.secret' => str_repeat('s', 40),
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'bridge.discourse.require_authentik' => true,
            'bridge.discourse.use_miniapp_zalo_session' => true,
            'services.discourse.base_url' => 'https://forum.example.test',
            'services.discourse.api_key' => 'test-forum-key',
            'services.discourse.api_username' => 'system',
            'services.authentik.provision_users' => true,
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_token' => 'test-provision-token',
            'services.authentik.web.enabled' => false,
        ]);

        $displayName = 'Tên Zalo ban đầu';
        $provisioned = [];
        $authentikAvailable = false;
        $forumAvailable = false;
        $avatar = 'https://s120-ava-talk.zadn.vn/avatar.jpg';
        Http::preventStrayRequests();
        Http::fake([
            'https://forum.example.test/session/sso' => Http::response('', 302),
            'https://forum.example.test/u/by-external/*' => function () use (&$forumAvailable) {
                return $forumAvailable ? Http::response(['user' => ['id' => 42, 'username' => 'zalo-resident']]) : Http::response([], 403);
            },
            'https://forum.example.test/groups/visitor.json' => Http::response([], 404),
            'https://forum.example.test/admin/users/sync_sso' => Http::response(['id' => 42, 'username' => 'zalo-resident']),
            'https://graph.zalo.me/v2.0/me*' => function (Request $request) use (&$displayName, $avatar) {
                return $request->hasHeader('access_token', 'miniapp-token-same-resident')
                    ? Http::response(['id' => 'resident-stable-zalo-id', 'name' => $displayName, 'avatar' => $avatar, 'phone' => '84900000000'])
                    : Http::response(['error' => -1]);
            },
            'https://authentik.example.test/api/v3/core/users/*' => function (Request $request) use (&$provisioned, &$authentikAvailable) {
                if (! $authentikAvailable) {
                    return Http::response([], 503);
                }

                if ($request->method() === 'GET') {
                    return Http::response(['results' => array_values($provisioned)]);
                }

                $provisioned[$request['username']] = $request->data() + ['is_active' => true];

                return Http::response(['pk' => 9, 'is_active' => true], 201);
            },
        ]);

        $api = '/api/v1/auth/zalo/miniapp';
        $member = ['access_token' => 'miniapp-token-same-resident'];
        $this->postJson($api.'/session', ['access_token' => 'invalid-zalo-token'])->assertUnauthorized();
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://authentik.example.test/'));

        $this->postJson($api.'/session', $member)
            ->assertOk()->assertExactJson(['verified' => true]);
        $this->assertSame([], $provisioned);
        $profile = $member + ['forum_profile' => true];
        $this->postJson($api, $profile)->assertOk()
            ->assertJsonPath('data.forum_profile_synced', false)->assertJsonPath('data.avatar', $avatar)
            ->assertJsonPath('data.phone_masked', null);
        $this->assertNull(User::sole()->externalIdentities()->where('app_scope', config('bridge.zalo.miniapp_app_scope'))->sole()->forum_profile_synced_at);
        $this->postJson($api.'/session', $member + ['include_forum_profile' => true])->assertOk()
            ->assertJsonPath('forum_profile', null)->assertJsonPath('zalo_profile.avatar', $avatar);

        $authentikAvailable = true;
        $initial = User::sole()->bridge_subject;
        $this->postJson($api, $profile)->assertOk()->assertJsonPath('data.authentik_synced', true)
            ->assertJsonPath('data.forum_profile_synced', false)->assertJsonPath('data.avatar', $avatar)
            ->assertJsonPath('data.forum_profile_error', 'Discourse từ chối quyền API (HTTP 403) khi tra tài khoản Zalo theo mã liên kết. Vui lòng báo Ban Quản trị.');
        $this->postJson($api.'/session', $member + ['include_forum_profile' => true])->assertOk()
            ->assertJsonPath('forum_profile', null)->assertJsonPath('zalo_profile.avatar', $avatar);
        $forumAvailable = true;

        $this->postJson($api, $profile)->assertOk()
            ->assertJsonPath('data.user_id', $initial)
            ->assertJsonPath('data.authentik_synced', true)
            ->assertJsonPath('data.discourse_provision_via_api', false)
            ->assertJsonPath('data.forum_email_verified', false);
        $this->assertArrayHasKey('zalo-'.$initial, $provisioned);

        $this->postJson($api.'/session', $member)
            ->assertOk()->assertExactJson(['verified' => true]);

        $displayName = 'Tên Zalo mới';
        $this->postJson($api, $profile)->assertOk()
            ->assertJsonPath('data.user_id', $initial)
            ->assertJsonPath('data.display_name', $displayName);
        $launchUrl = $this->postJson($api.'/discourse', $member + ['return_path' => '/t/7'])
            ->assertCreated()->json('launch_url');
        $ticket = parse_url($launchUrl, PHP_URL_FRAGMENT);
        $this->post('/auth/discourse/miniapp', ['ticket' => $ticket])
            ->assertRedirect('https://forum.example.test/session/sso?return_path=%2Ft%2F7');
        $this->post('/auth/discourse/miniapp', ['ticket' => $ticket])->assertGone();

        $payload = $this->discoursePayload($this->discourseRequest('miniapp-zalo'));
        $this->assertSame($initial, $payload['external_id']);
        $this->assertSame($displayName, $payload['name']);
        $this->assertSame($initial.'@zalo.invalid', $payload['email']);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'
            && str_starts_with($request->url(), 'https://authentik.example.test/api/v3/core/users/')));
        $this->assertCount(1, $provisioned);
        $this->assertDatabaseCount('users', 1);
        $this->get($this->discourseRequest('web-without-miniapp-handoff'))->assertServiceUnavailable();
    }

    public function test_miniapp_provisions_both_accounts_and_opens_a_topic_without_discourse_connect(): void
    {
        config([
            'bridge.discourse.provision_via_api' => true,
            'bridge.discourse.callback' => null,
            'bridge.discourse.secret' => null,
            'services.discourse.base_url' => 'https://forum.example.test',
            'services.discourse.api_key' => 'discourse-api-test',
            'services.discourse.api_username' => 'system',
            'services.authentik.provision_users' => true,
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_token' => 'authentik-api-test',
            'services.authentik.web.enabled' => false,
        ]);
        $discourseUserExists = false;
        $provisioned = [];
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'api-zalo-resident', 'name' => 'Cư dân']),
            'https://authentik.example.test/api/v3/core/users/*' => function (Request $request) use (&$provisioned) {
                if ($request->method() === 'GET') {
                    return Http::response(['results' => array_values($provisioned)]);
                }

                $provisioned[$request['username']] = $request->data();

                return Http::response(['pk' => 100], 201);
            },
            'https://forum.example.test/admin/users/list/all.json*' => function () use (&$discourseUserExists) {
                return Http::response($discourseUserExists ? [['id' => 33, 'email' => 'resident@example.test']] : []);
            },
            'https://forum.example.test/u/by-external/*' => Http::response([], 404),
            'https://forum.example.test/users.json' => function () use (&$discourseUserExists) {
                $discourseUserExists = true;

                return Http::response(['success' => true, 'active' => true, 'user_id' => 33]);
            },
        ]);

        $code = '';
        Mail::shouldReceive('raw')->once()->withArgs(function (string $body) use (&$code): bool {
            preg_match('/[A-Za-z0-9_-]{43}/', $body, $match);
            $code = $match[0] ?? '';

            return $code !== '';
        });

        $api = '/api/v1/auth/zalo/miniapp';
        $member = ['access_token' => 'api-miniapp-token'];
        $destination = $member + ['return_path' => '/t/7'];
        $this->postJson($api.'/discourse', $destination)->assertConflict();
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://forum.example.test/'));

        $this->postJson($api.'/register', $member + ['email' => 'resident@example.test'])->assertAccepted();
        $this->postJson($api.'/verify-email', $member + ['verification_code' => $code])->assertOk();
        $this->postJson($api, $member)->assertOk()
            ->assertJsonPath('data.discourse_provision_via_api', true)
            ->assertJsonPath('data.forum_email_verified', true);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $launchUrl = $this->postJson($api.'/discourse', $destination)->assertCreated()->json('launch_url');
            $this->get('/auth/discourse/miniapp')->assertOk();
            $this->post('/auth/discourse/miniapp', ['ticket' => parse_url($launchUrl, PHP_URL_FRAGMENT)])
                ->assertRedirect('https://forum.example.test/t/7');
        }

        $creates = Http::recorded(fn (Request $request) => $request->url() === 'https://forum.example.test/users.json'
            && $request->method() === 'POST');
        $this->assertCount(1, $creates);
        [$request] = $creates->first();
        $this->assertTrue($request->hasHeader('Api-Key', 'discourse-api-test'));
        $this->assertSame('resident@example.test', $request['email']);
        $this->assertTrue($request['active']);
        $this->assertArrayNotHasKey('approved', $request->data());
        $this->assertCount(1, $provisioned);
        $this->assertGuest();
    }

    public function test_discourse_miniapp_session_conflict_allows_explicit_logout_and_retry(): void
    {
        config([
            'app.debug' => true,
            'bridge.mock_mode' => false,
            'bridge.zalo.miniapp_app_scope' => 'miniapp',
            'bridge.discourse.secret' => str_repeat('s', 40),
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'bridge.discourse.require_authentik' => false,
            'bridge.discourse.provision_via_api' => false,
            'bridge.discourse.use_miniapp_zalo_session' => false,
        ]);
        Http::fake(['https://forum.example.test/session/sso' => Http::response('', 302)]);

        $previousUser = User::factory()->create(['bridge_subject' => (string) Str::uuid()]);
        $previousUser->externalIdentities()->create([
            'provider' => 'zalo', 'app_scope' => 'web', 'external_subject' => 'other-user',
        ]);
        $miniAppUser = User::factory()->create(['bridge_subject' => (string) Str::uuid()]);
        $identity = $miniAppUser->externalIdentities()->create([
            'provider' => 'zalo',
            'app_scope' => 'miniapp',
            'external_subject' => 'miniapp-user',
        ]);
        $handoff = ['identity_id' => $identity->id, 'return_path' => '/latest'];
        $sso = app(MiniAppSso::class);

        $this->actingAs($previousUser)->withSession(['bridge.live_zalo_user' => $previousUser->bridge_subject]);
        $ticket = $sso->issue('discourse', $handoff);
        $this->post('/auth/discourse/miniapp', ['ticket' => $ticket])->assertRedirect();
        $this->get($this->discourseRequest('conflict-nonce'))
            ->assertConflict()
            ->assertSee('Đăng xuất phiên này')
            ->assertSee('action="/logout"', false)
            ->assertSee('name="_token"', false)
            ->assertDontSee('Exception trace');
        $this->assertAuthenticatedAs($previousUser);
        $this->assertNull($miniAppUser->fresh()->forum_access_granted_at);

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
        $this->post('/auth/discourse/miniapp', ['ticket' => $ticket])->assertGone();

        $this->post('/auth/discourse/miniapp', ['ticket' => $sso->issue('discourse', $handoff)])->assertRedirect();
        $payload = $this->discoursePayload($this->discourseRequest('retry-nonce'));
        $this->assertSame($miniAppUser->bridge_subject, $payload['external_id']);
        $this->assertAuthenticatedAs($miniAppUser);
    }

    public static function nativeDiscoursePaths(): array
    {
        return [
            'configured OpenID' => [true, 200],
            'DiscourseConnect unavailable' => [false, 200],
            'both login routes unavailable' => [false, 404],
        ];
    }

    #[DataProvider('nativeDiscoursePaths')]
    public function test_miniapp_preserves_the_topic_when_discourse_uses_native_openid(bool $nativeOidc, int $oidcStatus): void
    {
        $forum = 'https://forum.example.test';
        config([
            'bridge.mock_mode' => false,
            'bridge.discourse.use_native_oidc' => $nativeOidc,
            'bridge.discourse.provision_via_api' => false,
            'bridge.discourse.use_miniapp_zalo_session' => false,
            'bridge.discourse.require_authentik' => false,
            'bridge.discourse.secret' => $nativeOidc ? null : str_repeat('s', 40),
            'bridge.discourse.callback' => $nativeOidc ? null : $forum.'/session/sso_login',
            'services.discourse.base_url' => $forum,
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'test-resident', 'name' => 'Cư dân']),
            $forum.'/session/sso' => Http::response('', 404),
            $forum.'/auth/oidc' => Http::response('', $oidcStatus),
        ]);
        $path = '/t/42?foo=bar';
        $launch = $this->postJson('/api/v1/auth/zalo/miniapp/discourse', [
            'access_token' => 'miniapp-test-token', 'return_path' => $path,
        ])->assertCreated()->json('launch_url');
        $topic = $forum.$path;
        $destination = $oidcStatus === 404 ? $topic : $forum.'/auth/oidc?origin='.rawurlencode($topic);
        $ticket = ['ticket' => parse_url($launch, PHP_URL_FRAGMENT)];
        $this->post('/auth/discourse/miniapp', $ticket)->assertRedirect($destination)->assertSessionMissing('bridge.discourse_miniapp');
        $this->post('/auth/discourse/miniapp', $ticket)->assertGone();
        if ($oidcStatus === 404) {
            $this->assertGuest();
        } else {
            $this->assertAuthenticatedAs(User::sole());
        }
        if ($nativeOidc) {
            Http::assertNotSent(fn (Request $request) => $request->url() === $forum.'/session/sso');
        }
    }

    private function configureIdentityReuse(): void
    {
        config([
            'bridge.mock_mode' => false,
            'bridge.zalo.web_app_scope' => 'web',
            'bridge.zalo.miniapp_app_scope' => 'miniapp',
            'services.zalo.app_id' => 'shared-app',
            'services.zalo.app_secret' => 'shared-app-test-secret',
            'services.zalo.miniapp_app_secret' => null,
            'services.zalo.redirect_uri' => 'https://bridge.example.test/auth/zalo/callback',
            'bridge.discourse.require_authentik' => false,
            'bridge.discourse.secret' => str_repeat('s', 40),
            'bridge.discourse.callback' => 'https://forum.example.test/session/sso_login',
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_users' => true,
            'services.authentik.provision_token' => 'test-provision-token',
            'services.authentik.web.enabled' => false,
        ]);
        Http::preventStrayRequests();
    }

    private function completeWebLogin(): void
    {
        $start = $this->get('/auth/zalo/redirect')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($start, PHP_URL_QUERY), $zalo);
        $this->get('/auth/zalo/callback?'.http_build_query(['state' => $zalo['state'], 'code' => 'test-code']))
            ->assertRedirect('/me');
    }

    private function discoursePayload(string $request): array
    {
        $destination = $this->get($request)->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://forum.example.test/session/sso_login?', $destination);
        parse_str(parse_url($destination, PHP_URL_QUERY), $query);
        $this->assertSame(hash_hmac('sha256', $query['sso'], config('bridge.discourse.secret')), $query['sig']);
        parse_str(base64_decode($query['sso'], true), $payload);
        return $payload;
    }

    private function discourseRequest(string $nonce, string $callback = 'https://forum.example.test/session/sso_login'): string
    {
        $payload = base64_encode(http_build_query(['nonce' => $nonce, 'return_sso_url' => $callback]));

        return '/auth/discourse?'.http_build_query([
            'sso' => $payload,
            'sig' => hash_hmac('sha256', $payload, config('bridge.discourse.secret')),
        ]);
    }
}
