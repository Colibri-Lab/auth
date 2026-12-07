<?php

namespace App\Modules\Auth\Tests\Security;

use App\Modules\Auth\Models\Application;
use App\Modules\Auth\Models\Applications;
use App\Modules\Auth\Models\Member;
use App\Modules\Auth\Models\Members;
use App\Modules\Auth\Models\OidcClient;
use App\Modules\Auth\Models\OidcClients;
use App\Modules\Auth\Models\Sessions;
use App\Modules\Auth\Module as AuthModule;
use App\Modules\Manage\Controllers\LookupController;
use App\Modules\Security\Models\User;
use App\Modules\Security\Models\UserRoles;
use App\Modules\Security\Models\Users;
use App\Modules\Security\Module as SecurityModule;
use App\Modules\Tools\Models\Notice;
use App\Modules\Tools\Models\Notices;
use Colibri\App;
use Colibri\Common\TwoFactorHelper;
use Colibri\Data\Storages\Models\DataRow;
use Colibri\Exceptions\BadRequestException;
use Colibri\Exceptions\PermissionDeniedException;
use Colibri\Web\Request;
use Colibri\Web\RequestCollection;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Laminas\Diactoros\ServerRequest;
use RuntimeException;

require_once __DIR__ . '/RoleFixtures.php';

/**
 * Exercises OAuth and OpenID Connect through an isolated HTTPS deployment.
 * @class
 * @memberof App\Modules\Auth\Tests\Security
 * @extends Object
 */
class OidcRegression
{
    /**
     * Secret-free test results.
     * @var array
     * @private
     * @ignore
     */
    private array $_checks = [];

    /**
     * Unique fixture namespace.
     * @var string
     * @private
     * @ignore
     */
    private string $_runId;

    /**
     * Configured HTTPS issuer.
     * @var string
     * @private
     * @ignore
     */
    private string $_issuer;

    /**
     * Disposable Auth application.
     * @var Application|null
     * @private
     * @ignore
     */
    private ?Application $_application = null;

    /**
     * Disposable Auth member.
     * @var Member|null
     * @private
     * @ignore
     */
    private ?Member $_member = null;

    /**
     * Disposable administrative user.
     * @var User|null
     * @private
     * @ignore
     */
    private ?User $_admin = null;

    /**
     * Disposable client registration.
     * @var OidcClient|null
     * @private
     * @ignore
     */
    private ?OidcClient $_client = null;

    /**
     * Disposable email template used by the isolated mail-sink test.
     * @var Notice|null
     * @private
     * @ignore
     */
    private ?Notice $_notice = null;

    /**
     * Fixture member password.
     * @var string
     * @private
     * @ignore
     */
    private string $_password;

    /**
     * Fixture client secret.
     * @var string
     * @private
     * @ignore
     */
    private string $_clientSecret;

    /**
     * Fixture callback URL.
     * @var string
     * @private
     * @ignore
     */
    private string $_redirect = 'https://oauth-test.example.invalid/users/auth/openid_connect/callback';

    /**
     * Original CLI request.
     * @var Request
     * @private
     * @ignore
     */
    private Request $_originalRequest;

    /**
     * Original CLI domain.
     * @var string|null
     * @private
     * @ignore
     */
    private ?string $_originalDomain;

    /**
     * Origin of the Auth profile site that hosts the sign-in form.
     * @var string
     * @private
     * @ignore
     */
    private string $_loginOrigin;

    /**
     * Issuer of another OAuth application that must not accept the fixture client.
     * @var string
     * @private
     * @ignore
     */
    private string $_foreignIssuer;

    /**
     * Second OAuth application fixture.
     * @var Application|null
     * @private
     * @ignore
     */
    private ?Application $_foreign = null;

    /**
     * Temporary shared role bindings for the fixture applications.
     * @var RoleFixtures
     * @private
     * @ignore
     */
    private RoleFixtures $_roleFixtures;

    /**
     * Creates a suite with random fixture credentials.
     * @public
     */
    public function __construct()
    {
        $this->_runId = 'oidc-test-' . bin2hex(random_bytes(12));
        $this->_roleFixtures = new RoleFixtures();
        $this->_password = 'Aa9!-' . bin2hex(random_bytes(20));
        $this->_issuer = $this->_applicationOrigin($this->_runId);
        $this->_foreignIssuer = $this->_applicationOrigin($this->_runId . '-foreign');
        $profile = App::$config->Query('hosts.domains.' . AuthModule::ProfileDomainKey, [])->AsArray()[0] ?? null;
        if (!is_string($profile) || !preg_match('/\A[a-z0-9][a-z0-9.-]*\z/iD', $profile)) {
            throw new RuntimeException('A concrete Auth profile host is required');
        }
        $this->_loginOrigin = 'https://' . strtolower($profile);
        $this->_originalRequest = App::$request;
        $this->_originalDomain = App::$domainKey;
    }

    /**
     * Builds the issuer origin of an application from the wildcard Auth host pattern.
     * @private
     * @ignore
     * @param string $key Application key.
     * @return string Issuer origin.
     */
    private function _applicationOrigin(string $key): string
    {
        foreach (App::$config->Query('hosts.domains.auth', [])->AsArray() as $pattern) {
            if (is_string($pattern) && substr_count($pattern, '*') === 1) {
                return 'https://' . strtolower(str_replace('*', $key, $pattern));
            }
        }
        throw new RuntimeException('A wildcard Auth application host pattern is required');
    }

