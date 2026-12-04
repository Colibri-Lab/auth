<?php

namespace App\Modules\Auth\Oidc;

use App\Modules\Auth\Models\Confirmation;
use App\Modules\Auth\Models\Confirmations;
use App\Modules\Auth\Models\Member;
use App\Modules\Auth\Models\Members;
use App\Modules\Auth\Models\OidcClients;
use Colibri\App;
use Colibri\Common\TwoFactorHelper;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Authenticates a browser-bound authorization request independently of Auth sessions.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends Object
 */
class BrowserFlow
{
    /**
     * Maximum lifetime of an authorization interaction in seconds.
     * @const int
     */
    public const Lifetime = 600;

    /**
     * Dummy hash used when a login does not identify a member.
     * @const string
     */
    private const DummyHash = '$argon2id$v=19$m=65536,t=4,p=1$bDdaUThRMHh4YzFORXVYWA$6GJXKAqehclsg0N7xKVbpF9af3HD4E0FYwLacIr0ADU';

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
     * Creates a flow for the configured provider.
     * @public
     * @param Provider $provider OAuth provider.
     */
    public function __construct(Provider $provider)
    {
        $this->_provider = $provider;
        $this->_prefix = 'oidc:' . substr(hash('sha256', $provider->Issuer()), 0, 20) . ':browser:';
    }

    /**
     * Validates a client request and binds it to a new browser cookie.
     * @public
     * @param array $parameters Authorization query parameters.
     * @return array{transaction: string, cookie: string} Browser transaction and cookie value.
     */
    public function Begin(array $parameters): array
    {
        $this->_rate('start:' . $this->_provider->ClientAddress(), 100, self::Lifetime);
        $this->_provider->ValidateAuthorization($parameters);

        $transaction = bin2hex(random_bytes(24));
        $cookie = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $state = [
            'parameters' => $parameters,
            'cookie' => $this->_provider->Fingerprint($cookie),
            'expires' => time() + self::Lifetime,
            'phase' => 'password'
        ];
        if (!$this->_provider->Cache()->add($this->_stateKey($transaction), $state, self::Lifetime)) {
            throw OAuthServerException::serverError('Authorization state is unavailable');
        }
        return ['transaction' => $transaction, 'cookie' => $cookie];
    }

    /**
     * Returns the host-only cookie name for one authorization interaction.
     * @public
     * @static
     * @param string $transaction Transaction identifier.
     * @return string Cookie name.
     */
    public static function CookieName(string $transaction): string
    {
        if (!preg_match('/\A[a-f0-9]{48}\z/D', $transaction)) {
            throw OAuthServerException::invalidRequest('transaction');
        }
        return '__Host-oidc-' . $transaction;
    }

    /**
     * Verifies one login factor and advances or completes the authorization.
     * @public
     * @param string $transaction Browser transaction identifier.
     * @param string $cookie Host-only cookie value.
     * @param array $input Credentials for the current phase.
     * @return array{stage: string, redirect?: string, method?: string, fields?: array<string, string>} Next phase or client redirect.
     */
    public function Authenticate(string $transaction, string $cookie, array $input): array
    {
        self::CookieName($transaction);
        if (!preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $cookie)) {
            throw OAuthServerException::invalidRequest('transaction');
        }
        $this->_rate('attempt-ip:' . $this->_provider->ClientAddress(), 80, 900);
        $lock = $this->_prefix . 'lock:' . $transaction;
        if (!$this->_provider->Cache()->add($lock, 1, self::Lifetime)) {
            if ($this->_provider->Cache()->getResultCode() === \Memcached::RES_NOTSTORED) {
                throw new OAuthServerException('An authentication request is already in progress', 3, 'invalid_request', 409);
            }
            throw OAuthServerException::serverError('Authorization state is unavailable');
        }

