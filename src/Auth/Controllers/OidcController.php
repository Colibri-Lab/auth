<?php

namespace App\Modules\Auth\Controllers;

use App\Modules\Auth\Oidc\BrowserFlow;
use App\Modules\Auth\Oidc\Provider;
use Colibri\App;
use Colibri\Web\Controller as WebController;
use Colibri\Web\PayloadCopy;
use Colibri\Web\RawResponse;
use Colibri\Web\RequestCollection;
use Laminas\Diactoros\Response;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Exposes the OAuth and OpenID Connect protocol and browser authentication endpoints.
 * @class
 * @memberof App\Modules\Auth\Controllers
 * @extends WebController
 */
class OidcController extends WebController
{
    /**
     * Returns OpenID Connect discovery metadata.
     * @public
     * @param RequestCollection $get GET parameters.
     * @param RequestCollection $post POST parameters.
     * @param PayloadCopy|null $payload Request payload.
     * @return RawResponse Discovery response.
     */
    public function Discovery(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): RawResponse
    {
        return $this->_handle(function (): RawResponse {
            $provider = new Provider();
            $provider->CheckRequest('GET');
            return $this->_json(200, $provider->Discovery());
        });
    }

    /**
     * Returns public signing keys.
     * @public
     * @param RequestCollection $get GET parameters.
     * @param RequestCollection $post POST parameters.
     * @param PayloadCopy|null $payload Request payload.
     * @return RawResponse JSON Web Key Set.
     */
    public function Jwks(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): RawResponse
    {
        return $this->_handle(function (): RawResponse {
            $provider = new Provider();
            $provider->CheckRequest('GET');
            return $this->_json(200, $provider->Jwks());
        });
    }

    /**
     * Starts a browser-bound authorization request.
     * @public
     * @param RequestCollection $get Authorization query parameters.
     * @param RequestCollection $post POST parameters.
     * @param PayloadCopy|null $payload Request payload.
     * @return RawResponse Redirect to the Auth sign-in page.
     */
    public function Authorize(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): RawResponse
    {
        return $this->_handle(function () use ($get): RawResponse {
            $provider = new Provider();
            $provider->CheckRequest('GET');
            $query = App::$request->server->{'query_string'};
            $parameters = is_string($query) && $query !== '' ? $this->_urlEncoded($query) : $get->ToArray();
            $state = (new BrowserFlow($provider))->Begin($parameters);
            $cookie = BrowserFlow::CookieName($state['transaction']) . '=' . $state['cookie']
                . '; Max-Age=' . BrowserFlow::Lifetime . '; Path=/; Secure; HttpOnly; SameSite=Lax';
            return new RawResponse(302, $this->_headers() + [
                'Location' => $provider->Issuer() . '/?oidc=' . $state['transaction'],
                'Set-Cookie' => $cookie,
                'Referrer-Policy' => 'no-referrer'
            ]);
        });
    }

    /**
     * Exchanges an authorization code for tokens.
     * @public
     * @param RequestCollection $get GET parameters.
     * @param RequestCollection $post POST parameters.
     * @param PayloadCopy|null $payload Request payload.
     * @return RawResponse OAuth token response.
     */
    public function Token(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): RawResponse
    {
        return $this->_handle(function (): RawResponse {
            $provider = new Provider();
            $provider->CheckRequest('POST');
            $contentType = strtolower(trim(explode(';', $provider->Header('content-type'), 2)[0]));
            if ($contentType !== 'application/x-www-form-urlencoded') {
                throw OAuthServerException::invalidRequest('content_type');
            }
            $parameters = $this->_urlEncoded(App::$request->GetBody());
            return $this->_fromPsr($provider->Token($parameters, $provider->Header('authorization')));
        });
    }

    /**
     * Returns claims authorized by an access token.
     * @public
     * @param RequestCollection $get GET parameters.
     * @param RequestCollection $post POST parameters.
     * @param PayloadCopy|null $payload Request payload.
     * @return RawResponse User information.
     */
    public function UserInfo(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): RawResponse
    {
        return $this->_handle(function (): RawResponse {
            $provider = new Provider();
            $provider->CheckRequest('GET');
            return $this->_json(200, $provider->UserInfo($provider->Header('authorization')));
        }, true);
    }