    /**
     * Runs the suite and removes only its disposable records.
     * @public
     * @return array Machine-readable report.
     */
    public function Run(): array
    {
        try {
            $this->_prepare();
            $this->_protocol();
            $this->_sharedSession();
            $this->_concurrentExchange();
            if (getenv('AUTH_SECURITY_TESTS_OIDC_EXPECT_MAIL_DISABLED') === '1') {
                $this->_disabledMail();
            }
            $mailbox = getenv('AUTH_SECURITY_TESTS_OIDC_EMAIL_MAILBOX');
            if (is_string($mailbox) && $mailbox !== '') {
                $this->_emailFactors($mailbox);
            }
            if (getenv('AUTH_SECURITY_TESTS_OIDC_SLOW') === '1') {
                $this->_expiration();
            }
            $this->_revocation();
        } finally {
            $this->_cleanup();
        }

        return [
            'origin' => $this->_issuer,
            'run_id' => $this->_runId,
            'cleanup' => 'complete',
            'passed' => count(array_filter($this->_checks, static fn(array $check): bool => $check['passed'])),
            'failed' => count(array_filter($this->_checks, static fn(array $check): bool => !$check['passed'])),
            'checks' => $this->_checks
        ];
    }

    /**
     * Creates an administrator, application, member and disabled client.
     * @private
     * @ignore
     * @return void
     */
    private function _prepare(): void
    {
        $role = UserRoles::LoadByName('Administrator');
        if (!$role || !App::$moduleManager->{'security'}) {
            throw new RuntimeException('An isolated Security module and administrator role are required');
        }
        $this->_admin = Users::LoadEmpty();
        $this->_admin->login = $this->_runId;
        $adminPassword = 'Aa9!-' . bin2hex(random_bytes(20));
        $this->_admin->password = $adminPassword;
        $this->_admin->fio = ['lastName' => 'Fixture', 'firstName' => 'OAuth', 'patronymic' => ''];
        $this->_admin->avatar = '{}';
        $this->_admin->permissions = '[]';
        $this->_admin->settings = '{"logged": 0}';
        $this->_admin->role = $role;
        $this->_save($this->_admin);
        if (!SecurityModule::Instance()->Login($this->_runId, $adminPassword)) {
            throw new RuntimeException('Cannot initialize the fixture administrator');
        }

        $this->_application = Applications::LoadEmpty();
        $this->_application->key = $this->_runId;
        $this->_application->token = bin2hex(random_bytes(16));
        $this->_application->params = [
            'askforemail' => true,
            'askforphone' => true,
            'livetime' => 3600,
            'multilogin' => true,
            'defaultrole' => 'user',
            'domains' => [['pattern' => parse_url($this->_issuer, PHP_URL_HOST)]]
        ];
        $this->_application->native = true;
        $this->_application->oauth = false;
        $this->_save($this->_application);

        $this->_foreign = Applications::LoadEmpty();
        $this->_foreign->key = $this->_runId . '-foreign';
        $this->_foreign->token = bin2hex(random_bytes(16));
        $this->_foreign->params = $this->_application->params->ToArray();
        $this->_foreign->native = false;
        $this->_foreign->oauth = true;
        $this->_save($this->_foreign);
        $this->_roleFixtures->Bind($this->_application, 'user', 'Fixture user', 1);
        $this->_roleFixtures->Bind($this->_foreign, 'user', 'Fixture user', 1);

        $email = $this->_runId . '@example.invalid';
        $this->_member = Members::Register($email, $email, '+997' . random_int(1000000000, 9999999999), $this->_password);
        $this->_member->first_name = 'OAuth';
        $this->_member->last_name = 'Fixture';
        $this->_member->role = 'user';
        $this->_member->email_confirmed = true;
        $this->_member->phone_confirmed = false;
        $this->_member->blocked = false;
        $this->_member->two_factor = false;
        $this->_save($this->_member);

        $hosts = App::$config->Query('hosts.domains.manage')->ToArray();
        $host = $hosts[0] ?? null;
        if (!is_string($host) || !preg_match('/\A[a-z0-9][a-z0-9._-]*\z/iD', $host)) {
            throw new RuntimeException('A concrete management host is required');
        }
        $request = new ServerRequest([], [], 'https://' . $host . '/', 'POST');
        App::$request = new Request($request->withHeader('Origin', 'https://' . $host));
        App::$domainKey = 'manage';

        $this->_client = OidcClients::LoadEmpty();
        $this->_client->name = $this->_runId;
        $this->_client->application = $this->_application;
        $this->_client->redirect_uri = $this->_redirect;
        $this->_client->enabled = false;
        try {
            $this->_client->Save(true);
            $this->_check('client-requires-oauth-application', false);
        } catch (BadRequestException $exception) {
            $this->_check('client-requires-oauth-application', true);
        }
        $this->_application->oauth = true;
        $this->_save($this->_application);
        $this->_save($this->_client);
        $this->_client->enabled = true;
        try {
            $this->_client->Save(true);
            $this->_check('client-without-secret-cannot-be-enabled', false);
        } catch (BadRequestException $exception) {
            $this->_check('client-without-secret-cannot-be-enabled', true);
        }
        $this->_client->enabled = false;
        $this->_clientSecret = $this->_client->RotateSecret();
        $this->_client->enabled = true;
        $this->_save($this->_client);

        $originalId = $this->_client->client_id;
        $this->_client->client_id = str_repeat('f', 64);
        try {
            $this->_client->Save(true);
            $this->_check('client-id-immutable', false);
        } catch (BadRequestException $exception) {
            $this->_check('client-id-immutable', true);
        } finally {
            $this->_client->client_id = $originalId;
        }
        try {
            $this->_client->secret_hash = 'client-supplied-value';
            $this->_check('client-secret-cannot-be-supplied', false);
        } catch (PermissionDeniedException $exception) {
            $this->_check('client-secret-cannot-be-supplied', true);
        }
        $this->_lookups();
    }

