<?php
namespace verbb\auth {
    class Auth
    {
        public static array $errors = [];
        public static ?object $tokens = null;

        public static function getInstance(): object
        {
            return new class {
                public function getTokens(): object
                {
                    return Auth::$tokens;
                }
            };
        }

        public static function error(string $message, array $params = []): void
        {
            self::$errors[] = [$message, $params];
        }
    }
}

namespace {
    $vendorDir = getenv('VERBB_AUTH_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';

    require $vendorDir . '/autoload.php';
    require $vendorDir . '/yiisoft/yii2/Yii.php';
    require $vendorDir . '/craftcms/cms/src/Craft.php';

    // Load Auth from this checkout before any copy installed in the test vendor tree.
    spl_autoload_register(static function(string $class): void {
        $prefix = 'verbb\\auth\\';

        if (str_starts_with($class, $prefix)) {
            $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($path)) {
                require $path;
            }
        }
    }, true, true);

    use GuzzleHttp\Client;
    use GuzzleHttp\Handler\MockHandler;
    use GuzzleHttp\HandlerStack;
    use GuzzleHttp\Middleware;
    use GuzzleHttp\Psr7\Response;
    use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
    use League\OAuth2\Client\Token\AccessToken;
    use verbb\auth\Auth;
    use verbb\auth\base\OAuthProviderTrait;
    use verbb\auth\exceptions\OAuthTokenRefreshException;
    use verbb\auth\models\Token;
    use verbb\auth\models\UserProfile;
    use verbb\auth\providers\Trello;

    // Records what Auth does with the stored token. Reloads find nothing, so the in-memory token is used.
    class FixtureTokens
    {
        public array $refreshed = [];
        public int $deleted = 0;

        public function getTokenById(int $id): mixed
        {
            return null;
        }

        public function getTokenByOwnerReference(string $ownerHandle, mixed $reference): mixed
        {
            return null;
        }

        public function refreshToken(Token $token, AccessToken $accessToken): bool
        {
            $token->accessToken = $accessToken->getToken();
            $token->refreshToken = $accessToken->getRefreshToken() ?: $token->refreshToken;
            $token->expires = $accessToken->getExpires();
            $token->setToken($accessToken);
            $this->refreshed[] = [$token->accessToken, $token->refreshToken];

            return true;
        }

        public function hasEventHandlers(string $name): bool
        {
            return false;
        }

        public function deleteToken(Token $token): bool
        {
            $this->deleted++;

            return true;
        }
    }

    class FixtureRequest
    {
        public array $params = [];

        public function getParam(string $name, mixed $default = null): mixed
        {
            return $this->params[$name] ?? $default;
        }

        public function getReferrer(): ?string
        {
            return null;
        }

        public function getBaseUrl(): string
        {
            return '';
        }

        public function getHostInfo(): string
        {
            return 'https://site.example.test';
        }
    }

    // Stands in for a plugin's integration, such as Formie's, using Auth's own connect and callback code.
    class FixtureIntegration
    {
        use OAuthProviderTrait;

        public array $authorizationOptions = [];

        public static function getOAuthProviderClass(): string
        {
            return Trello::class;
        }

        public function getAuthorizationUrlOptions(): array
        {
            return $this->authorizationOptions;
        }
    }

    Craft::$app = new class {
        public FixtureRequest $request;

        public function __construct()
        {
            $this->request = new FixtureRequest();
        }

        public function getRequest(): FixtureRequest
        {
            return $this->request;
        }

        public function getDb(): object
        {
            return new class {
                public function getTransaction(): ?object
                {
                    return null;
                }

                public function useMaster(callable $callback): mixed
                {
                    return $callback($this);
                }
            };
        }

        // `UrlHelper::buildQuery()` only reads the general config's `pathParam`.
        public function getConfig(): object
        {
            return new class {
                public function getGeneral(): object
                {
                    return (object)['pathParam' => 'p'];
                }
            };
        }
    };

