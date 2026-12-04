<?php

namespace App\Auth\Authentik;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\TokenInterface;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;
use League\OAuth2\Server\Entities\Traits\AuthCodeTrait;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\ScopeTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

final class OAuthRepository implements AccessTokenRepositoryInterface, AuthCodeRepositoryInterface, ClientRepositoryInterface, RefreshTokenRepositoryInterface, ScopeRepositoryInterface
{
    public function getClientEntity($clientIdentifier): ?ClientEntityInterface
    {
        if ($clientIdentifier !== config('bridge.authentik.client_id')) {
            return null;
        }

        return new class($clientIdentifier) implements ClientEntityInterface
        {
            use ClientTrait, EntityTrait;

            public function __construct(string $clientId)
            {
                $this->setIdentifier($clientId);
                $this->name = 'Authentik';
                $this->redirectUri = config('bridge.authentik.redirect_uri');
                $this->isConfidential = true;
            }
        };
    }

    public function validateClient($clientIdentifier, $clientSecret, $grantType): bool
    {
        return $grantType === 'authorization_code'
            && $this->getClientEntity($clientIdentifier) !== null
            && is_string($clientSecret)
            && hash_equals(config('bridge.authentik.client_secret'), $clientSecret);
    }

    public function getScopeEntityByIdentifier($identifier): ?ScopeEntityInterface
    {
        if ($identifier !== 'profile') {
            return null;
        }

        return new class implements ScopeEntityInterface
        {
            use EntityTrait, ScopeTrait;

            public function __construct()
            {
                $this->setIdentifier('profile');
            }
        };
    }

    public function finalizeScopes(array $scopes, $grantType, ClientEntityInterface $clientEntity, $userIdentifier = null): array
    {
        return $scopes;
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new class implements AuthCodeEntityInterface
        {
            use AuthCodeTrait, EntityTrait, TokenEntityTrait;
        };
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new class implements AccessTokenEntityInterface
        {
            use AccessTokenTrait, EntityTrait, TokenEntityTrait;
        };

        $token->setClient($clientEntity);
        $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }

        return $token;
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->persist('code', $authCodeEntity);
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->persist('access', $accessTokenEntity);
    }

    public function revokeAuthCode($codeId): void
    {
        if ($this->record('code', $codeId)->delete() !== 1) {
            throw OAuthServerException::invalidGrant();
        }
    }

    public function revokeAccessToken($tokenId): void
    {
        $this->record('access', $tokenId)->delete();
    }

    public function isAuthCodeRevoked($codeId): bool
    {
        // The token endpoint wraps the exchange in a transaction. Holding this
        // lock until deletion prevents concurrent use of the same code.
        return $this->record('code', $codeId)->lockForUpdate()->first() === null;
    }

    public function isAccessTokenRevoked($tokenId): bool
    {
        return ! $this->record('access', $tokenId)->exists();
    }

    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return null;
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void {}

    public function revokeRefreshToken($tokenId): void {}

    public function isRefreshTokenRevoked($tokenId): bool
    {
        return true;
    }

    private function persist(string $kind, TokenInterface $token): void
    {
        DB::table('authentik_oauth_tokens')->insert([
            'id_hash' => hash('sha256', $kind.':'.$token->getIdentifier()),
            'expires_at' => $token->getExpiryDateTime()->getTimestamp(),
        ]);
    }

    private function record(string $kind, string $id): Builder
    {
        return DB::table('authentik_oauth_tokens')
            ->where('id_hash', hash('sha256', $kind.':'.$id))
            ->where('expires_at', '>', now()->timestamp);
    }
}