    /**
     * Checks administrative lookup values and confidentiality through the actual lookup controller.
     * @private
     * @ignore
     * @return void
     */
    private function _lookups(): void
    {
        $controller = new LookupController();
        $get = new RequestCollection();
        $options = new RequestCollection([
            'lookup' => ['storage' => [
                'module' => 'Auth',
                'name' => 'applications',
                'select' => 'key',
                'title' => 'key',
                'value' => 'id',
                'order' => 'key'
            ]],
            'term' => $this->_runId
        ]);
        $applications = $controller->Get($get, $options, null);
        $found = false;
        foreach ($applications->result as $row) {
            if (($row['id'] ?? null) == $this->_application->id
                && ($row['key'] ?? null) === $this->_application->key) {
                $found = true;
            }
        }
        $this->_check('application-selector-returns-key-and-id', $found);

        $options = new RequestCollection([
            'lookup' => ['storage' => [
                'module' => 'Auth',
                'name' => 'oidc_clients',
                'select' => 'secret_hash',
                'title' => 'secret_hash',
                'value' => 'id',
                'order' => 'id'
            ]],
            'selected' => $this->_client->id,
            'term' => ''
        ]);
        $clients = $controller->Get($get, $options, null);
        $found = false;
        $hidden = true;
        foreach ($clients->result as $row) {
            if (($row['id'] ?? null) == $this->_client->id) {
                $found = true;
                $hidden = $hidden && !isset($row['secret_hash']);
            }
        }
        $this->_check('generic-lookup-hides-client-secret', $found && $hidden);
    }

