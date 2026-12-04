<?php

namespace App\Modules\Auth\Oidc;

use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * OAuth scope exposed by the Auth identity provider.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends Object
 */
class Scope implements ScopeEntityInterface
{
    use EntityTrait;

    /**
     * Creates a named scope.
     * @public
     * @param string $identifier Scope name.
     */
    public function __construct(string $identifier)
    {
        $this->identifier = $identifier;
    }

    /**
     * Serializes the scope in token claims.
     * @public
     * @return string Scope name.
     */
    public function jsonSerialize(): string
    {
        return $this->identifier;
    }
}
