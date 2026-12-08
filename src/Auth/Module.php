<?php



/**
 * Authorization module package
 *
 * @author Author Name <author.name@action-media.ru>
 * @copyright 2019 Colibri
 * @package App\Modules\Auth
 */

namespace App\Modules\Auth;

use Colibri\Modules\Module as BaseModule;
use Colibri\Utils\Menu\Item;
use Colibri\Events\EventsContainer;
use Colibri\App;
use Colibri\Utils\Logs\Logger;
use App\Modules\Auth\Models\Applications;
use App\Modules\Auth\Models\Roles;
use App\Modules\Auth\Models\Application;
use App\Modules\Auth\Controllers\SessionController;
use App\Modules\Auth\Controllers\MemberController;
use App\Modules\Auth\Controllers\AppController;
use App\Modules\Auth\Controllers\AutologinController;
use App\Modules\Auth\Controllers\InvitesController;
use App\Modules\Auth\Controllers\ProfileController;
use App\Modules\Auth\Models\Sessions;
use App\Modules\Auth\Models\Session;
use App\Modules\Auth\Models\OidcClients;
use App\Modules\Auth\Oidc\Provider;
use Colibri\Common\RandomizationHelper;
use Colibri\Common\StringHelper;
use Composer\Autoload\AutoloadGenerator;
use Colibri\Exceptions\ApplicationErrorException;
use Colibri\Utils\Config\Config;
use FileServerApiClient\Client as FileServerClient;

/**
 * Authorization module
 * @class
 *
 * @property-read Application $application
 *
 */
class Module extends BaseModule
{
    /**
     * @var Session|null $session The current session
     * @private
     * @static
     */
    private static ?Session $session = null;

    /**
     * @var Application|null $_app The current application
     * @private
     */
    private ?Application $_app = null;

    /**
     * Cached FileServer API client for shared public files.
     * @var FileServerClient|null
     * @private
     * @ignore
     */
    private ?FileServerClient $_fileServerClient = null;

    /**
     * Whether the OAuth 2.0 application of the request host has been resolved.
     * @var bool
     * @private
     * @ignore
     */
    private bool $_hostApplicationResolved = false;

    /**
     * OAuth 2.0 application served by the request host.
     * @var Application|null
     * @private
     * @ignore
     */
    private ?Application $_hostApplication = null;

    /**
     * Domain key of the standalone profile site.
     * @const string
     */
    public const ProfileDomainKey = 'auth-profile';

    /**
     * Cookie storing the language selected on the standalone profile site.
     * @const string
     */
    public const ProfileLangCookie = 'auth-profile-lang';

    /**
     * List of controllers that require authorization
     * @var array
     * @public 
     */
    public const NeedAuthorization = [
        SessionController::class,
        MemberController::class,
        AppController::class,
        InvitesController::class,
        ProfileController::class
    ];

    /**
     * Initializes a module
     * @return void
     * @public
     */
    public function InitializeModule(): void
    {

        if (App::$domainKey === 'auth' && !$this->GetHostApplication()) {
            if(App::$moduleManager->{'lang'}) {
                App::$moduleManager->{'lang'}->SetUseCookie(false);    
                // App::$moduleManager->{'lang'}->SetCookieDomain($this->Config('lang-cookie-domain', App::$request->host)->GetValue());
            }
        } elseif ($this->IsProfileHost()) {
            if (App::$moduleManager->{'lang'}) {
                // Remote applications calling their own Auth host pass the language explicitly; it has priority over the profile cookie.
                $requestLang = App::$request->headers->{'Colibri-Language'};
                $useRequestLang = App::$domainKey !== self::ProfileDomainKey && is_string($requestLang) && $requestLang !== '' && $requestLang !== 'null';
                App::$moduleManager->{'lang'}->InitCurrent($useRequestLang ? null : App::$request->cookie->{self::ProfileLangCookie});
                App::$moduleManager->{'lang'}->SetUseCookie(false);
                App::$moduleManager->{'lang'}->SetCookieDomain($this->Config('lang-cookie-domain', App::$request->host)->GetValue());
            }
        }


        App::Instance()->HandleEvent(EventsContainer::RpcGotRequest, function ($event, $args) {
            if (isset($args->class) && in_array(trim($args->class, '\\'), self::NeedAuthorization)) {
                if (App::$request->server->{'request_method'} === 'OPTIONS') {
                    App::$response->Origin();
                    App::$response->Close(200, 'ok');
                    exit;
                }

                if (!Module::Instance()->LoadApplication()) {
                    $args->cancel = true;
                    $args->result = (object) [
                        'code' => 403,
                        'message' => 'Unauthorized',
                        'result' => []
                    ];
                }
            }
        });

        // @No Code
        // App::Instance()->HandleEvent([EventsContainer::RpcRequestProcessed, EventsContainer::RpcRequestError], function($event, $args) {
        //     if(isset($args->class) && strstr($args->class, '\\Auth') !== false) {
        //         $customerKey = App::$request->headers->customer;
        //         if($customerKey && ($customer = Customers::LoadByKey($customerKey))) {
        //             $emptyLog = LogTable::LoadEmpty();
        //             $emptyLog->customer = $customer;
        //             $emptyLog->module = 'Auth';
        //             $emptyLog->controller = $args->class;
        //             $emptyLog->method = $args->method;
        //             $emptyLog->params = ['get' => $args->get->ToArray(), 'post' => $args->post->ToArray(), 'payload' => $args->payload->ToArray()];
        //             $emptyLog->results = $args->result;
        //             $emptyLog->Save();
        //         }
        //     }
        // });

    }