    function check(string $label, bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException("Failed: {$label}");
        }

        echo "{$label}: PASS\n";
    }

    function jsonResponse(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    function tokenResponse(string $suffix): Response
    {
        return jsonResponse(200, [
            'access_token' => "fixture-access-{$suffix}",
            'refresh_token' => "fixture-refresh-{$suffix}",
            'expires_in' => 3600,
            'scope' => 'read:member:trello offline_access',
        ]);
    }

    function client(array $responses, array &$history): Client
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new Client(['handler' => $stack]);
    }

    function provider(array $responses, array &$history): Trello
    {
        return new Trello([
            'clientId' => 'fixture-client',
            'clientSecret' => 'fixture-secret',
            'redirectUri' => 'https://site.example.test/callback',
        ], ['httpClient' => client($responses, $history)]);
    }

    function integration(array $options = []): FixtureIntegration
    {
        $integration = new FixtureIntegration();
        $integration->clientId = 'fixture-client';
        $integration->clientSecret = 'fixture-secret';
        $integration->redirectUri = 'https://site.example.test/callback';
        $integration->authorizationOptions = $options;

        return $integration;
    }

    function scopesFor(array $options): array
    {
        $history = [];
        parse_str(parse_url(provider([], $history)->getAuthorizationUrl($options), PHP_URL_QUERY), $query);
        $scopes = explode(' ', $query['scope']);
        sort($scopes);

        return $scopes;
    }

    function storedToken(string $accessToken, ?string $refreshToken, int $expires): Token
    {
        $token = new Token();
        $token->accessToken = $accessToken;
        $token->refreshToken = $refreshToken;
        $token->setToken(new AccessToken(array_filter([
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires' => $expires,
        ])));

        return $token;
    }

    function caught(callable $callback): ?Throwable
    {
        try {
            $callback();
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    $tokenUrl = 'https://auth.atlassian.com/oauth/token';
    $history = [];

    // Connect. Trello requires PKCE and `prompt=consent`, and only documents these parameters.
    $integration = integration();
    $authUrl = $integration->getAuthorizationUrl();
    parse_str(parse_url($authUrl, PHP_URL_QUERY), $query);
    $transaction = $integration->getOAuthTransactionData();

    check('authorize: uses Atlassian’s authorization URL', str_starts_with($authUrl, 'https://auth.atlassian.com/authorize?'));
    check('authorize: sends the client, redirect and response type', $query['client_id'] === 'fixture-client' && $query['redirect_uri'] === 'https://site.example.test/callback' && $query['response_type'] === 'code');
    check('authorize: asks for consent', ($query['prompt'] ?? null) === 'consent' && !isset($query['approval_prompt']));
    check('authorize: sends state', ($query['state'] ?? '') !== '' && $query['state'] === $transaction['state']);
    check('authorize: sends an S256 challenge for the stored verifier', $query['code_challenge_method'] === 'S256' && $query['code_challenge'] === rtrim(strtr(base64_encode(hash('sha256', $transaction['pkceCode'], true)), '+/', '-_'), '='));
    check('authorize: verifier is a valid length', strlen($transaction['pkceCode']) >= 43 && strlen($transaction['pkceCode']) <= 128);

    // Scopes. Formie sends Trello's older scope names, and Consume joins its scopes and sends an empty one when none are set.
    $member = ['offline_access', 'read:member:trello'];
    $cards = ['offline_access', 'read:board:trello', 'read:member:trello', 'write:board:trello'];

    check('scopes: defaults read the account and allow refreshing', scopesFor([]) === $member);
    check('scopes: an empty scope still gets the defaults', scopesFor(['scope' => ['']]) === $member);
    check('scopes: older names are translated', scopesFor(['scope' => ['read', 'write', 'account']]) === $cards);
    check('scopes: older names in one string are translated', scopesFor(['scope' => ['read write']]) === $cards && scopesFor(['scope' => 'read,write,account']) === $cards);
    check('scopes: other scopes are kept without repeats', scopesFor(['scope' => ['read:organization:trello read:member:trello']]) === ['offline_access', 'read:member:trello', 'read:organization:trello']);

    // Callback. This is a separate request, so the verifier comes from the stored transaction.
    $integration = integration();
    $integration->setOAuthTransactionData($transaction);
    $integration->getOAuthProvider()->setHttpClient(client([tokenResponse('one')], $history));
    Craft::$app->request->params = ['code' => 'fixture-code', 'state' => $transaction['state']];
    $accessToken = $integration->getAccessToken();
    $request = $history[0]['request'];
    $body = json_decode((string)$request->getBody(), true);

    check('token: one POST to Atlassian’s token URL', count($history) === 1 && $request->getMethod() === 'POST' && (string)$request->getUri() === $tokenUrl);
    check('token: sends JSON', str_starts_with($request->getHeaderLine('Content-Type'), 'application/json'));
    check('token: sends the documented parameters', $body == [
        'client_id' => 'fixture-client',
        'client_secret' => 'fixture-secret',
        'grant_type' => 'authorization_code',
        'redirect_uri' => 'https://site.example.test/callback',
        'code' => 'fixture-code',
        'code_verifier' => $transaction['pkceCode'],
    ]);
    check('token: access, refresh and expiry are read', $accessToken->getToken() === 'fixture-access-one' && $accessToken->getRefreshToken() === 'fixture-refresh-one' && abs($accessToken->getExpires() - time() - 3600) < 5);

    $error = caught(fn() => provider([jsonResponse(400, ['error' => 'invalid_request', 'error_description' => 'authorization_code is invalid'])], $history)->getAccessToken('authorization_code', ['code' => 'bad']));
    check('token: Atlassian’s error is reported', $error instanceof IdentityProviderException && $error->getMessage() === 'invalid_request: authorization_code is invalid');

    $error = caught(fn() => provider([new Response(404, ['Content-Type' => 'text/html'], '<!DOCTYPE html><title>Sorry</title>')], $history)->getAccessToken('authorization_code', ['code' => 'bad']));
    check('token: an HTML error page isn’t used as the message', $error instanceof IdentityProviderException && $error->getMessage() === 'Not Found');

    // Profile
    $memberData = ['id' => 'fixture-member', 'email' => 'member@example.test', 'fullName' => 'Test Member', 'avatarUrl' => 'https://images.example.test/a'];
    $profile = new UserProfile(provider([jsonResponse(200, $memberData)], $history)->getResourceOwner($accessToken));
    $request = $history[0]['request'];

    check('profile: requests the member with a Bearer token', (string)$request->getUri() === 'https://api.trello.com/1/members/me' && $request->getHeaderLine('Authorization') === 'Bearer fixture-access-one');
    check('profile: details are read', $profile->id === 'fixture-member' && $profile->email === 'member@example.test' && $profile->name === 'Test Member' && $profile->photo === 'https://images.example.test/a');

    set_error_handler(static fn(int $type, string $message) => throw new ErrorException($message));
    $profile = new UserProfile(provider([jsonResponse(200, ['id' => 'fixture-member'])], $history)->getResourceOwner($accessToken));
    restore_error_handler();
    check('profile: missing details are null', $profile->id === 'fixture-member' && $profile->email === null && $profile->name === null && $profile->photo === null);

    $error = caught(fn() => provider([new Response(401, ['Content-Type' => 'text/plain; charset=utf-8'], 'invalid token')], $history)->getResourceOwner($accessToken));
    check('profile: Trello’s plain text error is reported', $error instanceof IdentityProviderException && $error->getMessage() === 'invalid token' && $error->getCode() === 401);

    // Create a card, as Formie does.
    Auth::$tokens = new FixtureTokens();
    $card = ['name' => 'Enquiry', 'desc' => 'Hello', 'pos' => 'bottom', 'idList' => 'fixture-list'];
    $result = provider([jsonResponse(200, ['id' => 'fixture-card'])], $history)->getApiRequest('POST', 'cards', storedToken('fixture-access-one', 'fixture-refresh-one', time() + 3600), ['json' => $card]);
    $request = $history[0]['request'];

    check('card: posted with a Bearer token and no key or token in the URL', $request->getMethod() === 'POST' && (string)$request->getUri() === 'https://api.trello.com/1/cards' && $request->getHeaderLine('Authorization') === 'Bearer fixture-access-one');
    check('card: details and response are intact', json_decode((string)$request->getBody(), true) === $card && $result === ['id' => 'fixture-card']);

    // Refresh tokens are single use, so the replacement has to be stored and used next time.
    $token = storedToken('fixture-access-old', 'fixture-refresh-old', time() - 60);
    provider([tokenResponse('two'), jsonResponse(200, []), tokenResponse('three')], $history)->getApiRequest('GET', 'members/me/boards', $token);
    $body = json_decode((string)$history[0]['request']->getBody(), true);

    check('refresh: an expired token is refreshed first', count($history) === 2 && (string)$history[0]['request']->getUri() === $tokenUrl && $body['grant_type'] === 'refresh_token' && $body['refresh_token'] === 'fixture-refresh-old' && $body['client_id'] === 'fixture-client' && $body['client_secret'] === 'fixture-secret');
    check('refresh: the request uses the new token', $history[1]['request']->getHeaderLine('Authorization') === 'Bearer fixture-access-two');
    check('refresh: the replacement refresh token is stored', Auth::$tokens->refreshed === [['fixture-access-two', 'fixture-refresh-two']]);

    provider([tokenResponse('three')], $history)->refreshToken($token, true);
    check('refresh: the next refresh uses the replacement', json_decode((string)$history[0]['request']->getBody(), true)['refresh_token'] === 'fixture-refresh-two');

    $token = storedToken('fixture-access-old', 'fixture-refresh-old', time() + 3600);
    $result = provider([new Response(401, ['Content-Type' => 'text/html'], '<!DOCTYPE html>'), tokenResponse('four'), jsonResponse(200, ['id' => 'fixture-card'])], $history)->getApiRequest('POST', 'cards', $token, ['json' => $card]);
    check('refresh: a rejected access token is refreshed and retried', count($history) === 3 && $history[2]['request']->getHeaderLine('Authorization') === 'Bearer fixture-access-four' && $result === ['id' => 'fixture-card']);

    // Atlassian rejects a used, expired or revoked refresh token with `unauthorized_client` instead of `invalid_grant`.
    Auth::$tokens = new FixtureTokens();
    $error = caught(fn() => provider([jsonResponse(403, ['error' => 'unauthorized_client', 'error_description' => 'refresh_token is invalid'])], $history)->getApiRequest('GET', 'members/me/boards', storedToken('fixture-access-old', 'fixture-refresh-dead', time() - 60)));
    check('refresh: a dead refresh token asks for a reconnect', $error instanceof OAuthTokenRefreshException);
    check('refresh: the dead connection is removed', Auth::$tokens->deleted === 1);

    // Anything else may be temporary or a settings mistake, so the connection is kept.
    foreach ([jsonResponse(401, ['error' => 'access_denied', 'error_description' => 'Unauthorized']), jsonResponse(503, ['error' => 'temporarily_unavailable'])] as $response) {
        $status = $response->getStatusCode();
        Auth::$tokens = new FixtureTokens();
        $kept = provider([$response], $history)->refreshToken(storedToken('fixture-access-old', 'fixture-refresh-old', time() - 60));
        check("refresh: a {$status} keeps the connection", $kept->refreshToken === 'fixture-refresh-old' && Auth::$tokens->deleted === 0);
    }
}
