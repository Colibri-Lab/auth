<?php

namespace App\Modules\Auth\Oidc;

use App\Modules\Auth\Models\Member;
use App\Modules\Auth\Models\Members;
use App\Modules\Auth\Models\OidcClients;
use App\Modules\Auth\Module;
use Colibri\App;
use Colibri\Utils\Cache\Mem;
use DateInterval;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use League\OAuth2\Server\ResourceServer;
use OpenIDConnectServer\ClaimExtractor;
use OpenIDConnectServer\Grant\AuthCodeGrant;
use OpenIDConnectServer\StaticIssuerResolver;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Configures the Auth OAuth and OpenID Connect provider.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends Object
 */
class Provider
{
    /**
     * Canonical issuer origin.
     * @var string
     * @private
     * @ignore
     */
    private string $_issuer;

    /**
     * Trusted reverse proxy addresses.
     * @var string[]
     * @private
     * @ignore
     */
    private array $_trustedProxies;

    /**
     * Private signing key.
     * @var CryptKey
     * @private
     * @ignore
     */
    private CryptKey $_privateKey;

    /**
     * Public signing key.
     * @var CryptKey
     * @private
     * @ignore
     */
    private CryptKey $_publicKey;

    /**
     * Password used by the OAuth library to encrypt authorization codes.
     * @var string
     * @private
     * @ignore
     */
    private string $_encryptionKey;

    /**
     * Public JWK and signing key identifier.
     * @var array<string, string>
     * @private
     * @ignore
     */
    private array $_jwk;

    /**
     * Shared state storage.
     * @var \Memcached
     * @private
     * @ignore
     */
    private \Memcached $_cache;

    /**
     * Request-scoped library repositories.
     * @var Repositories
     * @private
     * @ignore
     */
    private Repositories $_repositories;

    /**
     * Loads and validates the provider's canonical configuration.
     * @public
     * @throws RuntimeException When configuration or required services are unavailable.
     */
    public function __construct()
    {
        $module = Module::Instance();
        $issuer = $module->Config('oidc.issuer', '')->GetValue();
        if (
            !is_string($issuer)
            || !preg_match('~\Ahttps://[a-z0-9][a-z0-9._-]*\z~D', $issuer)
            || parse_url($issuer, PHP_URL_HOST) === null
        ) {
            throw new RuntimeException('An HTTPS OAuth issuer must be configured');
        }
        $this->_issuer = $issuer;

        $this->_trustedProxies = $module->Config('oidc.trusted-proxies', [])->ToArray();
        foreach ($this->_trustedProxies as $address) {
            if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException('Invalid trusted proxy address');
            }
        }

        $privatePath = $module->Config('oidc.private-key', '')->GetValue();
        if (
            !is_string($privatePath)
            || !str_starts_with($privatePath, '/')
            || !is_readable($privatePath)
            || !is_file($privatePath)
        ) {
            throw new RuntimeException('OAuth signing key file is unavailable');
        }

        $this->_encryptionKey = Secrets::ReadEncryptionKey();
        $this->_privateKey = new CryptKey($privatePath);
        $key = openssl_pkey_get_private($this->_privateKey->getKeyContents());
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (
            !$details
            || $details['type'] !== OPENSSL_KEYTYPE_RSA
            || ($details['bits'] ?? 0) < 2048
            || !isset($details['rsa']['n'], $details['rsa']['e'], $details['key'])
        ) {
            throw new RuntimeException('The OAuth signing key must be RSA with at least 2048 bits');
        }

        $modulus = self::_base64url($details['rsa']['n']);
        $exponent = self::_base64url($details['rsa']['e']);
        $thumbprint = json_encode(['e' => $exponent, 'kty' => 'RSA', 'n' => $modulus], JSON_THROW_ON_ERROR);
        $this->_jwk = [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => self::_base64url(hash('sha256', $thumbprint, true)),
            'n' => $modulus,
            'e' => $exponent
        ];
        $this->_publicKey = new CryptKey($details['key'], null, false);