    /**
     * Gets a current session
     * @return Session
     * @public
     */
    public function GetSession(): Session
    {
        if (!self::$session) {
            self::$session = Sessions::LoadFromRequest();
        }
        return self::$session;
    }

    /**
     * Returns a topmost menu for backend
     * @return Item|array
     * @public
     */
    public function GetTopmostMenu(bool $hideExecuteCommand = true): Item|array
    {
        return [
        ];

    }

    /**
     * Returns a permissions for module
     * @return array
     * @public
     */
    public function GetPermissions(): array
    {
        $permissions = parent::GetPermissions();
        $permissions['auth'] = '#{auth-permissions}';
        return $permissions;
    }

    /**
     * Backups a module data
     * @param Logger $logger
     * @param string $path
     * @return void
     * @public
     */
    public function Backup(Logger $logger, string $path)
    {
        // Do nothing

        $modulePath = $path . 'modules/Auth/';

        // $logger->debug('Exporting Sources...');
        // $table = Sources::LoadAll();
        // $table->ExportJson($modulePath . 'sources.json');

    }


    /**
     * Loads an application from request
     * @return bool
     * @public
     */
    public function LoadApplication(): bool
    {
        $this->_app = Applications::LoadFromRequest();
        if (!$this->_app && App::$domainKey === self::ProfileDomainKey) {
            // The standalone profile site runs under its own configured application instead of request headers.
            $key = $this->GetProfileApplicationKey();
            $this->_app = $key ? Applications::LoadByKey($key) : null;
        }
        if (!$this->_app && !App::$request->headers->{'X-AppToken'}) {
            // The sign-in page on an OAuth 2.0 application's own host runs under that application.
            $this->_app = $this->GetHostApplication();
        }
        if (!$this->_app) {
            return false;
        }
        return true;
    }

    /**
     * Returns the OAuth 2.0 application whose own Auth host serves the current request as an OpenID Connect sign-in host.
     * @public
     * @return Application|null Application of the request host, or null for other hosts and applications without an available client.
     */
    public function GetHostApplication(): ?Application
    {
        if (!$this->_hostApplicationResolved) {
            $this->_hostApplicationResolved = true;
            $host = strtolower((string)App::$request->host);
            $application = App::$domainKey === 'auth' && $host !== '' ? Provider::HostApplication($host) : null;
            $this->_hostApplication = $application && OidcClients::HasAvailableForApplication((int)$application->id) ? $application : null;
        }
        return $this->_hostApplication;
    }

    /**
     * Checks whether the current request is served by the profile site or an OAuth 2.0 application sign-in host.
     * @public
     * @return bool True when the profile application page must be rendered.
     */
    public function IsProfileHost(): bool
    {
        return App::$domainKey === self::ProfileDomainKey || $this->GetHostApplication() !== null;
    }

    /**
     * Returns the key of the application used by the standalone profile site.
     * @return string Application key or an empty string when not configured.
     * @public
     */
    public function GetProfileApplicationKey(): string
    {
        return trim((string)$this->Config('profile.application', '')->GetValue());
    }

