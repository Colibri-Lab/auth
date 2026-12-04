<?php

namespace App\Modules\Auth\Controllers;

use App\Modules\Auth\Models\OidcClients;
use App\Modules\Auth\Oidc\AdminGuard;
use Colibri\Exceptions\BadRequestException;
use Colibri\Web\Controller as WebController;
use Colibri\Web\PayloadCopy;
use Colibri\Web\RequestCollection;

/**
 * Manages OAuth client credentials for administrators.
 * @class
 * @memberof App\Modules\Auth\Controllers
 * @extends WebController
 */
class OidcAdminController extends WebController
{
    /**
     * Replaces a client secret and returns it exactly once.
     * @public
     * @param RequestCollection $get GET parameters.
     * @param RequestCollection $post POST parameters.
     * @param PayloadCopy|null $payload Request payload.
     * @return object New client credentials.
     */
    public function RotateSecret(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): object
    {
        AdminGuard::Check('edit');
        $input = $payload?->ToArray() ?? [];
        $id = $input['id'] ?? $post->{'id'};
        if (!is_scalar($id) || !ctype_digit((string)$id) || (int)$id < 1) {
            throw new BadRequestException('Invalid client ID', 400);
        }
        $client = OidcClients::LoadById((int)$id);
        if (!$client) {
            throw new BadRequestException('Client not found', 400);
        }

        $secret = $client->RotateSecret();
        return $this->Finish(200, 'ok', [
            'client_id' => $client->client_id,
            'client_secret' => $secret
        ], 'utf-8', ['Cache-Control' => 'no-store'], [], true);
    }
}
