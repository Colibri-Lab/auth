<?php

namespace App\Modules\Auth\Oidc;

use App\Modules\Auth\Models\Members;
use App\Modules\Auth\Models\Application;
use App\Modules\Auth\Models\OidcClient;
use App\Modules\Auth\Models\OidcClients;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use OpenIDConnectServer\Repositories\IdentityProviderInterface;

/**
 * Adapts Auth registrations and ephemeral grants to the OAuth server contracts.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends Object
 */
class Repositories implements
    ClientRepositoryInterface,
    AuthCodeRepositoryInterface,
    AccessTokenRepositoryInterface,
    RefreshTokenRepositoryInterface,
    ScopeRepositoryInterface,
    IdentityProviderInterface
{
    /**
     * Shared cache for expiring authorization codes and access tokens.
     * @var \Memcached
     * @private
     * @ignore
     */
    private \Memcached $_cache;

    /**
     * Issuer-specific cache prefix.
     * @var string
     * @private
     * @ignore
     */
    private string $_prefix;

    /**
     * Code validated by League before issuing an access token.
     * @var string|null
     * @private
     * @ignore
     */
    private ?string $_pendingCode = null;

    /**
     * Whether the pending code was atomically consumed in this exchange.
     * @var bool
     * @private
     * @ignore
     */
    private bool $_codeConsumed = false;

    /**
     * OAuth 2.0 application of the issuer host.
     * @var Application
     * @private
     * @ignore
     */
    private Application $_application;

    /**
     * Creates request-scoped repository adapters.
     * @public
     * @param \Memcached $cache Shared Memcached connection.
     * @param string $issuer Issuer URL of the application host.
     * @param Application $application OAuth 2.0 application of the issuer host.
     */
    public function __construct(\Memcached $cache, string $issuer, Application $application)
    {
        $this->_cache = $cache;
        $this->_application = $application;
        $this->_prefix = 'oidc:' . substr(hash('sha256', $issuer), 0, 20) . ':';
    }

    /**
     * Returns an active confidential client.
     * @public
     * @param string $clientIdentifier OAuth client ID.
     * @return ClientEntityInterface|null Active client.
     */
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $client = $this->_registration($clientIdentifier);
        return $client ? new Client($client) : null;
    }

    /**
     * Checks a confidential client's generated secret.
     * @public
     * @param string $clientIdentifier OAuth client ID.
     * @param string|null $clientSecret Client secret.
     * @param string|null $grantType Requested grant.
     * @return bool Whether the credentials are valid.
     */
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        $client = $this->_registration($clientIdentifier);
        return $client
            && is_string($clientSecret)
            && $grantType === 'authorization_code'
            && $client->VerifySecret($clientSecret);
    }

    /**
     * Creates an authorization-code entity.
     * @public
     * @return AuthCodeEntityInterface New authorization code.
     */
    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthorizationCode();
    }

    /**
     * Stores a fresh authorization code until its expiry.
     * @public
     * @param AuthCodeEntityInterface $authCodeEntity Code to store.
     * @return void
     */
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $ttl = max(1, $authCodeEntity->getExpiryDateTime()->getTimestamp() - time());
        $this->_add('code:' . $authCodeEntity->getIdentifier(), $ttl);
    }

    /**
     * Deletes an authorization code after exchange.
     * @public
     * @param string $codeId Authorization-code identifier.
     * @return void
     */
    public function revokeAuthCode(string $codeId): void
    {
        $this->_delete('code:' . $codeId);
    }

    /**
     * Checks code existence without consuming it before client and PKCE validation.
     * @public
     * @param string $codeId Authorization-code identifier.
     * @return bool Whether the code is unavailable.
     */
    public function isAuthCodeRevoked(string $codeId): bool
    {
        if (!$this->_exists('code:' . $codeId)) {
            return true;
        }
        $this->_pendingCode = $codeId;
        $this->_codeConsumed = false;
        return false;
    }

    /**
     * Creates an access-token entity for an active member.
     * @public
     * @param ClientEntityInterface $clientEntity Client.
     * @param ScopeEntityInterface[] $scopes Granted scopes.
     * @param string|null $userIdentifier Member ID.
     * @return AccessTokenEntityInterface New access token.
     */
    public function getNewToken(
        ClientEntityInterface $clientEntity,
        array $scopes,
        ?string $userIdentifier = null
    ): AccessTokenEntityInterface {
        $this->_requireAuthorizedMember($clientEntity, $userIdentifier);
        $token = new AccessToken();
        $token->setClient($clientEntity);
        $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        return $token;
    }

    /**
     * Consumes the verified code atomically, then stores the access token.
     * @public
     * @param AccessTokenEntityInterface $accessTokenEntity Issued access token.
     * @return void
     */
    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        if (!$this->_pendingCode) {
            throw OAuthServerException::serverError('No verified authorization code is available');
        }
        $this->_requireAuthorizedMember($accessTokenEntity->getClient(), $accessTokenEntity->getUserIdentifier());
        if (!$this->_codeConsumed) {
            $key = $this->_prefix . 'code:' . $this->_pendingCode;
            if (!$this->_cache->delete($key)) {
                if ($this->_cache->getResultCode() === \Memcached::RES_NOTFOUND) {
                    throw OAuthServerException::invalidGrant('The authorization code was already used');
                }
                throw OAuthServerException::serverError('Authorization state is unavailable');
            }
            $this->_codeConsumed = true;
        }
        $ttl = max(1, $accessTokenEntity->getExpiryDateTime()->getTimestamp() - time());
        $this->_add('token:' . $accessTokenEntity->getIdentifier(), $ttl);
    }

    /**
     * Revokes an access token.
     * @public
     * @param string $tokenId Access-token identifier.
     * @return void
     */
    public function revokeAccessToken(string $tokenId): void
    {
        $this->_delete('token:' . $tokenId);
    }

    /**
     * Checks whether an access token remains active.
     * @public
     * @param string $tokenId Access-token identifier.
     * @return bool Whether the token is unavailable.
     */
    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return !$this->_exists('token:' . $tokenId);
    }

    /**
     * Disables refresh-token issuance.
     * @public
     * @return RefreshTokenEntityInterface|null Always null.
     */
    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return null;
    }

    /**
     * Rejects attempts to persist unsupported refresh tokens.
     * @public
     * @param RefreshTokenEntityInterface $refreshTokenEntity Refresh token.
     * @return void
     */
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        throw OAuthServerException::unsupportedGrantType();
    }

    /**
     * Rejects attempts to revoke unsupported refresh tokens.
     * @public
     * @param string $tokenId Refresh-token identifier.
     * @return void
     */
    public function revokeRefreshToken(string $tokenId): void
    {
        throw OAuthServerException::unsupportedGrantType();
    }

    /**
     * Treats all refresh tokens as revoked.
     * @public
     * @param string $tokenId Refresh-token identifier.
     * @return bool Always true.
     */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return true;
    }

    /**
     * Resolves the supported OpenID scopes.
     * @public
     * @param string $identifier Scope name.
     * @return ScopeEntityInterface|null Matching scope.
     */
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return in_array($identifier, ['openid', 'profile', 'email', 'groups'], true) ? new Scope($identifier) : null;
    }

    /**
     * Retains the validated requested scopes for the authorization code.
     * @public
     * @param ScopeEntityInterface[] $scopes Requested scopes.
     * @param string $grantType OAuth grant.
     * @param ClientEntityInterface $clientEntity Client.
     * @param string|null $userIdentifier Member ID.
     * @param string|null $authCodeId Authorization-code identifier.
     * @return ScopeEntityInterface[] Granted scopes.
     */
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null,
        ?string $authCodeId = null
    ): array {
        return $scopes;
    }

    /**
     * Resolves a stable subject only while the member remains active.
     * @public
     * @param mixed $identifier Member ID.
     * @return Identity|null Active identity.
     */
    public function getUserEntityByIdentifier($identifier): ?Identity
    {
        if (!is_string($identifier) || !ctype_digit($identifier) || (int)$identifier < 1) {
            return null;
        }
        $member = Members::LoadById((int)$identifier);
        return $member && !$member->blocked ? new Identity($member) : null;
    }

    /**
     * Loads an available client registered for the issuer application.
     * @private
     * @ignore
     * @param string $clientIdentifier OAuth client ID.
     * @return OidcClient|null Client or null when it belongs to another application or is unavailable.
     */
    private function _registration(string $clientIdentifier): ?OidcClient
    {
        $client = OidcClients::LoadByClientId($clientIdentifier);
        if (!$client || !$client->IsAvailable() || (int)$client->application->id !== (int)$this->_application->id) {
            return null;
        }
        return $client;
    }

    /**
     * Rechecks the current client, member and application role before issuing a token.
     * @private
     * @ignore
     * @param ClientEntityInterface $client OAuth client.
     * @param string|null $identifier Member ID.
     * @return void
     * @throws OAuthServerException If access is no longer allowed.
     */
    private function _requireAuthorizedMember(ClientEntityInterface $client, ?string $identifier): void
    {
        if (!$identifier || !ctype_digit($identifier) || (int)$identifier < 1) {
            throw OAuthServerException::invalidGrant('The member is unavailable');
        }
        $member = Members::LoadById((int)$identifier);
        $registration = $this->_registration($client->getIdentifier());
        if (!$member || !$registration || !$registration->AllowsMember($member)) {
            throw OAuthServerException::invalidGrant('The member is unavailable');
        }
    }

    /**
     * Stores an identifier and distinguishes collisions from cache failures.
     * @private
     * @ignore
     * @param string $key State key.
     * @param int $ttl Lifetime in seconds.
     * @return void
     */
    private function _add(string $key, int $ttl): void
    {
        if (!$this->_cache->add($this->_prefix . $key, 1, $ttl)) {
            if ($this->_cache->getResultCode() === \Memcached::RES_NOTSTORED) {
                throw UniqueTokenIdentifierConstraintViolationException::create();
            }
            throw OAuthServerException::serverError('Authorization state is unavailable');
        }
    }

    /**
     * Checks state existence while failing closed on cache errors.
     * @private
     * @ignore
     * @param string $key State key.
     * @return bool Whether the state exists.
     */
    private function _exists(string $key): bool
    {
        $value = $this->_cache->get($this->_prefix . $key);
        if ($value !== false) {
            return true;
        }
        if ($this->_cache->getResultCode() === \Memcached::RES_NOTFOUND) {
            return false;
        }
        throw OAuthServerException::serverError('Authorization state is unavailable');
    }

    /**
     * Deletes state while tolerating an already absent key.
     * @private
     * @ignore
     * @param string $key State key.
     * @return void
     */
    private function _delete(string $key): void
    {
        if (!$this->_cache->delete($this->_prefix . $key) && $this->_cache->getResultCode() !== \Memcached::RES_NOTFOUND) {
            throw OAuthServerException::serverError('Authorization state is unavailable');
        }
    }
}
