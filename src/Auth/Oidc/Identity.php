<?php

namespace App\Modules\Auth\Oidc;

use App\Modules\Auth\Models\Member;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\UserEntityInterface;
use OpenIDConnectServer\Entities\ClaimSetInterface;

/**
 * Stable OpenID subject and claims for an Auth member.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends Object
 */
class Identity implements UserEntityInterface, ClaimSetInterface
{
    use EntityTrait;

    /**
     * Member represented by this identity.
     * @var Member
     * @private
     * @ignore
     */
    private Member $_member;

    /**
     * Creates an identity from the member's immutable database ID.
     * @public
     * @param Member $member Auth member.
     */
    public function __construct(Member $member)
    {
        $this->_member = $member;
        $this->identifier = (string)$member->id;
    }

    /**
     * Returns claims eligible for scope-based release.
     * @public
     * @return array<string, string|bool> Available member claims.
     */
    public function getClaims(): array
    {
        return [
            'name' => trim((string)$this->_member->first_name . ' ' . (string)$this->_member->last_name),
            'given_name' => (string)$this->_member->first_name,
            'family_name' => (string)$this->_member->last_name,
            'preferred_username' => (string)($this->_member->login ?: $this->_member->email),
            'email' => (string)$this->_member->email,
            'email_verified' => (bool)$this->_member->email_confirmed
        ];
    }
}
