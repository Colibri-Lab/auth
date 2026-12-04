<?php

namespace App\Modules\Auth\Oidc;

use App\Modules\Security\Module as SecurityModule;
use Colibri\App;
use Colibri\Exceptions\PermissionDeniedException;

/**
 * Protects administrative changes to OAuth client registrations.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends Object
 */
class AdminGuard
{
    /**
     * Requires an authorized same-origin administration request.
     * @public
     * @static
     * @param string $operation Storage permission suffix.
     * @return void
     * @throws PermissionDeniedException If the request is not authorized.
     */
    public static function Check(string $operation): void
    {
        $member = SecurityModule::Instance()->current;
        $origin = App::$request->headers->{'origin'};
        if (
            App::$domainKey !== 'manage'
            || App::$request->server->{'request_method'} !== 'POST'
            || !is_string($origin)
            || !hash_equals('https://' . App::$request->host, $origin)
            || !$member
            || !$member->IsCommandAllowed('sites.storages.auth.oidc_clients.' . $operation)
        ) {
            throw new PermissionDeniedException(PermissionDeniedException::PermissionDeniedMessage, 403);
        }
    }
}