    /**
     * Verifies discovery, issuer binding, native sign-in, PKCE, tokens and one-use codes.
     * @private
     * @ignore
     * @return void
     */
    private function _protocol(): void
    {
        $discovery = $this->_request('GET', '/.well-known/openid-configuration');
        $this->_require('discovery', $discovery['status'] === 200 && ($discovery['body']['issuer'] ?? null) === $this->_issuer);
        $jwks = $this->_request('GET', '/oauth/jwks');
        $this->_require('jwks-public-only', $jwks['status'] === 200
            && isset($jwks['body']['keys'][0]['n']) && !isset($jwks['body']['keys'][0]['d']));
        $foreignDiscovery = $this->_request('GET', $this->_foreignIssuer . '/.well-known/openid-configuration');
        $this->_check('each-application-host-has-own-issuer', $foreignDiscovery['status'] === 200
            && ($foreignDiscovery['body']['issuer'] ?? null) === $this->_foreignIssuer);
        $this->_check('client-secret-not-serialized', !array_key_exists('secret_hash', $this->_client->ToArray(true))
            && $this->_client->VerifySecret($this->_clientSecret)
            && !$this->_client->VerifySecret('not-the-client-secret')
            && OidcClients::LoadById($this->_client->id)->VerifySecret($this->_clientSecret));

        $invalid = $this->_authorize(['redirect_uri' => 'https://unregistered.example.invalid/callback']);
        $this->_check('unregistered-redirect-rejected', $invalid['status'] >= 400 && $invalid['status'] < 500);
        $invalid = $this->_authorize(['code_challenge_method' => 'plain']);
        $this->_check('plain-pkce-rejected', $invalid['status'] >= 400 && $invalid['status'] < 500);
        $foreign = $this->_sessionAuthorize([], [], $this->_foreignIssuer);
        $this->_check('client-of-another-application-rejected', $foreign['response']['status'] >= 400
            && $foreign['response']['status'] < 500 && !$foreign['code'] && !$foreign['login']);

        $guest = $this->_sessionAuthorize(['prompt' => 'login'], []);
        parse_str((string)parse_url($guest['response']['headers']['location'] ?? '', PHP_URL_QUERY), $query);
        parse_str((string)($query['oauth'] ?? ''), $returned);
        $this->_require('guest-redirected-to-profile-sign-in', $guest['login']
            && ($returned['client_id'] ?? null) === $this->_client->client_id
            && ($returned['state'] ?? null) === $guest['flow']['state']
            && !isset($returned['prompt']));
        $settings = $this->_request('GET', $this->_loginOrigin . '/modules/auth/profile/settings.json?' . http_build_query([
            'oauth' => $query['oauth']
        ]));
        $oauth = $settings['body']['oauth'] ?? [];
        $this->_check('profile-resolves-client-application', $settings['status'] === 200
            && ($oauth['key'] ?? null) === $this->_application->key
            && ($oauth['token'] ?? null) === $this->_application->token
            && ($oauth['domain'] ?? null) === $this->_issuer
            && ($oauth['authorize'] ?? null) === $this->_issuer . '/oauth/authorize?' . $query['oauth']);
        $tampered = $this->_request('GET', $this->_loginOrigin . '/modules/auth/profile/settings.json?' . http_build_query([
            'oauth' => http_build_query(['client_id' => $this->_client->client_id, 'redirect_uri' => 'https://attacker.example.invalid/'])
        ]));
        $this->_check('profile-rejects-unregistered-return', $tampered['status'] === 200
            && isset($tampered['body']['token']) && !isset($tampered['body']['oauth']));

        $wrongPassword = $this->_signIn('wrong-password');
        $this->_check('native-wrong-password-rejected', $wrongPassword['status'] !== 200 && $wrongPassword['jwt'] === null);
        $login = $this->_signIn();
        $this->_require('native-sign-in', $login['status'] === 200 && $login['jwt'] !== null);
        $this->_check('session-cookie-domain', $login['domain'] === $this->_cookieDomain());
        $cookie = ['Cookie: cc-jwt=' . $login['jwt']];
        $reuse = $this->_sessionAuthorize([], $cookie);
        $this->_require('native-session-authorizes-without-password', $reuse['code'] !== null);
        $flow = $reuse['flow'];
        $code = $reuse['code'];

        $wrongVerifier = $this->_token($flow, $code, ['code_verifier' => str_repeat('a', 43)]);
        $this->_check('incorrect-pkce-rejected', ($wrongVerifier['body']['error'] ?? null) === 'invalid_grant');
        $wrongSecret = $this->_token($flow, $code, ['client_secret' => 'incorrect']);
        $this->_check('incorrect-client-secret-rejected', ($wrongSecret['body']['error'] ?? null) === 'invalid_client');
        $foreignToken = $this->_request('POST', $this->_foreignIssuer . '/oauth/token', http_build_query($this->_tokenParameters($flow, $code)), [
            'Content-Type: application/x-www-form-urlencoded'
        ]);
        $this->_check('code-cannot-be-exchanged-on-another-issuer', ($foreignToken['body']['error'] ?? null) === 'invalid_client');
        $token = $this->_token($flow, $code);
        $this->_require('authorization-code-exchange', $token['status'] === 200
            && isset($token['body']['id_token'], $token['body']['access_token']));
        $claims = JWT::decode($token['body']['id_token'], JWK::parseKeySet($jwks['body']));
        $audience = (array)$claims->aud;
        $this->_check('signed-id-token-claims', $claims->iss === $this->_issuer
            && (string)$claims->sub === (string)$this->_member->id
            && in_array($this->_client->client_id, $audience, true)
            && $claims->nonce === $flow['nonce']
            && !isset($claims->groups));
        $this->_check('token-lifetime', ($token['body']['expires_in'] ?? 0) >= 598
            && $token['body']['expires_in'] <= 600
            && $claims->exp - $claims->iat >= 598
            && $claims->exp - $claims->iat <= 600);
        $bearer = ['Authorization: Bearer ' . $token['body']['access_token']];
        $userinfo = $this->_request('GET', '/oauth/userinfo', [], $bearer);
        $this->_check('userinfo-scope-and-subject', $userinfo['status'] === 200
            && ($userinfo['body']['sub'] ?? null) === (string)$this->_member->id
            && ($userinfo['body']['email'] ?? null) === $this->_member->email);
        $foreignUserinfo = $this->_request('GET', $this->_foreignIssuer . '/oauth/userinfo', [], $bearer);
        $this->_check('access-token-bound-to-issuer', $foreignUserinfo['status'] >= 400 && $foreignUserinfo['status'] < 500);
        $this->_member->blocked = true;
        $this->_save($this->_member);
        $userinfo = $this->_request('GET', '/oauth/userinfo', [], $bearer);
        $this->_check('blocked-member-cannot-use-access-token', ($userinfo['body']['error'] ?? null) === 'access_denied');
        $this->_member->blocked = false;
        $this->_save($this->_member);
        $this->_member->role = [];
        $this->_save($this->_member);
        $userinfo = $this->_request('GET', '/oauth/userinfo', [], $bearer);
        $this->_check('member-without-application-role-cannot-use-access-token',
            ($userinfo['body']['error'] ?? null) === 'access_denied');
        $this->_member->role = 'user';
        $this->_save($this->_member);
        $this->_client->enabled = false;
        $this->_save($this->_client);
        $userinfo = $this->_request('GET', '/oauth/userinfo', [], $bearer);
        $this->_check('disabled-client-cannot-use-access-token',
            ($userinfo['body']['error'] ?? null) === 'access_denied');
        $this->_client->enabled = true;
        $this->_save($this->_client);
        $replay = $this->_token($flow, $code);
        $this->_check('authorization-code-single-use', ($replay['body']['error'] ?? null) === 'invalid_grant');

        $invalid = $this->_authorize(['response_mode' => 'fragment'], $cookie);
        $this->_check('unsupported-response-mode-rejected', $invalid['status'] >= 400 && $invalid['status'] < 500);
        $form = $this->_sessionAuthorize([
            'scope' => 'openid profile email groups',
            'response_mode' => 'form_post',
            'x-client-SKU' => 'ID_NET10_0',
            'x-client-ver' => '8.19.2.0'
        ], $cookie);
        $raw = $form['response']['raw'];
        $this->_require('form-post-response', $form['response']['status'] === 200
            && str_starts_with($form['response']['headers']['content-type'] ?? '', 'text/html')
            && str_contains($raw, 'action="' . htmlspecialchars($this->_redirect, ENT_QUOTES) . '"')
            && str_contains($raw, 'value="' . $form['flow']['state'] . '"')
            && str_contains($form['response']['headers']['content-security-policy'] ?? '', 'form-action ')
            && preg_match('/name="code" value="([^"]+)"/', $raw, $match) === 1);
        $parameters = $this->_tokenParameters($form['flow'], html_entity_decode($match[1], ENT_QUOTES));
        unset($parameters['client_id'], $parameters['client_secret']);
        $basic = base64_encode($this->_client->client_id . ':' . $this->_clientSecret);
        $token = $this->_request('POST', '/oauth/token', http_build_query($parameters), [
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Basic ' . $basic
        ]);
        $this->_check('client-secret-basic', $token['status'] === 200 && isset($token['body']['id_token']));
        $claims = JWT::decode($token['body']['id_token'], JWK::parseKeySet($jwks['body']));
        $userinfo = $this->_request('GET', '/oauth/userinfo', [], ['Authorization: Bearer ' . $token['body']['access_token']]);
        $this->_check('groups-claim-lists-application-roles', ($claims->groups ?? null) === ['user']
            && ($userinfo['body']['groups'] ?? null) === ['user']
            && in_array('groups', $discovery['body']['scopes_supported'] ?? [], true)
            && in_array('form_post', $discovery['body']['response_modes_supported'] ?? [], true));
    }

