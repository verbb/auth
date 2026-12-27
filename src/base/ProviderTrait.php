<?php
namespace verbb\auth\base;

use verbb\auth\Auth;
use verbb\auth\events\TokenEvent;
use verbb\auth\exceptions\OAuthTokenRefreshException;
use verbb\auth\helpers\ExceptionMessage;
use verbb\auth\helpers\UrlHelper as AuthUrlHelper;
use verbb\auth\models\Token;
use verbb\auth\services\Tokens;

use Craft;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;
use craft\helpers\UrlHelper;

use Closure;
use Stringable;
use Throwable;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Psr7\MultipartStream;
use League\OAuth2\Client\Token\AccessTokenInterface;
use League\OAuth2\Client\Token\AccessToken as OAuth2Token;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

trait ProviderTrait
{
    // Abstract Methods
    // =========================================================================

    abstract public function getBaseApiUrl(?Token $token): ?string;


    // Properties
    // =========================================================================

    public Closure|string|null $baseApiUrl = null;


    // Public Methods
    // =========================================================================

    public function getGrant(): string
    {
        return 'authorization_code';
    }

    public function defaultScopes(): array
    {
        // Open up the default protected `getDefaultScopes()` function
        return $this->getDefaultScopes();
    }

    public function getResolvedBaseApiUrl(?Token $token): ?string
    {
        // We should use this function to allow either overriding the baseApiUrl via config
        // or when the includer of this trait provides a `getBaseApiUrl()` function.
        if ($this->baseApiUrl) {
            if (is_string($this->baseApiUrl)) {
                return $this->baseApiUrl;
            }

            if (is_callable($this->baseApiUrl)) {
                return ($this->baseApiUrl)($token);
            }
        }

        return $this->getBaseApiUrl($token);
    }

    public function getApiRequestQueryParams(?Token $token): array
    {
        return [];
    }

    public function getRefreshToken(OAuth2Token $accessToken): AccessTokenInterface|OAuth2Token|null
    {
        $refreshToken = $accessToken->getRefreshToken();

        if ($refreshToken) {
            return $this->getAccessToken('refresh_token', [
                'refresh_token' => $refreshToken,
            ]);
        }

        return null;
    }

    public function refreshToken(Token $token, bool $force = false): ?Token
    {
        $token = $this->_reloadToken($token);

        if (!$this->_tokenNeedsRefresh($token, $force)) {
            return $token;
        }

        $mutexName = $this->_getRefreshMutexName($token);

        if (!$mutexName) {
            return $this->_performTokenRefresh($token, $force);
        }

        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire($mutexName, 30)) {
            Auth::error('Unable to acquire token refresh lock for “{provider}” (token #{id}). Reloading token from the database.', [
                'provider' => get_class($this),
                'id' => $token->id,
            ]);

            return $this->_reloadToken($token);
        }

