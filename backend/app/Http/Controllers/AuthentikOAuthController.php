<?php

namespace App\Http\Controllers;

use App\Auth\Authentik\OAuthRepository;
use App\Auth\Zalo\ZaloAuthException;
use App\Models\User;
use App\Services\ZaloOAuthService;
use DateInterval;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\ResourceServer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as PsrResponse;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

final class AuthentikOAuthController extends Controller
{
    public function __construct(private readonly OAuthRepository $repository) {}

    public function authorize(Request $request, ZaloOAuthService $zalo): Response
    {
        abort_if(config('bridge.mock_mode'), 404);
        $query = Arr::only($request->query(), [
            'client_id', 'redirect_uri', 'response_type', 'scope', 'state', 'code_challenge', 'code_challenge_method',
        ]);

        if (($query['redirect_uri'] ?? null) !== config('bridge.authentik.redirect_uri')
            || ($query['client_id'] ?? null) !== config('bridge.authentik.client_id')
            || ($query['response_type'] ?? null) !== 'code'
            || ($query['code_challenge_method'] ?? null) !== 'S256'
            || ! is_string($query['code_challenge'] ?? null)
            || ! preg_match('/\A[A-Za-z0-9_-]{43}\z/', $query['code_challenge'])
            || ! is_string($query['state'] ?? null)
            || $query['state'] === '' || strlen($query['state']) > 512
            || (array_key_exists('scope', $query) && ! is_string($query['scope']))) {
            return response()->json(['error' => 'invalid_request'], 400);
        }

        try {
            $server = $this->authorizationServer($this->privateKey());
            $authorization = $server->validateAuthorizationRequest($this->psrRequest($request)->withQueryParams($query));
            $user = $request->user();
            if (! $user instanceof User || $request->session()->get('bridge.live_zalo_user') !== $user->bridge_subject
                || $user->bridge_subject === null || ! $user->externalIdentities()->where('provider', 'zalo')->exists()) {
                return redirect()->away($zalo->begin($request, authentik: $query));
            }

            $authorization->setUser(new class($user->bridge_subject) implements UserEntityInterface
            {
                public function __construct(private readonly string $id) {}

                public function getIdentifier(): string
                {
                    return $this->id;
                }
            });
            $authorization->setAuthorizationApproved(true);

            $response = (new HttpFoundationFactory)->createResponse(
                $server->completeAuthorizationRequest($authorization, new PsrResponse)
            );
            $response->headers->set('X-Frame-Options', 'DENY');
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

            return $response;
        } catch (ZaloAuthException) {
            return response()->json(['error' => 'temporarily_unavailable'], 503);
        } catch (OAuthServerException $exception) {
            return $this->oauthError($exception);
        }
    }

    public function token(Request $request): Response
    {
        $privateKey = $this->privateKey();
        $psrRequest = $this->psrRequest($request);
        $body = (array) $psrRequest->getParsedBody();
        if (($body['redirect_uri'] ?? null) !== config('bridge.authentik.redirect_uri')
            || ! is_string($body['code_verifier'] ?? null)
            || ! preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $body['code_verifier'])
            || collect($body)->contains(fn ($value) => ! is_string($value))) {
            return response()->json(['error' => 'invalid_request'], 400);
        }

        try {
            $response = DB::transaction(fn () => $this->authorizationServer($privateKey)
                ->respondToAccessTokenRequest($psrRequest, new PsrResponse), 3);

            return (new HttpFoundationFactory)->createResponse($response);
        } catch (OAuthServerException $exception) {
            return $this->oauthError($exception);
        }
    }

    public function userinfo(Request $request): Response
    {
        abort_if(config('bridge.mock_mode'), 404);
        if ($request->bearerToken() === null) {
            return response()->json(['error' => 'invalid_token'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $privateKey = $this->privateKey();
        $key = openssl_pkey_get_private($privateKey);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        abort_unless(is_array($details) && $details['type'] === OPENSSL_KEYTYPE_RSA, 503);

        try {
            $server = new ResourceServer($this->repository, $details['key']);
            $token = $server->validateAuthenticatedRequest($this->psrRequest($request));
        } catch (OAuthServerException $exception) {
            return $this->oauthError($exception);
        }

        $subject = $token->getAttribute('oauth_user_id');
        $user = is_string($subject) && $subject !== ''
            ? User::where('bridge_subject', $subject)->whereHas('externalIdentities', fn ($query) => $query->where('provider', 'zalo'))->first()
            : null;
        if ($token->getAttribute('oauth_client_id') !== config('bridge.authentik.client_id') || $user === null) {
            return response()->json(['error' => 'invalid_token'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $profile = [
            'sub' => $user->bridge_subject,
            'name' => $user->name,
            'preferred_username' => 'zalo-'.$user->bridge_subject,
        ];

        if ($user->email_verified_at !== null && $user->forum_access_granted_at !== null) {
            $profile['email'] = $user->email;
            $profile['email_verified'] = true;
        }

        return response()->json($profile);
    }

    private function authorizationServer(string $privateKey): AuthorizationServer
    {
        $server = new AuthorizationServer(
            $this->repository,
            $this->repository,
            $this->repository,
            $privateKey,
            hash_hkdf('sha256', app('encrypter')->getKey(), 32, 'authentik-oauth-code'),
        );
        $server->setDefaultScope('profile');
        $server->enableGrantType(new AuthCodeGrant($this->repository, $this->repository, new DateInterval('PT90S')), new DateInterval('PT5M'));

        return $server;
    }

    private function privateKey(): string
    {
        abort_if(config('bridge.mock_mode'), 404);
        $privateKey = base64_decode((string) config('bridge.authentik.private_key'), true);
        $redirect = parse_url((string) config('bridge.authentik.redirect_uri'));
        abort_unless($privateKey && filled(config('bridge.authentik.client_id'))
            && strlen((string) config('bridge.authentik.client_secret')) >= 32
            && ($redirect['scheme'] ?? null) === 'https' && ! empty($redirect['host'])
            && ! isset($redirect['fragment']) && ! isset($redirect['user']) && ! isset($redirect['pass']), 503);
        $key = openssl_pkey_get_private($privateKey);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        abort_unless(is_array($details) && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048, 503);

        return $privateKey;
    }

    private function psrRequest(Request $request): ServerRequestInterface
    {
        $factory = new Psr17Factory;

        return (new PsrHttpFactory($factory, $factory, $factory, $factory))->createRequest($request);
    }

    private function oauthError(OAuthServerException $exception): Response
    {
        return (new HttpFoundationFactory)->createResponse($exception->generateHttpResponse(new PsrResponse));
    }
}