    /**
     * Advances a same-origin password or MFA challenge.
     * @public
     * @param RequestCollection $get GET parameters.
     * @param RequestCollection $post Form parameters.
     * @param PayloadCopy|null $payload JSON payload.
     * @return RawResponse Next challenge or registered redirect.
     */
    public function Authenticate(RequestCollection $get, RequestCollection $post, ?PayloadCopy $payload = null): RawResponse
    {
        return $this->_handle(function () use ($post, $payload): RawResponse {
            $provider = new Provider();
            $provider->CheckRequest('POST', true);
            $input = array_replace($post->ToArray(), $payload?->ToArray() ?? []);
            $transaction = $input['transaction'] ?? null;
            if (!is_string($transaction)) {
                throw OAuthServerException::invalidRequest('transaction');
            }
            $cookieName = BrowserFlow::CookieName($transaction);
            $cookie = App::$request->cookie->{$cookieName};
            if (!is_string($cookie)) {
                throw OAuthServerException::invalidRequest('transaction');
            }
            $result = (new BrowserFlow($provider))->Authenticate($transaction, $cookie, $input);
            $headers = [];
            if ($result['stage'] === 'complete') {
                $headers['Set-Cookie'] = $cookieName . '=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax';
            }
            return $this->_json(200, $result, $headers);
        });
    }

    /**
     * Handles protocol exceptions without logging request parameters or credentials.
     * @private
     * @ignore
     * @param callable $operation Endpoint operation.
     * @param bool $bearer Whether to include a bearer authentication challenge.
     * @return RawResponse Endpoint response.
     */
    private function _handle(callable $operation, bool $bearer = false): RawResponse
    {
        try {
            return $operation();
        } catch (OAuthServerException $exception) {
            $response = $this->_fromPsr($exception->generateHttpResponse(new Response()));
            if ($bearer && $response->status === 401) {
                $response->headers['WWW-Authenticate'] = 'Bearer';
            }
            return $response;
        } catch (Throwable $exception) {
            App::$log->error('OAuth endpoint failed: ' . get_class($exception));
            return $this->_json(500, [
                'error' => 'server_error',
                'error_description' => 'The authorization service is unavailable'
            ]);
        }
    }

    /**
     * Converts a library response to the framework's exact HTTP response.
     * @private
     * @ignore
     * @param ResponseInterface $response OAuth library response.
     * @return RawResponse Unwrapped HTTP response.
     */
    private function _fromPsr(ResponseInterface $response): RawResponse
    {
        $headers = $this->_headers();
        foreach ($response->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }
        return new RawResponse($response->getStatusCode(), $headers, (string)$response->getBody());
    }

    /**
     * Builds a JSON response with no-store security headers.
     * @private
     * @ignore
     * @param int $status HTTP status.
     * @param array $data JSON content.
     * @param array $headers Additional headers.
     * @return RawResponse Encoded response.
     */
    private function _json(int $status, array $data, array $headers = []): RawResponse
    {
        return new RawResponse(
            $status,
            $headers + ['Content-Type' => 'application/json; charset=utf-8'] + $this->_headers(),
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Returns security headers shared by all provider responses.
     * @private
     * @ignore
     * @return array<string, string> HTTP headers.
     */
    private function _headers(): array
    {
        return [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff'
        ];
    }

    /**
     * Parses URL-encoded parameters while rejecting duplicate or malformed names.
     * @private
     * @ignore
     * @param string $data Encoded query or form body.
     * @return array<string, string> Decoded parameters.
     */
    private function _urlEncoded(string $data): array
    {
        if (strlen($data) > 32768 || preg_match('/%(?![0-9a-fA-F]{2})/', $data)) {
            throw OAuthServerException::invalidRequest('request');
        }
        $result = [];
        if ($data === '') {
            return $result;
        }
        foreach (explode('&', $data) as $pair) {
            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            if ($name === '' || !preg_match('/\A[A-Za-z0-9_.-]+\z/D', $name) || array_key_exists($name, $result)) {
                throw OAuthServerException::invalidRequest('request');
            }
            $result[$name] = urldecode($parts[1] ?? '');
        }
        return $result;
    }
}