        try {
            $state = $this->_load($transaction, $cookie);
            $this->_rate('attempt-transaction:' . $transaction, 10, self::Lifetime);
            if ($state['phase'] === 'password') {
                $member = $this->_password($input, $state);
                $state['member'] = $member->id;
                $state['fingerprint'] = $this->_memberFingerprint($member);
                if ($member->two_factor_application) {
                    $state['phase'] = 'totp';
                } elseif ($member->two_factor) {
                    $state = $this->_email($transaction, $state, $member);
                } else {
                    return $this->_complete($transaction, $state, $member);
                }
            } else {
                $member = $this->_currentMember($state);
                $this->_rate('attempt-member:' . $member->id, 10, 900);
                $code = $input['code'] ?? null;
                if (!is_string($code) || !preg_match('/\A[0-9]{6}\z/D', $code)) {
                    throw OAuthServerException::invalidCredentials();
                }
                if ($state['phase'] === 'totp') {
                    if (!TwoFactorHelper::Verify((string)$member->two_factor_application, $code)) {
                        throw OAuthServerException::invalidCredentials();
                    }
                    $this->_consumeTotp($member, $code);
                    if ($member->two_factor) {
                        $state = $this->_email($transaction, $state, $member);
                    }
                    if (!$member->two_factor) {
                        return $this->_complete($transaction, $state, $member);
                    }
                } elseif ($state['phase'] === 'email') {
                    $expected = $state['email_hash'] ?? '';
                    $actual = $this->_provider->Fingerprint($transaction . ':' . $code);
                    if (($state['email_expires'] ?? 0) <= time()
                        || !is_string($expected)
                        || !hash_equals($expected, $actual)) {
                        throw OAuthServerException::invalidCredentials();
                    }
                    return $this->_complete($transaction, $state, $member);
                } else {
                    throw OAuthServerException::invalidRequest('transaction');
                }
            }

            $this->_save($transaction, $state);
            return ['stage' => $state['phase']];
        } finally {
            if (!$this->_provider->Cache()->delete($lock)
                && $this->_provider->Cache()->getResultCode() !== \Memcached::RES_NOTFOUND) {
                throw OAuthServerException::serverError('Authorization state is unavailable');
            }
        }
    }

    /**
     * Checks the submitted password and current application access.
     * @private
     * @ignore
     * @param array $input Browser credentials.
     * @param array $state Authorization transaction.
     * @return Member Authenticated member.
     */
    private function _password(array $input, array $state): Member
    {
        $login = $input['login'] ?? null;
        $password = $input['password'] ?? null;
        if (!is_string($login) || trim($login) === '' || strlen($login) > 256
            || !is_string($password) || $password === '' || strlen($password) > 4096) {
            throw OAuthServerException::invalidCredentials();
        }
        $this->_rate('attempt-login:' . mb_strtolower(trim($login)), 10, 900);
        $member = Members::LoadByLogin($login) ?? Members::LoadByEmail($login) ?? Members::LoadByPhone($login);
        if (!$member) {
            password_verify($password, self::DummyHash);
            throw OAuthServerException::invalidCredentials();
        }
        $valid = $member->Authorize($password);
        $client = OidcClients::LoadByClientId($state['parameters']['client_id']);
        if (!$valid || !$client || !$client->AllowsMember($member)) {
            throw OAuthServerException::invalidCredentials();
        }
        return $member;
    }

    /**
     * Rechecks member status, credentials, MFA configuration and application role.
     * @private
     * @ignore
     * @param array $state Authorization transaction.
     * @return Member Current authorized member.
     */
    private function _currentMember(array $state): Member
    {
        $member = Members::LoadById((int)($state['member'] ?? 0));
        $client = OidcClients::LoadByClientId($state['parameters']['client_id']);
        if (!$member || !$client || !$client->AllowsMember($member)
            || !is_string($state['fingerprint'] ?? null)
            || !hash_equals($state['fingerprint'], $this->_memberFingerprint($member))) {
            throw OAuthServerException::accessDenied('Authentication must be started again');
        }
        return $member;
    }

    /**
     * Fingerprints security-sensitive member state without storing its values.
     * @private
     * @ignore
     * @param Member $member Member being authenticated.
     * @return string Fingerprint of the current credentials and factors.
     */
    private function _memberFingerprint(Member $member): string
    {
        return $this->_provider->Fingerprint(json_encode([
            $member->token,
            $member->password,
            $member->email,
            $member->email_confirmed,
            $member->two_factor,
            $member->two_factor_application
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Sends a transaction-specific email code using the configured SMTP service.
     * @private
     * @ignore
     * @param string $transaction Transaction identifier.
     * @param array $state Authorization transaction.
     * @param Member $member Member receiving the code.
     * @return array Updated transaction.
     */
    private function _email(string $transaction, array $state, Member $member): array
    {
        if (!filter_var($member->email, FILTER_VALIDATE_EMAIL)) {
            throw OAuthServerException::serverError('Email authentication is unavailable');
        }
        $tools = App::$moduleManager->{'tools'};
        if (!$tools) {
            throw OAuthServerException::serverError('Email authentication is unavailable');
        }
        $smtp = $tools->Config('smtp', [])->ToArray();
        if (
            ($smtp['enabled'] ?? false) !== true
            || !is_string($smtp['host'] ?? null)
            || trim($smtp['host']) === ''
            || !in_array(strtolower((string)($smtp['secure'] ?? '')), ['tls', 'ssl'], true)
        ) {
            throw OAuthServerException::serverError('Email authentication is unavailable');
        }
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $confirmation = Confirmations::LoadEmpty();
        $confirmation->property = Confirmation::PropertyLogin;
        $confirmation->member = $member->token;
        $confirmation->code = $code;
        if (!$confirmation->Send()) {
            throw OAuthServerException::serverError('Email authentication is unavailable');
        }
        $state['phase'] = 'email';
        $state['email_hash'] = $this->_provider->Fingerprint($transaction . ':' . $code);
        $state['email_expires'] = min($state['expires'], time() + 300);
        return $state;
    }

    /**
     * Prevents one TOTP value from completing multiple OAuth interactions.
     * @private
     * @ignore
     * @param Member $member Authenticated member.
     * @param string $code Verified TOTP value.
     * @return void
     */
    private function _consumeTotp(Member $member, string $code): void
    {
        $key = $this->_prefix . 'totp:' . $this->_provider->Fingerprint($member->id . ':' . $code);
        if (!$this->_provider->Cache()->add($key, 1, 90)) {
            if ($this->_provider->Cache()->getResultCode() === \Memcached::RES_NOTSTORED) {
                throw OAuthServerException::invalidCredentials();
            }
            throw OAuthServerException::serverError('Authorization state is unavailable');
        }
    }

    /**
     * Consumes the interaction before issuing a code to the registered redirect.
     * @private
     * @ignore
     * @param string $transaction Transaction identifier.
     * @param array $state Authorization transaction.
     * @param Member $member Authenticated member.
     * @return array{stage: string, redirect: string, method?: string, fields?: array<string, string>} Completed authorization.
     */
    private function _complete(string $transaction, array $state, Member $member): array
    {
        $request = $this->_provider->ValidateAuthorization($state['parameters']);
        if (!$this->_provider->Cache()->delete($this->_stateKey($transaction))) {
            if ($this->_provider->Cache()->getResultCode() === \Memcached::RES_NOTFOUND) {
                throw OAuthServerException::invalidRequest('transaction');
            }
            throw OAuthServerException::serverError('Authorization state is unavailable');
        }
        $response = $this->_provider->CompleteAuthorization($request, $member);
        $redirect = $response->getHeaderLine('Location');
        if ($response->getStatusCode() !== 302 || $redirect === '') {
            throw OAuthServerException::serverError('Authorization redirect is unavailable');
        }
        if (($state['parameters']['response_mode'] ?? 'query') === 'form_post') {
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
                'redirect' => (string)$state['parameters']['redirect_uri'],
                'method' => 'post',
                'fields' => $fields
            ];
        }
        return ['stage' => 'complete', 'redirect' => $redirect];
    }

    /**
     * Loads and verifies a browser-bound transaction.
     * @private
     * @ignore
     * @param string $transaction Transaction identifier.
     * @param string $cookie Browser cookie.
     * @return array Valid transaction state.
     */
    private function _load(string $transaction, string $cookie): array
    {
        $state = $this->_provider->Cache()->get($this->_stateKey($transaction));
        if ($state === false && $this->_provider->Cache()->getResultCode() !== \Memcached::RES_NOTFOUND) {
            throw OAuthServerException::serverError('Authorization state is unavailable');
        }
        if (!is_array($state) || !is_string($state['cookie'] ?? null)
            || !hash_equals($state['cookie'], $this->_provider->Fingerprint($cookie))
            || ($state['expires'] ?? 0) <= time()) {
            throw OAuthServerException::invalidRequest('transaction');
        }
        return $state;
    }

    /**
     * Stores an updated transaction without extending its original lifetime.
     * @private
     * @ignore
     * @param string $transaction Transaction identifier.
     * @param array $state Transaction state.
     * @return void
     */
    private function _save(string $transaction, array $state): void
    {
        $ttl = $state['expires'] - time();
        if ($ttl <= 0) {
            throw OAuthServerException::invalidRequest('transaction');
        }
        if (!$this->_provider->Cache()->set($this->_stateKey($transaction), $state, $ttl)) {
            throw OAuthServerException::serverError('Authorization state is unavailable');
        }
    }

    /**
     * Returns a cache key for one transaction.
     * @private
     * @ignore
     * @param string $transaction Transaction identifier.
     * @return string Cache key.
     */
    private function _stateKey(string $transaction): string
    {
        return $this->_prefix . 'state:' . $transaction;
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