    /**
     * Verifies how authorization treats the shared native session.
     * @private
     * @ignore
     * @return void
     */
    private function _sharedSession(): void
    {
        $login = $this->_signIn();
        $this->_require('native-sign-in', $login['status'] === 200 && $login['jwt'] !== null);
        $cookie = ['Cookie: cc-jwt=' . $login['jwt']];
        $forced = $this->_sessionAuthorize(['prompt' => 'login'], $cookie);
        $after = $this->_sessionAuthorize([], $cookie);
        $this->_check('prompt-login-signs-out-and-requires-sign-in', $forced['login'] && $forced['cleared']
            && $after['login'] && !$after['code']);

        $login = $this->_signIn();
        $cookie = ['Cookie: cc-jwt=' . $login['jwt']];
        $this->_member->role = [];
        $this->_save($this->_member);
        $withoutRole = $this->_sessionAuthorize([], $cookie);
        $location = $withoutRole['response']['headers']['location'] ?? '';
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $this->_check('member-without-role-gets-access-denied', $withoutRole['response']['status'] === 302
            && str_starts_with($location, $this->_redirect . '?')
            && ($query['error'] ?? null) === 'access_denied'
            && ($query['state'] ?? null) === $withoutRole['flow']['state']
            && !isset($query['code']));
        $this->_member->role = 'user';
        $this->_save($this->_member);

        $this->_member->two_factor_application = TwoFactorHelper::Generate();
        $this->_save($this->_member);
        $withoutMfa = $this->_sessionAuthorize([], $cookie);
        $this->_check('two-factor-member-without-mfa-must-sign-in', $withoutMfa['login'] && $withoutMfa['cleared'] && !$withoutMfa['code']);
        $first = $this->_signIn();
        $code = TwoFactorHelper::Degenerate($this->_member->two_factor_application);
        $second = $this->_signIn(null, $code, $first['guest']);
        $withMfa = $second['jwt'] ? $this->_sessionAuthorize([], ['Cookie: cc-jwt=' . $second['jwt']]) : ['code' => null];
        $this->_check('totp-sign-in-satisfies-mfa', $first['status'] === 206 && $first['jwt'] === null
            && $second['status'] === 200 && $withMfa['code'] !== null);
        $this->_member->two_factor_application = null;
        $this->_save($this->_member);

        $this->_application->oauth = false;
        $this->_save($this->_application);
        $disabled = $this->_sessionAuthorize([], ['Cookie: cc-jwt=' . $second['jwt']]);
        $this->_check('non-oauth-application-cannot-authorize', $disabled['response']['status'] >= 400
            && $disabled['response']['status'] < 500 && !$disabled['code']);
        $this->_application->oauth = true;
        $this->_save($this->_application);
    }

    /**
     * Signs in through the native Auth session API of the issuer application host.
     * @private
     * @ignore
     * @param string|null $password Replacement password for negative checks.
     * @param string|null $code Second-factor code.
     * @param string|null $guest Existing guest session token to continue.
     * @return array{status: int, jwt: string|null, domain: string|null, guest: string|null} Sign-in result.
     */
    private function _signIn(?string $password = null, ?string $code = null, ?string $guest = null): array
    {
        $headers = ['X-AppName: ' . $this->_application->key, 'X-AppToken: ' . $this->_application->token];
        if ($guest === null) {
            $start = $this->_request('POST', '/modules/auth/session/start.json', [], $headers);
            $guest = $this->_cookie($start, 'cc-jwt')['value'];
            if ($guest === null) {
                throw new RuntimeException('The native session could not be started');
            }
        }
        $body = ['login' => $this->_member->email, 'password' => $password ?? $this->_password];
        if ($code !== null) {
            $body['code'] = $code;
        }
        $login = $this->_request('POST', '/modules/auth/session/login.json', $body, array_merge($headers, ['Cookie: cc-jwt=' . $guest]));
        $cookie = $login['status'] === 200 ? $this->_cookie($login, 'cc-jwt') : ['value' => null, 'domain' => null];
        return ['status' => $login['status'], 'jwt' => $cookie['value'], 'domain' => $cookie['domain'], 'guest' => $guest];
    }

    /**
     * Returns the value and domain of the last response cookie with the given name.
     * @private
     * @ignore
     * @param array $response HTTP response.
     * @param string $name Cookie name.
     * @return array{value: string|null, domain: string|null, cleared: bool} Cookie data.
     */
    private function _cookie(array $response, string $name): array
    {
        $result = ['value' => null, 'domain' => null, 'cleared' => false];
        foreach ($response['cookies'] as $cookie) {
            $parts = array_map('trim', explode(';', $cookie));
            [$cookieName, $value] = explode('=', array_shift($parts), 2) + [1 => ''];
            if ($cookieName !== $name) {
                continue;
            }
            $attributes = [];
            foreach ($parts as $part) {
                [$key, $attribute] = explode('=', $part, 2) + [1 => ''];
                $attributes[strtolower($key)] = $attribute;
            }
            $cleared = $value === '' || $value === 'deleted' || ($attributes['max-age'] ?? null) === '0';
            $result = [
                'value' => $cleared ? null : rawurldecode($value),
                'domain' => isset($attributes['domain']) ? ltrim(strtolower($attributes['domain']), '.') : null,
                'cleared' => $cleared
            ];
        }
        return $result;
    }

