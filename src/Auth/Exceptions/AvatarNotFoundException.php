<?php

namespace App\Modules\Auth\Exceptions;

use Colibri\AppException;

/**
 * Indicates that the current member has no available avatar image.
 *
 * @class
 * @memberof App\Modules\Auth\Exceptions
 * @extends AppException
 */
class AvatarNotFoundException extends AppException
{
    /**
     * Creates an avatar not found exception.
     *
     * @return void
     * @public
     * @magic
     */
    public function __construct()
    {
        parent::__construct('Avatar not found', 404);
    }
}
