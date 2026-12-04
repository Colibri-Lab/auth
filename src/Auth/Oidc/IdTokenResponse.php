<?php

namespace App\Modules\Auth\Oidc;

use App\Modules\Auth\Models\Members;
use App\Modules\Auth\Models\OidcClients;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use OpenIDConnectServer\IdTokenResponse as BaseIdTokenResponse;

/**
 * ID token response that releases client-specific application roles as groups.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends OpenIDConnectServer\IdTokenResponse
 */
class IdTokenResponse extends BaseIdTokenResponse
{
    /**
     * Adds the groups claim when the access token was granted the groups scope.
     * @protected
     * @param AccessTokenEntityInterface $accessToken Issued access token.
     * @param UserEntityInterface $userEntity Token subject.
     * @return mixed ID token builder.
     * @throws OAuthServerException If the client or member is no longer available.
     */
    protected function getBuilder(#[\SensitiveParameter] AccessTokenEntityInterface $accessToken, UserEntityInterface $userEntity)
    {
        $builder = parent::getBuilder($accessToken, $userEntity);
        $granted = false;
        foreach ($accessToken->getScopes() as $scope) {
            if ($scope->getIdentifier() === 'groups') {
                $granted = true;
            }
        }
        if (!$granted) {
            return $builder;
        }
        $client = OidcClients::LoadByClientId($accessToken->getClient()->getIdentifier());
        $member = Members::LoadById((int)$userEntity->getIdentifier());
        if (!$client || !$member || !$client->AllowsMember($member)) {
            throw OAuthServerException::accessDenied('The member is unavailable');
        }
        return $builder->withClaim('groups', $client->GetMemberGroups($member));
    }
}
