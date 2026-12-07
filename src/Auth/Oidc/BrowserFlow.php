<?php

namespace App\Modules\Auth\Oidc;

use App\Modules\Auth\Models\Member;
use App\Modules\Auth\Models\Members;
use App\Modules\Auth\Models\OidcClients;
use App\Modules\Auth\Models\Session;
use App\Modules\Auth\Module;
use Colibri\App;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

/**
 * Completes a browser authorization request with the shared Auth session or sends the browser to the Auth sign-in form.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends Object
 */
class BrowserFlow
{
    /**
     * Rate-limit window for authorization requests in seconds.
     * @const int
     */
    public const Lifetime = 600;

    /**
     * Provider and shared authorization state.
     * @var Provider
     * @private
     * @ignore
     */
    private Provider $_provider;

    /**
     * Issuer-specific key prefix.
     * @var string
     * @private
     * @ignore
     */
    private string $_prefix;

    /**
     * Creates a flow for the issuer provider.
     * @public
     * @param Provider $provider OAuth provider.
     */
    public function __construct(Provider $provider)
    {
        $this->_provider = $provider;
        $this->_prefix = 'oidc:' . substr(hash('sha256', $provider->Issuer()), 0, 20) . ':browser:';
    }

    /**
     * Validates a client request and completes it with the signed-in session or requests a new sign-in.
     * @public
     * @param array $parameters Authorization query parameters.
     * @param Session|null $session Signed-in Auth session of the browser.
     * @return array{stage: string, redirect: string, method?: string, fields?: array<string, string>, signout?: bool} Client response or sign-in redirect.
     * @throws OAuthServerException When the request is invalid or the member may not use the client.
     */
    public function Begin(array $parameters, ?Session $session = null): array
    {
        $this->_rate('start:' . $this->_provider->ClientAddress(), 100, self::Lifetime);
        $request = $this->_provider->ValidateAuthorization($parameters);

        $member = $session && $session->member ? Members::LoadByToken((string)$session->member) : null;
        if (!$member || $member->blocked) {
            return $this->_signIn($parameters, $session !== null);
        }
        if (($parameters['prompt'] ?? '') === 'login' || ($this->_requiresMfa($member) && !$session->mfa)) {
            return $this->_signIn($parameters, true);
        }
        $client = OidcClients::LoadByClientId((string)$parameters['client_id']);
        if (!$client || !$client->AllowsMember($member)) {
            $this->_provider->DenyAuthorization($request, $member);
        }
        return $this->_issue($parameters, $request, $member);
    }

    /**
     * Builds the Auth profile sign-in URL that returns to this authorization request.
     * @public
     * @param array $parameters Authorization query parameters.
     * @return string Profile sign-in URL.
     * @throws OAuthServerException When the profile host is not configured.
     */
    public function SignInUrl(array $parameters): string
    {
        $hosts = App::$config->Query('hosts.domains.' . Module::ProfileDomainKey, [])->AsArray();
        $host = is_array($hosts) ? ($hosts[0] ?? null) : $hosts;
        if (!is_string($host) || !preg_match('~\A[a-z0-9][a-z0-9._-]*\z~D', $host)) {
            throw OAuthServerException::serverError('The Auth profile host is not configured');
        }
        return 'https://' . $host . '/?oauth=' . rawurlencode(self::ReturnQuery($parameters));
    }

    /**
     * Returns the authorization query without parameters that would force another sign-in after returning.
     * @public
     * @static
     * @param array $parameters Authorization query parameters.
     * @return string URL-encoded query.
     */
    public static function ReturnQuery(array $parameters): string
    {
        unset($parameters['prompt'], $parameters['max_age']);
        return http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Returns a sign-in redirect and whether the current shared session must be signed out first.
     * @private
     * @ignore
     * @param array $parameters Authorization query parameters.
     * @param bool $signOut Whether the current session must be signed out.
     * @return array{stage: string, redirect: string, signout: bool} Sign-in redirect.
     */
    private function _signIn(array $parameters, bool $signOut): array
    {
        return ['stage' => 'login', 'redirect' => $this->SignInUrl($parameters), 'signout' => $signOut];
    }

    /**
     * Checks whether the issuer application requires a verified second factor for the member.
     * @private
     * @ignore
     * @param Member $member Signed-in member.
     * @return bool Whether MFA is required.
     */
    private function _requiresMfa(Member $member): bool
    {
        $params = $this->_provider->Application()->params;
        return (bool)($params?->askforemail && ($member->two_factor || $member->two_factor_application));
    }

    /**
     * Issues an authorization code for an authenticated member.
     * @private
     * @ignore
     * @param array $parameters Validated authorization parameters.
     * @param AuthorizationRequestInterface $request Validated library request.
     * @param Member $member Authenticated member.
     * @return array{stage: string, redirect: string, method?: string, fields?: array<string, string>} Completed authorization.
     */
    private function _issue(array $parameters, AuthorizationRequestInterface $request, Member $member): array
    {
        $response = $this->_provider->CompleteAuthorization($request, $member);
        $redirect = $response->getHeaderLine('Location');
        if ($response->getStatusCode() !== 302 || $redirect === '') {
            throw OAuthServerException::serverError('Authorization redirect is unavailable');
        }
        if (($parameters['response_mode'] ?? 'query') === 'form_post') {
            parse_str((string)parse_url($redirect, PHP_URL_QUERY), $query);
            $fields = [];
            foreach (['code', 'state'] as $name) {
                if (isset($query[$name]) && is_string($query[$name])) {
                    $fields[$name] = $query[$name];
                }
            }
            if (!isset($fields['code'])) {
                throw OAuthServerException::serverError('Authorization redirect is unavailable');
            }
            return [
                'stage' => 'complete',
                'redirect' => (string)$parameters['redirect_uri'],
                'method' => 'post',
                'fields' => $fields
            ];
        }
        return ['stage' => 'complete', 'redirect' => $redirect];
    }

    /**
     * Applies a fixed-window rate limit without storing raw addresses or logins.
     * @private
     * @ignore
     * @param string $identity Rate-limit identity.
     * @param int $limit Maximum attempts in the window.
     * @param int $window Window size in seconds.
     * @return void
     */
    private function _rate(string $identity, int $limit, int $window): void
    {
        $key = $this->_prefix . 'rate:' . $this->_provider->Fingerprint($identity) . ':' . intdiv(time(), $window);
        $cache = $this->_provider->Cache();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if ($cache->add($key, 1, $window + 1)) {
                return;
            }
            if ($cache->getResultCode() !== \Memcached::RES_NOTSTORED) {
                throw OAuthServerException::serverError('Authorization state is unavailable');
            }
            $count = $cache->increment($key, 1);
            if ($count !== false) {
                if ($count > $limit) {
                    throw new OAuthServerException('Too many authentication attempts', 3, 'slow_down', 429);
                }
                return;
            }
            if ($cache->getResultCode() !== \Memcached::RES_NOTFOUND) {
                throw OAuthServerException::serverError('Authorization state is unavailable');
            }
        }
        throw OAuthServerException::serverError('Authorization state is unavailable');
    }
}
