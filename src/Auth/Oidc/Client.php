<?php

namespace App\Modules\Auth\Oidc;

use App\Modules\Auth\Models\OidcClient;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * League client entity backed by an Auth registration.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends Object
 */
class Client implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    /**
     * Creates a confidential authorization-code client.
     * @public
     * @param OidcClient $client Client registration.
     */
    public function __construct(OidcClient $client)
    {
        $this->identifier = $client->client_id;
        $this->name = $client->name;
        $this->redirectUri = $client->redirect_uri;
        $this->isConfidential = true;
    }

    /**
     * Restricts this client to authorization-code exchange.
     * @public
     * @param string $grantType OAuth grant type.
     * @return bool Whether the grant is supported.
     */
    public function supportsGrantType(string $grantType): bool
    {
        return $grantType === 'authorization_code';
    }
}