    /**
     * Returns the cookie domain the server is expected to use for the issuer host.
     * @private
     * @ignore
     * @return string Expected cookie domain.
     */
    private function _cookieDomain(): string
    {
        $host = (string)parse_url($this->_issuer, PHP_URL_HOST);
        $domain = strtolower(trim((string)AuthModule::Instance()->Config('cookie-domain', '')->GetValue(), ' .'));
        return $domain !== '' && ($host === $domain || str_ends_with($host, '.' . $domain)) ? $domain : $host;
    }

    /**
     * Sends an authorization request with browser cookies and classifies the result.
     * @private
     * @ignore
     * @param array $override Additional or replacement parameters.
     * @param array $headers Request headers.
     * @param string|null $issuer Issuer origin, the fixture application host by default.
     * @return array Response, flow parameters, issued code, sign-in redirect flag and session cookie removal flag.
     */
    private function _sessionAuthorize(array $override, array $headers, ?string $issuer = null): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $flow = ['state' => bin2hex(random_bytes(16)), 'nonce' => bin2hex(random_bytes(16)), 'verifier' => $verifier];
        $response = $this->_authorize(array_replace([
            'state' => $flow['state'],
            'nonce' => $flow['nonce'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')
        ], $override), $headers, $issuer);
        $location = $response['headers']['location'] ?? '';
        parse_str(parse_url($location, PHP_URL_QUERY) ?? '', $query);
        $code = null;
        if ($response['status'] === 302 && str_starts_with($location, $this->_redirect . '?')
            && ($query['state'] ?? null) === $flow['state'] && is_string($query['code'] ?? null)) {
            $code = $query['code'];
        }
        $login = $response['status'] === 302 && str_starts_with($location, $this->_loginOrigin . '/?oauth=');
        return [
            'response' => $response,
            'flow' => $flow,
            'code' => $code,
            'login' => $login,
            'cleared' => $this->_cookie($response, 'cc-jwt')['cleared']
        ];
    }

    /**
     * Signs in, authorizes the fixture client and returns the flow with its code.
     * @private
     * @ignore
     * @return array{flow: array, code: string} Authorization flow and code.
     */
    private function _sessionCode(): array
    {
        $login = $this->_signIn();
        $this->_require('native-sign-in', $login['status'] === 200 && $login['jwt'] !== null);
        $result = $this->_sessionAuthorize([], ['Cookie: cc-jwt=' . $login['jwt']]);
        $this->_require('registered-redirect-and-state', $result['code'] !== null);
        return ['flow' => $result['flow'], 'code' => $result['code']];
    }

    /**
     * Verifies live account and client eligibility at token exchange.
     * @private
     * @ignore
     * @return void
     */
    private function _revocation(): void
    {
        ['flow' => $flow, 'code' => $code] = $this->_sessionCode();
        $this->_member->blocked = true;
        $this->_save($this->_member);
        $blocked = $this->_token($flow, $code);
        $this->_check('blocked-member-cannot-exchange-code', ($blocked['body']['error'] ?? null) === 'invalid_grant');
        $this->_member->blocked = false;
        $this->_save($this->_member);

        $this->_member->role = [];
        $this->_save($this->_member);
        $withoutRole = $this->_token($flow, $code);
        $this->_check('member-without-application-role-cannot-exchange-code',
            ($withoutRole['body']['error'] ?? null) === 'invalid_grant');
        $this->_member->role = 'user';
        $this->_save($this->_member);

        $this->_client->enabled = false;
        $this->_save($this->_client);
        $disabled = $this->_token($flow, $code);
        $this->_check('disabled-client-cannot-exchange-code', ($disabled['body']['error'] ?? null) === 'invalid_client');
    }

    /**
     * Sends an authorization request.
     * @private
     * @ignore
     * @param array $override Additional or replacement parameters.
     * @param array $headers Additional request headers.
     * @param string|null $issuer Issuer origin, the fixture application host by default.
     * @return array HTTP response.
     */
    private function _authorize(array $override = [], array $headers = [], ?string $issuer = null): array
    {
        $parameters = array_replace([
            'response_type' => 'code',
            'client_id' => $this->_client->client_id,
            'redirect_uri' => $this->_redirect,
            'scope' => 'openid profile email',
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256'
        ], $override);
        return $this->_request('GET', ($issuer ?? '') . '/oauth/authorize?' . http_build_query($parameters), [], $headers);
    }

    /**
     * Exchanges an authorization code using form-encoded client credentials.
     * @private
     * @ignore
     * @param array $flow Browser transaction.
     * @param string $code Authorization code.
     * @param array $override Replacement token parameters.
     * @return array HTTP response.
     */
    private function _token(array $flow, string $code, array $override = []): array
    {
        return $this->_request('POST', '/oauth/token', http_build_query($this->_tokenParameters($flow, $code, $override)), [
            'Content-Type: application/x-www-form-urlencoded'
        ]);
    }