        try {
            $token = $this->_reloadToken($token);

            if (!$this->_tokenNeedsRefresh($token, $force)) {
                return $token;
            }

            return $this->_performTokenRefresh($token, $force);
        } finally {
            $mutex->release($mutexName);
        }
    }

    public function getApiRequest(string $method = 'GET', string $uri = '', ?Token $token, array $options = [], bool $forceRefresh = true): mixed
    {
        $originalOptions = $options;

        try {
            // Check if the token needs to be refreshed. This isn't the most reliable thing for most
            // providers, as it seems in practice the expiry on tokens is largely ignored, or just
            // not used. But let's do best practices anyway! Do this first, as the URL can include the token.
            $token = $this->refreshToken($token);
            $accessToken = $token->getToken();

            // Normalise the URL and query params
            $baseUri = ArrayHelper::remove($options, 'base_uri', $this->getResolvedBaseApiUrl($token));

            // For cases where we want to pass in an absolute URL
            if (UrlHelper::isAbsoluteUrl($uri) || !$baseUri) {
                $url = $uri;
            } else {
                // With no endpoint, use the base URL exactly as given, as a slash can make it a different address
                $url = $uri === '' ? $baseUri : rtrim($baseUri, '/') . '/' . ltrim($uri, '/');
            }

            $params = $this->getApiRequestQueryParams($token);

            $query = ArrayHelper::remove($options, 'query');

            // Guzzle also takes the query as a string, which is how a name can be repeated
            if (is_string($query) || $query instanceof Stringable) {
                $query = ltrim((string)$query, '?&');
                [$url, $fragment] = array_pad(explode('#', $url, 2), 2, null);
                $url .= ($query !== '' ? (str_contains($url, '?') ? '&' : '?') . $query : '') . ($fragment !== null ? "#$fragment" : '');
            } elseif ($query) {
                $params = array_merge($params, $query);
            }

            $url = $this->_addQueryParams($url, $params);

            // League can't pass on options that control the transfer, such as `timeout`, so they're set on the HTTP client
            $transferOptions = array_intersect_key($options, array_flip([
                'allow_redirects', 'cert', 'connect_timeout', 'cookies', 'curl', 'debug', 'decode_content', 'delay',
                'expect', 'force_ip_resolve', 'on_headers', 'on_stats', 'progress', 'proxy',
                'read_timeout', 'sink', 'ssl_key', 'stream', 'timeout', 'verify',
            ]));

            $options = array_diff_key($options, $transferOptions);

            // Normalise passing in `form_params`, `json` or `multipart`, like Guzzle normally would. For the first
            // two, that includes keeping a `Content-Type` that's already set, as some APIs have their own type of JSON.
            $hasContentType = in_array('content-type', array_map('strtolower', array_keys($options['headers'] ?? [])), true);

            if (isset($options['json'])) {
                $json = ArrayHelper::remove($options, 'json');
                $options['body'] = Json::encode($json);

                if (!$hasContentType) {
                    $options['headers']['Content-Type'] = 'application/json';
                }
            }

            if ($formParams = ArrayHelper::remove($options, 'form_params')) {
                $options['body'] = http_build_query($formParams, '', '&');

                if (!$hasContentType) {
                    $options['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
                }
            }

            if ($multipart = ArrayHelper::remove($options, 'multipart')) {
                $boundary = ArrayHelper::remove($options, 'boundary');

                // Like Guzzle, accept a list of parts as well as an already-built stream and its boundary
                if (is_array($multipart)) {
                    $multipart = new MultipartStream($multipart, $boundary);
                }

                if ($multipart instanceof MultipartStream) {
                    $boundary = $multipart->getBoundary();
                }

                $options['body'] = $multipart;
                $options['headers']['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
            }

            // Perform the actual request
            $request = $this->getAuthenticatedRequest($method, $url, $accessToken, $options);

            // League sends its own `Authorization` header alongside one from the caller, so keep just the caller's
            foreach ($options['headers'] ?? [] as $name => $value) {
                if (strtolower((string)$name) === 'authorization') {
                    $request = $request->withHeader($name, $value);
                }
            }

            // Don't use `getParsedResponse()`, some providers wrap their own exceptions that replace Guzzle `BadResponseException`
            // exceptions which has all the good bits like status codes. Instead, we want that exception thrown to be handled upstream.
            // And of course, so they're properly handled by providers, still call `parseResponse()` and `checkResponse()`.
            $response = $transferOptions ? $this->_getResponseWithOptions($request, $transferOptions) : $this->getResponse($request);
            $parsed = $this->parseResponse($response);

            $this->checkResponse($response, $parsed);

            return $parsed;
        } catch (Throwable $e) {
            // Refresh already failed permanently — do not retry the API with a deleted token.
            if ($e instanceof OAuthTokenRefreshException) {
                throw $e;
            }

            // Request exceptions include the full URL, which can hold the token for providers that send it as a query param
            $this->_redactExceptionMessage($e, $token);

            Auth::error('An error was thrown for an API request for “{provider}”: “{message}” {file}:{line}', [
                'provider' => get_class($this),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            // If this has failed as unauthorized, assume it's because the token needs refreshing
            if ($e->getCode() === 401 && $forceRefresh) {
                $failedAccessToken = $token->accessToken ?? null;
                $token = $this->_reloadToken($token);

                // Another process may have already refreshed the token. Compare access token
                // strings — do not use expiry metadata here. Providers like Salesforce often omit
                // `expires_in`, so `_tokenNeedsRefresh($token, false)` would always be false and
                // we'd skip the refresh, then retry with the same dead token.
                if ($failedAccessToken && $token->accessToken && $token->accessToken !== $failedAccessToken) {
                    return $this->getApiRequest($method, $uri, $token, $originalOptions, false);
                }

                $this->refreshToken($token, true);

                // Reload again in case another process refreshed while we were waiting on the lock
                $token = $this->_reloadToken($token);

                // Then try again, with the latest access token
                return $this->getApiRequest($method, $uri, $token, $originalOptions, false);
            }

            // The error response itself was asked for, and an expired token has been ruled out
            if (($originalOptions['http_errors'] ?? true) === false && $e instanceof BadResponseException) {
                return $this->parseResponse($e->getResponse());
            }

            // Otherwise, throw the error as normal to allow plugins upstream to handle it
            throw $e;
        }
    }


    // Private Methods
    // =========================================================================

    private function _getResponseWithOptions(RequestInterface $request, array $options): ResponseInterface
    {
        $httpClient = $this->getHttpClient();

        // Only for this request, as the same client is used to refresh the token
        $this->setHttpClient(new Client(array_merge($httpClient->getConfig(), $options)));

        try {
            return $this->getResponse($request);
        } finally {
            $this->setHttpClient($httpClient);
        }
    }

    /**
     * Adds params to a URL, replacing any with the same name. The rest of its query string is left as it was written,
     * because parsing it would lose repeated names and change dots in names to underscores.
     */
    private function _addQueryParams(string $url, array $params): string
    {
        if (!$params) {
            return $url;
        }

        [$url, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$url, $query] = array_pad(explode('?', $url, 2), 2, '');

        $pairs = array_filter(explode('&', $query), function($pair) use ($params) {
            $name = urldecode(explode('=', $pair, 2)[0]);

            return $pair !== '' && !array_key_exists(explode('[', $name, 2)[0], $params);
        });

        $pairs[] = UrlHelper::buildQuery($params);

        return $url . '?' . implode('&', array_filter($pairs, fn($pair) => $pair !== '')) . ($fragment !== null ? "#$fragment" : '');
    }

    private function _reloadToken(?Token $token): ?Token
    {
        if (!$token) {
            return null;
        }

        $tokens = Auth::getInstance()->getTokens();

        if ($token->id) {
            return $tokens->getTokenById($token->id) ?? $token;
        }

        if ($token->ownerHandle && $token->reference) {
            return $tokens->getTokenByOwnerReference($token->ownerHandle, $token->reference) ?? $token;
        }

        return $token;
    }

    private function _getRefreshMutexName(Token $token): ?string
    {
        if ($token->id) {
            return 'auth-token-refresh-' . $token->id;
        }

        if ($token->ownerHandle && $token->reference) {
            return 'auth-token-refresh-' . $token->ownerHandle . '-' . $token->reference;
        }

        return null;
    }

    private function _tokenNeedsRefresh(Token $token, bool $force): bool
    {
        $accessToken = $token->getToken();

        if (!$accessToken instanceof OAuth2Token) {
            return false;
        }

        return $force || ($accessToken->getExpires() && $accessToken->hasExpired());
    }

    private function _performTokenRefresh(Token $token, bool $force): ?Token
    {
        $accessToken = $token->getToken();

        try {
            if ($force || ($accessToken->getExpires() && $accessToken->hasExpired())) {
                $newAccessToken = $this->getRefreshToken($accessToken);

                if ($newAccessToken) {
                    $previousAccessToken = $token->accessToken;

                    Auth::getInstance()->getTokens()->refreshToken($token, $newAccessToken);
                    $this->_keepRefreshedToken($token, $previousAccessToken);

                    return $token;
                }
            }
        } catch (Throwable $e) {
            $this->_redactExceptionMessage($e, $token);

            $message = $e->getMessage();

            Auth::error('Unable to refresh token for “{provider}” (token #{id}): “{message}” {file}:{line}', [
                'provider' => get_class($this),
                'id' => $token->id,
                'message' => $message,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            // Permanent rejection (revoked, Testing-mode 7-day expiry, rotated, etc.) —
            // drop the stored token so isConnected()-style checks flip and callers reconnect.
            if ($this->_isInvalidGrant($message) || $this->_hasInvalidGrantCode($e)) {
                if (Craft::$app->getDb()->getTransaction()) {
                    $this->_deleteRefusedTokenAfterTransaction($token, $e);
                } elseif ($newToken = $this->_deleteRefusedToken($token, $e)) {
                    return $newToken;
                }

                throw new OAuthTokenRefreshException(
                    'OAuth refresh token is no longer valid. Reconnect the integration to continue.',
                    (int)$e->getCode(),
                    $e
                );
            }
        }

        return $this->_reloadToken($token);
    }

    private function _keepRefreshedToken(Token $token, ?string $previousAccessToken): void
    {
        $db = Craft::$app->getDb();

        if (!$token->id || !$db->getTransaction()) {
            return;
        }

        // Craft saves elements in a transaction. If that's rolled back, so is the new token, but the provider may have
        // already replaced the old one. Save it again if the old one comes back.
        $token = clone $token;

        $db->onAfterTransaction(function() use ($token, $previousAccessToken) {
            // An exception here would hide the error that made the save fail
            try {
                $tokens = Auth::getInstance()->getTokens();
                $storedToken = $tokens->getTokenById($token->id);

                if ($storedToken && $storedToken->accessToken === $previousAccessToken) {
                    $tokens->saveToken($token);
                }
            } catch (Throwable $e) {
                $this->_redactExceptionMessage($e, $token);

                Auth::error('Unable to keep the refreshed token for “{provider}” (token #{id}): “{message}” {file}:{line}', [
                    'provider' => get_class($this),
                    'id' => $token->id,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        });
    }

    private function _redactExceptionMessage(Throwable $e, ?Token $token): void
    {
        $secrets = [$token?->accessToken, $token?->refreshToken];

        // Tokens built in memory may only have the League token object populated
        $accessToken = $token?->getToken();

        if ($accessToken instanceof OAuth2Token) {
            $secrets[] = $accessToken->getToken();
            $secrets[] = $accessToken->getRefreshToken();
        }

        ExceptionMessage::redact($e, $secrets);
    }

    private function _deleteRefusedToken(Token $token, Throwable $e): ?Token
    {
        // Another process may have replaced the refresh token while this request was being made, so use that one
        $storedToken = Craft::$app->getDb()->useMaster(fn() => $this->_reloadToken($token));

        if ($storedToken->refreshToken !== $token->refreshToken) {
            return $storedToken;
        }

        Auth::error('Token refresh failed with invalid_grant for “{provider}” (token #{id}). The refresh token is no longer valid; deleting stored token so the owner can reconnect.', [
            'provider' => get_class($this),
            'id' => $token->id,
        ]);

        $tokens = Auth::getInstance()->getTokens();

        if ($tokens->hasEventHandlers(Tokens::EVENT_TOKEN_REFRESH_FAILED)) {
            $tokens->trigger(Tokens::EVENT_TOKEN_REFRESH_FAILED, new TokenEvent([
                'token' => $token,
                'exception' => $e,
            ]));
        }

        $tokens->deleteToken($token);

        return null;
    }

    private function _deleteRefusedTokenAfterTransaction(Token $token, Throwable $e): void
    {
        // In a transaction, the stored token can be out of date when it's read, and deleting it can be rolled back
        $token = clone $token;

        Craft::$app->getDb()->onAfterTransaction(function() use ($token, $e) {
            // An exception here would hide the error that made the save fail
            try {
                // It may have been refused more than once
                if ($token->id && !Craft::$app->getDb()->useMaster(fn() => Auth::getInstance()->getTokens()->getTokenById($token->id))) {
                    return;
                }

                $this->_deleteRefusedToken($token, $e);
            } catch (Throwable $error) {
                $this->_redactExceptionMessage($error, $token);

                Auth::error('Unable to delete the refused token for “{provider}” (token #{id}): “{message}” {file}:{line}', [
                    'provider' => get_class($this),
                    'id' => $token->id,
                    'message' => $error->getMessage(),
                    'file' => $error->getFile(),
                    'line' => $error->getLine(),
                ]);
            }
        });
    }

    private function _hasInvalidGrantCode(Throwable $e): bool
    {
        // Some providers' messages only have the description
        $body = method_exists($e, 'getResponseBody') ? $e->getResponseBody() : null;

        if ($body instanceof ResponseInterface) {
            $body = (string)$body->getBody();
        }

        if (is_string($body)) {
            $body = Json::decodeIfJson($body);
        }

        // Heroku has the code in `id`, and SoundCloud in `message`
        return is_array($body) && in_array('invalid_grant', [$body['error'] ?? null, $body['id'] ?? null, $body['message'] ?? null], true);
    }

    private function _isInvalidGrant(string $message): bool
    {
        $normalized = strtolower($message);

        return str_contains($normalized, 'invalid_grant')
            || str_contains($normalized, 'token has been expired or revoked');
    }
}
