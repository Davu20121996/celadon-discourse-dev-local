<?php

namespace Tests\Feature;

use App\Models\User;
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

    public function test_authentik_exchanges_a_single_use_code_for_the_verified_zalo_profile(): void
    {
        $this->configureSource();
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'test-zalo-token']),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'zalo-test-subject', 'name' => 'Test User']),
        ]);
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
        $this->get('/oauth/userinfo', ['Authorization' => 'Bearer '.$token])->assertOk()->assertExactJson([
            'sub' => User::sole()->bridge_subject,
            'name' => 'Test User',
            'preferred_username' => 'zalo-'.User::sole()->bridge_subject,
        ]);
    }

    public function test_oauth_endpoints_refuse_mock_mode(): void
    {
        config(['bridge.mock_mode' => true]);
        $this->get('/oauth/authorize')->assertNotFound();
        $this->post('/oauth/token')->assertNotFound();
        $this->get('/oauth/userinfo')->assertNotFound();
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