    /**
     * Builds token-exchange parameters without exposing them in reports.
     * @private
     * @ignore
     * @param array $flow Browser transaction.
     * @param string $code Authorization code.
     * @param array $override Replacement token parameters.
     * @return array Token request parameters.
     */
    private function _tokenParameters(array $flow, string $code, array $override = []): array
    {
        return array_replace([
            'grant_type' => 'authorization_code',
            'client_id' => $this->_client->client_id,
            'client_secret' => $this->_clientSecret,
            'redirect_uri' => $this->_redirect,
            'code' => $code,
            'code_verifier' => $flow['verifier']
        ], $override);
    }

    /**
     * Sends one verified HTTPS request without following redirects.
     * @private
     * @ignore
     * @param string $method HTTP method.
     * @param string $path Issuer-relative path or absolute HTTPS URL.
     * @param array|string $body Form or encoded request body.
     * @param array $headers Request headers.
     * @return array Status, JSON body and response headers.
     */
    private function _request(string $method, string $path, array|string $body = [], array $headers = []): array
    {
        $responseHeaders = [];
        $handle = $this->_requestHandle($method, $path, $body, $headers, $responseHeaders);
        try {
            $data = curl_exec($handle);
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($data === false || $status === 0) {
                throw new RuntimeException('OAuth HTTPS test transport failed');
            }
            $decoded = json_decode($data, true);
            $cookies = $responseHeaders['set-cookie'] ?? [];
            $responseHeaders['set-cookie'] = end($cookies) ?: '';
            return [
                'status' => $status,
                'body' => is_array($decoded) ? $decoded : [],
                'raw' => $data,
                'headers' => $responseHeaders,
                'cookies' => $cookies
            ];
        } finally {
            curl_close($handle);
        }
    }