    /**
     * Returns the FileServer API client for shared public files such as avatars.
     * @return FileServerClient Public FileServer API client.
     * @throws ApplicationErrorException When FileServer settings are unavailable.
     * @public
     */
    public function GetFileServerClient(): FileServerClient
    {
        if (!$this->_fileServerClient) {
            $hostConfig = App::$config->Query('hosts.services.fs', '');
            $tokenConfig = $this->Config('fileserver-token.public', '');
            $host = $hostConfig instanceof Config ? $hostConfig->GetValue() : null;
            $token = $tokenConfig instanceof Config ? $tokenConfig->GetValue() : null;
            if (!is_string($host) || trim($host) === '' || !is_string($token) || trim($token) === '') {
                throw new ApplicationErrorException('File storage for public data is not configured', 503);
            }
            $this->_fileServerClient = new FileServerClient($host, $token);
        }

        return $this->_fileServerClient;
    }

    /**
     * Provides an access to properties
     * @param string $prop
     * @return mixed
     * @public
     * @magic
     */
    public function __get(string $prop): mixed
    {
        if (strtolower($prop) == 'application') {
            return $this->_app;
        } elseif (strtolower($prop) == 'device') {
            return App::$request->headers->{'DeviceId'} ?? null;
        } else {
            return parent::__get($prop);
        }
    }

    /**
     * Generates a local phone number for testing
     * @return string
     * @public
     */
    public function GenerateLocalPhoneNumber(): string
    {
        $microtime = microtime(true);
        // Убираем точку, получаем строку с цифрами
        $numStr = str_replace('.', '', number_format($microtime, 6, '.', ''));
        // Берём последние 10 цифр
        $digits = substr($numStr, -10);
        return '+997' . $digits;
    }

    /**
     * Generates a local email for testing
     * @param string $login
     * @return string
     * @public
     */
    public function GenerateLocalEmail(string $login): string
    {
        return (string)$login . '@auth.loc';
    }

    /**
     * Seeds the module with initial data
     * @param Logger $logger
     * @return void
     * @public
     */
    public function Seeders(Logger $logger): void
    {
        
        $logger->info('Starting update seeds for Auth');
        
        $logger->info('Roles');
        $existing = Roles::LoadAll(1, 1);
        $seeds = [];
        if (!$existing || $existing->Count() === 0) {
            $seeds = [
                ['name' => 'admin', 'desc' => 'Administrator', 'priority' => 0],
                ['name' => 'user', 'desc' => 'User', 'priority' => 100],
            ];
        }
        foreach ($seeds as $data) {
            $role = Roles::LoadEmpty();
            $role->name = $data['name'];
            $role->desc = $data['desc'];
            $role->priority = $data['priority'];
            $role->applications = [];
            if (($result = $role->Save(true)) !== true) {
                $logger->error('Role ' . $data['name'] . ' was not seeded: ' . ($result->error ?? ''));
            }
        }

        $logger->info('Applications');
        $applications = Applications::LoadAll();
        if(!$applications->Count()) {
            $name = 'default-application';
            $app = Applications::LoadEmpty();
            $app->key = $name;
            $app->token = md5($name);
            $app->params = json_decode('{"design": {"images": [{"key": "","image": ""}]},"domains": [{"pattern": "*"}],"proxies": {"email": "","phone": ""},"livetime": "3600","autologin": true,"allowed_ip": "127.0.0.1","allowrenew": true,"multilogin": true,"askforemail": true,"askforphone": true,"defaultrole": "user","enable_invitations": true,"enable_contactsearch": true,"enable_device_authentification": true,"enable_two_factor_authentication": true,"enable_two_factor_authentification_applications": true}');
            $app->Save(true);
        }

        $profileKey = $this->GetProfileApplicationKey();
        if ($profileKey && !Applications::LoadByKey($profileKey)) {
            $logger->info('Profile application');
            $app = Applications::LoadEmpty();
            $app->key = $profileKey;
            $app->token = md5($profileKey);
            $app->params = json_decode('{"design": {"images": [{"key": "","image": ""}]},"domains": [{"pattern": "*"}],"proxies": {"email": "","phone": ""},"livetime": "3600","autologin": true,"allowed_ip": "127.0.0.1","allowrenew": true,"multilogin": true,"askforemail": true,"askforphone": true,"defaultrole": "user","enable_invitations": true,"enable_contactsearch": true,"enable_device_authentification": true,"enable_two_factor_authentication": true,"enable_two_factor_authentification_applications": true}');
            $app->Save(true);
        }


    }

}