        if (!Mem::$instance instanceof \Memcached) {
            throw new RuntimeException('OAuth state storage is unavailable');
        }
        $this->_cache = Mem::$instance;
        $this->_repositories = new Repositories($this->_cache, $this->_issuer);
    }

    /**
     * Returns the canonical issuer URL.
     * @public
     * @return string Issuer origin.
     */
    public function Issuer(): string
    {
        return $this->_issuer;
    }

    /**
     * Returns the shared state cache.
     * @public
     * @return \Memcached Shared cache connection.
     */
    public function Cache(): \Memcached
    {
        return $this->_cache;
    }

    /**
     * Returns a keyed fingerprint without exposing the encryption key.
     * @public
     * @param string $value Value to fingerprint.
     * @return string Hexadecimal HMAC.
     */
    public function Fingerprint(string $value): string
    {
        return hash_hmac('sha256', $value, $this->_encryptionKey);
    }

    /**
     * Requires the configured HTTPS host and, for browser writes, the same origin.
     * @public
     * @param string $method Required HTTP method.
     * @param bool $sameOrigin Whether an Origin header is required.
     * @return void
     * @throws OAuthServerException If the request is not allowed.
     */
    public function CheckRequest(string $method, bool $sameOrigin = false): void
    {
        $server = App::$request->server;
        $peer = (string)($server->{'remote_addr'} ?? '');
        $https = strtolower((string)($server->{'https'} ?? ''));
        $secure = in_array($https, ['on', '1'], true);
        if (!$secure && in_array($peer, $this->_trustedProxies, true)) {
            $secure = strtolower($this->Header('x-forwarded-proto')) === 'https';
        }
        if (!$secure || strtolower((string)App::$request->host) !== parse_url($this->_issuer, PHP_URL_HOST)) {
            throw OAuthServerException::accessDenied('The configured HTTPS issuer is required');
        }
        if (strtoupper((string)$server->{'request_method'}) !== $method) {
            throw new OAuthServerException('The HTTP method is not allowed', 3, 'invalid_request', 405);
        }
        if ($sameOrigin && !hash_equals($this->_issuer, $this->Header('origin'))) {
            throw OAuthServerException::accessDenied('The browser request origin is not allowed');
        }
    }

    /**
     * Reads a request header, including the usual FastCGI authorization fallback.
     * @public
     * @param string $name HTTP header name.
     * @return string Header value or an empty string.
     */
    public function Header(string $name): string
    {
        $value = App::$request->headers->{$name};
        if (!is_string($value) || $value === '') {
            $serverName = 'http_' . str_replace('-', '_', strtolower($name));
            $value = App::$request->server->{$serverName};
        }
        if ((!is_string($value) || $value === '') && strtolower($name) === 'content-type') {
            $value = App::$request->server->{'content_type'};
        }
        if ((!is_string($value) || $value === '') && strtolower($name) === 'authorization') {
            $value = App::$request->server->{'http_authorization'}
                ?? App::$request->server->{'redirect_http_authorization'};
        }
        return is_string($value) ? $value : '';
    }

    /**
     * Identifies the client IP without trusting headers from arbitrary peers.
     * @public
     * @return string Client IP address.
     */
    public function ClientAddress(): string
    {
        $peer = (string)(App::$request->server->{'remote_addr'} ?? '');
        if (filter_var($peer, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException('The request peer address is unavailable');
        }
        if (!in_array($peer, $this->_trustedProxies, true)) {
            return $peer;
        }
        $forwarded = $this->Header('x-forwarded-for');
        if ($forwarded === '') {
            return $peer;
        }
        $chain = array_map('trim', explode(',', $forwarded));
        $chain[] = $peer;
        foreach (array_reverse($chain) as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException('Invalid forwarded client address');
            }
            if (!in_array($address, $this->_trustedProxies, true)) {
                return $address;
            }
        }
        return $peer;
    }

    /**
     * Publishes the OpenID Connect discovery document.
     * @public
     * @return array Provider metadata.
     */
    public function Discovery(): array
    {
        return [
            'issuer' => $this->_issuer,
            'authorization_endpoint' => $this->_issuer . '/oauth/authorize',
            'token_endpoint' => $this->_issuer . '/oauth/token',
            'userinfo_endpoint' => $this->_issuer . '/oauth/userinfo',
            'jwks_uri' => $this->_issuer . '/oauth/jwks',
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query', 'form_post'],
            'grant_types_supported' => ['authorization_code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            'scopes_supported' => ['openid', 'profile', 'email', 'groups'],
            'claims_supported' => [
                'sub', 'name', 'given_name', 'family_name', 'preferred_username', 'email', 'email_verified', 'groups'
            ],
            'code_challenge_methods_supported' => ['S256']
        ];
    }

    /**
     * Returns the public RSA verification key.
     * @public
     * @return array Public JSON Web Key Set.
     */
    public function Jwks(): array
    {
        return ['keys' => [$this->_jwk]];
    }

    /**
     * Validates an authorization request without trusting an unregistered redirect.
     * @public
     * @param array $parameters Authorization query parameters.
     * @return AuthorizationRequestInterface Validated library request.
     * @throws OAuthServerException If the request is invalid.
     */
    public function ValidateAuthorization(array $parameters): AuthorizationRequestInterface
    {
        foreach ($parameters as $name => $value) {
            if (!is_string($name) || !is_string($value) || strlen($value) > 4096) {
                throw OAuthServerException::invalidRequest('request');
            }
        }
        $clientId = $parameters['client_id'] ?? '';
        $redirect = $parameters['redirect_uri'] ?? '';
        $client = $clientId !== '' ? OidcClients::LoadByClientId($clientId) : null;
        if (!$client || !$client->enabled || !$client->HasSecret() || $redirect === ''
            || !hash_equals((string)$client->redirect_uri, $redirect)) {
            throw OAuthServerException::invalidClient($this->_request('GET', $parameters));
        }
        if (isset($parameters['code_challenge']) && ($parameters['code_challenge_method'] ?? '') !== 'S256') {
            throw OAuthServerException::invalidRequest('code_challenge_method');
        }
        if (isset($parameters['code_challenge_method']) && !isset($parameters['code_challenge'])) {
            throw OAuthServerException::invalidRequest('code_challenge');
        }
        if (isset($parameters['response_mode']) && !in_array($parameters['response_mode'], ['query', 'form_post'], true)) {
            throw OAuthServerException::invalidRequest('response_mode');
        }
        if (isset($parameters['prompt']) && $parameters['prompt'] !== 'login') {
            throw OAuthServerException::invalidRequest('prompt');
        }
        if (isset($parameters['max_age']) || isset($parameters['request']) || isset($parameters['request_uri'])) {
            throw OAuthServerException::invalidRequest('request');
        }
        return $this->_server()->validateAuthorizationRequest($this->_request('GET', $parameters));
    }

    /**
     * Completes an already authenticated authorization request.
     * @public
     * @param AuthorizationRequestInterface $request Validated request.
     * @param Member $member Authenticated member.
     * @return ResponseInterface Redirect containing the authorization code.
     */
    public function CompleteAuthorization(AuthorizationRequestInterface $request, Member $member): ResponseInterface
    {
        $client = OidcClients::LoadByClientId($request->getClient()->getIdentifier());
        if (!$client || !$client->AllowsMember($member)) {
            throw OAuthServerException::accessDenied('The member is unavailable');
        }
        $request->setUser(new Identity($member));
        $request->setAuthorizationApproved(true);
        return $this->_server()->completeAuthorizationRequest($request, new Response());
    }

    /**
     * Exchanges an authorization code for OAuth and OpenID Connect tokens.
     * @public
     * @param array $parameters Form-encoded token parameters.
     * @param string $authorization Optional HTTP Basic credentials.
     * @return ResponseInterface Token response.
     */
    public function Token(array $parameters, string $authorization): ResponseInterface
    {
        foreach ($parameters as $name => $value) {
            if (!is_string($name) || !is_string($value) || strlen($value) > 8192) {
                throw OAuthServerException::invalidRequest('request');
            }
        }
        return $this->_server()->respondToAccessTokenRequest(
            $this->_request('POST', $parameters, $authorization),
            new Response()
        );
    }

    /**
     * Validates a bearer token and returns only the claims in its granted scopes.
     * @public
     * @param string $authorization Bearer authorization header.
     * @return array OpenID Connect user claims.
     */
    public function UserInfo(string $authorization): array
    {
        $server = new ResourceServer($this->_repositories, $this->_publicKey);
        $request = $server->validateAuthenticatedRequest($this->_request('GET', [], $authorization));
        $id = $request->getAttribute('oauth_user_id');
        $clientId = $request->getAttribute('oauth_client_id');
        $scopes = $request->getAttribute('oauth_scopes');
        if (!is_string($id) || !ctype_digit($id) || (int)$id < 1 || !is_string($clientId)
            || !is_array($scopes) || !in_array('openid', $scopes, true)) {
            throw OAuthServerException::accessDenied('The access token is not valid for user information');
        }
        $member = Members::LoadById((int)$id);
        $client = OidcClients::LoadByClientId($clientId);
        if (!$member || !$client || !$client->AllowsMember($member)) {
            throw OAuthServerException::accessDenied('The member is unavailable');
        }
        $identity = new Identity($member);
        $claims = ['sub' => $id] + (new ClaimExtractor())->extract($scopes, $identity->getClaims());
        if (in_array('groups', $scopes, true)) {
            $claims['groups'] = $client->GetMemberGroups($member);
        }
        return $claims;
    }

    /**
     * Builds a request-scoped authorization server.
     * @private
     * @ignore
     * @return AuthorizationServer Configured OAuth server.
     */
    private function _server(): AuthorizationServer
    {
        $response = new IdTokenResponse(
            $this->_repositories,
            new ClaimExtractor(),
            new StaticIssuerResolver($this->_issuer),
            $this->_jwk['kid']
        );
        $server = new AuthorizationServer(
            $this->_repositories,
            $this->_repositories,
            $this->_repositories,
            $this->_privateKey,
            $this->_encryptionKey,
            $response
        );
        $server->enableGrantType(
            new AuthCodeGrant($this->_repositories, $this->_repositories, new DateInterval('PT2M')),
            new DateInterval('PT10M')
        );
        return $server;
    }

    /**
     * Creates a PSR-7 request from already parsed framework parameters.
     * @private
     * @ignore
     * @param string $method HTTP method.
     * @param array $parameters Query or body parameters.
     * @param string $authorization Optional authorization header.
     * @return ServerRequest PSR-7 request.
     */
    private function _request(string $method, array $parameters, string $authorization = ''): ServerRequest
    {
        $request = new ServerRequest([], [], $this->_issuer, $method);
        if ($method === 'GET') {
            $request = $request->withQueryParams($parameters);
        } else {
            $request = $request->withParsedBody($parameters);
        }
        return $authorization !== '' ? $request->withHeader('Authorization', $authorization) : $request;
    }

    /**
     * Encodes a binary value as unpadded base64url.
     * @private
     * @static
     * @ignore
     * @param string $value Binary input.
     * @return string Encoded value.
     */
    private static function _base64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
