<?php

namespace App\Modules\Auth\Controllers;

use Colibri\App;
use App\Modules\Auth\Module;
use App\Modules\Auth\Models\Member;
use App\Modules\Auth\Models\Members;
use App\Modules\Auth\Models\OidcClients;
use App\Modules\Auth\Models\Sessions;
use App\Modules\Auth\Oidc\BrowserFlow;
use App\Modules\Auth\Exceptions\AvatarNotFoundException;
use Colibri\Exceptions\ApplicationErrorException;
use Colibri\Exceptions\BadRequestException;
use Colibri\Exceptions\PermissionDeniedException;
use Colibri\Web\Controller as WebController;
use Colibri\Web\PayloadCopy;
use Colibri\Web\RequestCollection;
use Colibri\Web\RequestedFile;
use Colibri\Web\WebUtils;
use FileServerApiClient\ClientException as FileServerClientException;

/**
 * Standalone profile site settings and member avatar operations
 * @class
 * @memberof App\Modules\Auth\Controllers
 * @extends WebController
 */
class ProfileController extends WebController
{

    /**
     * Maximum accepted avatar size in bytes.
     * @const int
     */
    private const AvatarMaxSize = 5242880;

    /**
     * Image MIME types accepted for avatars and their file extensions.
     * @const array<string, string>
     */
    private const AvatarMimeTypes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp'
    ];

    /**
     * Returns the profile site settings: application token, OAuth 2.0 sign-in application and language options.
     * @param RequestCollection $get GET request values.
     * @param RequestCollection $post POST request values.
     * @param PayloadCopy|null $payload Request payload.
     * @return object Profile site settings.
     * @public
     */
    public function Settings(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): object
    {
        $module = Module::Instance();
        $ret = [
            'token' => $module->application?->token
        ];
        $oauth = $this->_oauthSignIn($get->{'oauth'});
        if ($oauth) {
            $ret['oauth'] = $oauth;
        }

        /** @var \App\Modules\Lang\Module|null $lang */
        $lang = App::$moduleManager->Get('lang');
        if ($lang) {
            $langs = $lang->Langs();
            $ret['langs'] = $langs;
            $ret['lang-cookie-name'] = Module::ProfileLangCookie;
            $ret['lang-cookie-domain'] = $lang->GetCookieDomain();
            $ret['lang'] = (object)array_merge(['name' => $lang->current], (array)($langs->{$lang->current} ?? []));
        }

        return $this->Finish(200, 'ok', $ret);
    }

    /**
     * Resolves the application whose sign-in form must be shown for an OAuth 2.0 authorization request.
     * @private
     * @ignore
     * @param mixed $query Authorization query passed by the OAuth authorize endpoint.
     * @return array|null Application key, token, host and authorize URL, or null for an invalid request.
     */
    private function _oauthSignIn(mixed $query): ?array
    {
        if (!is_string($query) || $query === '' || strlen($query) > 8192) {
            return null;
        }
        parse_str($query, $parameters);
        $clientId = $parameters['client_id'] ?? null;
        $redirect = $parameters['redirect_uri'] ?? null;
        if (!is_string($clientId) || !is_string($redirect)) {
            return null;
        }
        $client = OidcClients::LoadByClientId($clientId);
        $application = $client?->application;
        if (!$client || !$client->IsAvailable() || !$application || !hash_equals((string)$client->redirect_uri, $redirect)) {
            return null;
        }
        // The sign-in session is bound to the host, so a sign-in host only serves its own application's clients.
        $hostApplication = Module::Instance()->GetHostApplication();
        if ($hostApplication && $hostApplication->key !== $application->key) {
            return null;
        }
        $domain = $application->GetLink();
        return [
            'key' => $application->key,
            'token' => $application->token,
            'domain' => $domain,
            'authorize' => $domain . '/oauth/authorize?' . BrowserFlow::ReturnQuery($parameters)
        ];
    }

    /**
     * Uploads a new avatar image for the authenticated member and updates the profile.
     * @param RequestCollection $get GET request values.
     * @param RequestCollection $post POST request values containing the file(key) reference.
     * @param PayloadCopy|null $payload Request payload.
     * @return object Updated session data.
     * @throws PermissionDeniedException When no member is logged in.
     * @throws BadRequestException When the uploaded file is not a valid image.
     * @throws ApplicationErrorException When the file storage fails.
     * @public
     */
    public function UpdateAvatar(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): object
    {
        [$session, $member] = $this->_currentMember();

        $payloadArray = $payload?->ToArray() ?? [];
        $file = $this->_uploadedFile($payloadArray['file'] ?? $post->{'file'});
        if (!$file || !$file->isValid || (int)$file->error !== UPLOAD_ERR_OK || $file->size < 1) {
            throw new BadRequestException('An avatar image is required', 400);
        }
        if ($file->size > self::AvatarMaxSize) {
            throw new BadRequestException('The avatar image is too large', 400);
        }
        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($file->temporary);
        if (!is_string($mimeType) || !isset(self::AvatarMimeTypes[$mimeType])) {
            throw new BadRequestException('The avatar must be a JPEG, PNG, GIF or WebP image', 400);
        }

        $remoteName = 'avatar-' . bin2hex(random_bytes(16)) . '.' . self::AvatarMimeTypes[$mimeType];
        try {
            $stat = Module::Instance()->GetFileServerClient()->PutObject($file->binary, $remoteName);
        } catch (FileServerClientException $exception) {
            throw new ApplicationErrorException('Unable to store the avatar image', 503, $exception);
        }
        if (!is_object($stat) || empty($stat->guid)) {
            throw new ApplicationErrorException('File storage returned no object identifier', 503);
        }
        unset($stat->bucket);
        $stat->mimetype = $stat->mimetype ?? $mimeType;

        $gender = $member->gender;
        if ($gender instanceof \BackedEnum) {
            $gender = $gender->value;
        }

        try {
            $member->UpdateProfile(
                (string)$member->first_name,
                (string)$member->last_name,
                $member->patronymic,
                $gender ?: null,
                $member->birthdate,
                $stat
            );
        } catch (\InvalidArgumentException $exception) {
            throw new BadRequestException($exception->getMessage(), 400, $exception);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );
    }

    /**
     * Streams the authenticated member's avatar image.
     * @param RequestCollection $get GET request values.
     * @param RequestCollection $post POST request values.
     * @param PayloadCopy|null $payload Request payload.
     * @return object Avatar image response.
     * @throws PermissionDeniedException When no member is logged in.
     * @throws AvatarNotFoundException When the member has no stored avatar.
     * @throws ApplicationErrorException When the file storage cannot retrieve the avatar.
     * @public
     */
    public function Avatar(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): object
    {
        [, $member] = $this->_currentMember();

        $avatar = $member->avatar;
        $guid = is_object($avatar) ? (string)($avatar->guid ?? '') : '';
        if ($guid === '') {
            throw new AvatarNotFoundException();
        }

        try {
            $content = Module::Instance()->GetFileServerClient()->GetObject($guid);
        } catch (FileServerClientException $exception) {
            throw new ApplicationErrorException('Unable to retrieve the avatar image', 503, $exception);
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: 'application/octet-stream';
        $fileName = 'avatar';
        if (isset(self::AvatarMimeTypes[$mimeType])) {
            $fileName = 'avatar.' . self::AvatarMimeTypes[$mimeType];
        }
        if ($this->_type !== WebUtils::Stream) {
            $content = base64_encode($content);
        }

        return $this->Finish(200, $fileName, $content, 'utf-8', [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff'
        ]);
    }

    /**
     * Returns the current session and its authenticated member.
     * @return array{0: \App\Modules\Auth\Models\Session, 1: Member} Session and member.
     * @throws PermissionDeniedException When no member is logged in.
     * @private
     * @ignore
     */
    private function _currentMember(): array
    {
        $session = Sessions::LoadFromRequest();
        $member = $session && $session->member ? Members::LoadByToken($session->member) : null;
        if (!$member) {
            throw new PermissionDeniedException(PermissionDeniedException::PermissionDeniedMessage, 403);
        }

        return [$session, $member];
    }

    /**
     * Resolves a Call() file(key) reference to an uploaded request file.
     * @param mixed $reference File reference string.
     * @return RequestedFile|null Uploaded file, if present.
     * @private
     * @ignore
     */
    private function _uploadedFile(mixed $reference): ?RequestedFile
    {
        if (!is_string($reference) || preg_match('/^file\(([^)]+)\)$/', $reference, $matches) !== 1) {
            return null;
        }
        $file = App::$request->files->Item($matches[1]);
        if (is_array($file)) {
            $file = reset($file) ?: null;
        }

        return $file instanceof RequestedFile ? $file : null;
    }

}