    /**
     * Creates one verified HTTPS transport handle.
     * @private
     * @ignore
     * @param string $method HTTP method.
     * @param string $path Issuer-relative path or absolute HTTPS URL.
     * @param array|string $body Form or encoded request body.
     * @param array $headers Request headers.
     * @param array $responseHeaders Captured response headers.
     * @return \CurlHandle Configured handle.
     */
    private function _requestHandle(
        string $method,
        string $path,
        array|string $body,
        array $headers,
        array &$responseHeaders
    ): \CurlHandle {
        $url = str_starts_with($path, 'https://') ? $path : $this->_issuer . $path;
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Cannot initialize the OAuth test transport');
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $curl, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    if ($name === 'set-cookie') {
                        $responseHeaders[$name][] = trim($value);
                    } else {
                        $responseHeaders[$name] = trim($value);
                    }
                }
                return strlen($line);
            }
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        $caFile = getenv('AUTH_SECURITY_TESTS_OIDC_CA');
        if (is_string($caFile) && $caFile !== '') {
            $options[CURLOPT_CAINFO] = $caFile;
        }
        $connect = getenv('AUTH_SECURITY_TESTS_OIDC_LOOPBACK_PORT');
        if (is_string($connect) && $connect !== '') {
            if (!ctype_digit($connect) || (int)$connect < 1 || (int)$connect > 65535) {
                throw new RuntimeException('Invalid isolated OAuth test port');
            }
            $options[CURLOPT_CONNECT_TO] = [parse_url($url, PHP_URL_HOST) . ':443:127.0.0.1:' . $connect];
        }
        curl_setopt_array($handle, $options);
        return $handle;
    }

    /**
     * Confirms that two simultaneous exchanges cannot both consume one code.
     * @private
     * @ignore
     * @return void
     */
    private function _concurrentExchange(): void
    {
        ['flow' => $flow, 'code' => $code] = $this->_sessionCode();
        $body = http_build_query($this->_tokenParameters($flow, $code));
        $firstHeaders = [];
        $secondHeaders = [];
        $first = $this->_requestHandle('POST', '/oauth/token', $body, ['Content-Type: application/x-www-form-urlencoded'], $firstHeaders);
        $second = $this->_requestHandle('POST', '/oauth/token', $body, ['Content-Type: application/x-www-form-urlencoded'], $secondHeaders);
        $multi = curl_multi_init();
        try {
            curl_multi_add_handle($multi, $first);
            curl_multi_add_handle($multi, $second);
            do {
                $result = curl_multi_exec($multi, $running);
                if ($result !== CURLM_OK) {
                    throw new RuntimeException('Concurrent OAuth test transport failed');
                }
                if ($running && curl_multi_select($multi, 1.0) === -1) {
                    usleep(1000);
                }
            } while ($running);
            $responses = [];
            foreach ([$first, $second] as $handle) {
                $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                if ($status === 0 || curl_errno($handle) !== 0) {
                    throw new RuntimeException('Concurrent OAuth test transport failed');
                }
                $responses[] = [
                    'status' => $status,
                    'body' => json_decode(curl_multi_getcontent($handle), true)
                ];
            }
            $successes = array_filter($responses, static fn(array $response): bool => $response['status'] === 200
                && isset($response['body']['access_token'], $response['body']['id_token']));
            $rejections = array_filter($responses, static fn(array $response): bool =>
                ($response['body']['error'] ?? null) === 'invalid_grant');
            $this->_check('concurrent-authorization-code-single-use', count($successes) === 1 && count($rejections) === 1);
        } finally {
            curl_multi_remove_handle($multi, $first);
            curl_multi_remove_handle($multi, $second);
            curl_close($first);
            curl_close($second);
            curl_multi_close($multi);
        }
    }

    /**
     * Confirms that disabled SMTP fails closed rather than accepting an undelivered code.
     * @private
     * @ignore
     * @return void
     */
    private function _disabledMail(): void
    {
        $tools = App::$moduleManager->{'tools'};
        if (!$tools || ($tools->Config('smtp', [])->ToArray()['enabled'] ?? false)) {
            throw new RuntimeException('The disabled-mail check requires SMTP to be disabled');
        }
        $this->_member->two_factor = true;
        $this->_save($this->_member);
        $result = $this->_signIn();
        $this->_check('disabled-smtp-fails-closed', $result['status'] === 400 && $result['jwt'] === null);
        $this->_member->two_factor = false;
        $this->_save($this->_member);
    }

    /**
     * Exercises email and combined TOTP/email authentication using a private test mailbox.
     * @private
     * @ignore
     * @param string $mailbox Path populated by the isolated SMTP sink.
     * @return void
     */
    private function _emailFactors(string $mailbox): void
    {
        $lang = App::$moduleManager->{'lang'};
        $tools = App::$moduleManager->{'tools'};
        if (!$lang || !$tools || !($tools->Config('smtp', [])->ToArray()['enabled'] ?? false)) {
            throw new RuntimeException('Email-factor tests require an isolated SMTP sink');
        }
        $name = 'confirmation_login_' . $lang->current;
        if (Notices::LoadByName($name)) {
            throw new RuntimeException('Email-factor tests require an isolated notice database');
        }
        $this->_notice = Notices::LoadEmpty();
        $this->_notice->name = $name;
        $this->_notice->subject = 'OAuth fixture';
        $this->_notice->body = 'Code: [[code]]';
        $this->_save($this->_notice);

        $this->_member->two_factor = true;
        $this->_save($this->_member);
        $first = $this->_signIn();
        $this->_require('email-factor-required', $first['status'] === 206 && $first['jwt'] === null);
        $code = $this->_mailCode($mailbox);
        $incorrect = $code === '000000' ? '000001' : '000000';
        $wrong = $this->_signIn(null, $incorrect, $first['guest']);
        $this->_check('wrong-email-code-rejected', $wrong['status'] === 403 && $wrong['jwt'] === null);
        $complete = $this->_signIn(null, $code, $first['guest']);
        $authorized = $complete['jwt'] ? $this->_sessionAuthorize([], ['Cookie: cc-jwt=' . $complete['jwt']]) : ['code' => null];
        $this->_check('email-factor-sign-in-satisfies-mfa', $complete['status'] === 200 && $authorized['code'] !== null);
        $this->_member->two_factor_application = null;
        $this->_member->two_factor = false;
        $this->_save($this->_member);
    }

    /**
     * Reads the latest delivered code for this run's test member.
     * @private
     * @ignore
     * @param string $mailbox Private test sink mailbox.
     * @return string Six-digit delivered code.
     */
    private function _mailCode(string $mailbox): string
    {
        $lines = is_readable($mailbox) ? file($mailbox, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
        if (!is_array($lines)) {
            throw new RuntimeException('The isolated SMTP sink did not record a message');
        }
        foreach (array_reverse($lines) as $line) {
            [$recipient, $code] = array_pad(explode("\t", $line, 2), 2, '');
            if ($recipient === $this->_member->email && preg_match('/\A[0-9]{6}\z/D', $code)) {
                return $code;
            }
        }
        throw new RuntimeException('The isolated SMTP sink did not record the expected code');
    }

    /**
     * Verifies an authorization code expires after its two-minute lifetime.
     * @private
     * @ignore
     * @return void
     */
    private function _expiration(): void
    {
        ['flow' => $flow, 'code' => $code] = $this->_sessionCode();
        sleep(122);
        $expired = $this->_token($flow, $code);
        $this->_check('expired-authorization-code-rejected', ($expired['body']['error'] ?? null) === 'invalid_grant');
    }

    /**
     * Records one named assertion without exposing fixture data.
     * @private
     * @ignore
     * @param string $name Assertion name.
     * @param bool $passed Assertion result.
     * @return void
     */
    private function _check(string $name, bool $passed): void
    {
        $this->_checks[] = ['name' => $name, 'passed' => $passed];
    }

    /**
     * Requires a positive control before dependent assertions run.
     * @private
     * @ignore
     * @param string $name Assertion name.
     * @param bool $passed Assertion result.
     * @return void
     */
    private function _require(string $name, bool $passed): void
    {
        $this->_check($name, $passed);
        if (!$passed) {
            fwrite(STDERR, 'OAuth positive control failed: ' . $name . "\n");
            throw new RuntimeException('OAuth positive control failed: ' . $name);
        }
    }

    /**
     * Persists a fixture through its model.
     * @private
     * @ignore
     * @param DataRow $row Fixture record.
     * @return void
     */
    private function _save(DataRow $row): void
    {
        if ($row->Save(true) !== true) {
            throw new RuntimeException('Cannot save an OAuth fixture');
        }
        $row->UpdateOriginal();
    }

    /**
     * Removes only records created by this run.
     * @private
     * @ignore
     * @return void
     */
    private function _cleanup(): void
    {
        $this->_roleFixtures->Restore();
        if ($this->_member && $this->_member->token) {
            foreach (Sessions::LoadByMember($this->_member->token) ?? [] as $session) {
                $session->Delete();
            }
        }
        if ($this->_client && $this->_client->id) {
            if ($this->_client->Delete() !== true) {
                throw new RuntimeException('Cannot remove the OAuth client fixture');
            }
        }
        foreach ([$this->_notice, $this->_member, $this->_application, $this->_foreign, $this->_admin] as $row) {
            if ($row && $row->id && $row->Delete() !== true) {
                throw new RuntimeException('Cannot remove an OAuth fixture');
            }
        }
        SecurityModule::Instance()->ClearSession();
        App::$request = $this->_originalRequest;
        App::$domainKey = $this->_originalDomain;
    }
}
