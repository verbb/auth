<?php
namespace verbb\auth {
    class Auth
    {
        public static function error(...$args): void
        {
        }
    }
}

namespace {
    $vendorDir = getenv('VERBB_AUTH_TEST_VENDOR') ?: dirname(__DIR__, 2) . '/vendor';

    require $vendorDir . '/autoload.php';
    require $vendorDir . '/yiisoft/yii2/Yii.php';
    require $vendorDir . '/craftcms/cms/src/Craft.php';

    // Load Auth from this checkout before any copy installed in the test vendor tree.
    spl_autoload_register(static function(string $class): void {
        $prefix = 'verbb\\auth\\';

        if (str_starts_with($class, $prefix)) {
            $path = dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($path)) {
                require $path;
            }
        }
    }, true, true);

    use Firebase\JWT\JWT;
    use GuzzleHttp\Client;
    use GuzzleHttp\Handler\MockHandler;
    use GuzzleHttp\HandlerStack;
    use GuzzleHttp\Middleware;
    use GuzzleHttp\Psr7\Response;
    use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
    use League\OAuth2\Client\Token\AccessToken;
    use verbb\auth\base\OAuthProviderInterface;
    use verbb\auth\base\OAuthProviderTrait;
    use verbb\auth\models\UserProfile;
    use verbb\auth\providers\Telegram;

    const BOT_ID = '1234567890';
    const CLIENT_SECRET = 'fixture-only-client-secret';
    const CALLBACK = 'https://site.test/callback';

    set_error_handler(static function(int $severity, string $message, string $file, int $line): bool {
        if ($severity & (E_DEPRECATED | E_USER_DEPRECATED)) {
            return true;
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    Craft::$app = new class {
        public array $params = [];

        public function getRequest(): self
        {
            return $this;
        }

        public function getParam(string $name): mixed
        {
            return $this->params[$name] ?? null;
        }

        public function getReferrer(): ?string
        {
            return null;
        }

        public function getHostInfo(): string
        {
            return 'https://site.test';
        }

        public function getBaseUrl(): string
        {
            return '';
        }
    };

    class FixtureOwner implements OAuthProviderInterface
    {
        use OAuthProviderTrait;

        public static function getOAuthProviderClass(): string
        {
            return Telegram::class;
        }
    }

    class Keys
    {
        public static array $private = [];
        public static array $public = [];

        public static function encode(string $value): string
        {
            return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        }

        public static function generate(): void
        {
            foreach (['rsa', 'other-rsa'] as $id) {
                $key = openssl_pkey_new(['private_key_bits' => 2048]);
                openssl_pkey_export($key, self::$private[$id]);
                $rsa = openssl_pkey_get_details($key)['rsa'];
                self::$public[$id] = ['kty' => 'RSA', 'alg' => 'RS256', 'kid' => $id, 'n' => self::encode($rsa['n']), 'e' => self::encode($rsa['e'])];
            }

            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            openssl_pkey_export($key, self::$private['ec']);
            $ec = openssl_pkey_get_details($key)['ec'];
            self::$public['ec'] = ['kty' => 'EC', 'alg' => 'ES256', 'kid' => 'ec', 'crv' => 'P-256', 'x' => self::encode($ec['x']), 'y' => self::encode($ec['y'])];
        }

        /** The same mix of key types as Telegram's live key set. */
        public static function published(): array
        {
            return ['keys' => [
                self::$public['rsa'],
                self::$public['ec'],
                ['kty' => 'OKP', 'alg' => 'EdDSA', 'kid' => 'eddsa', 'crv' => 'Ed25519', 'x' => self::encode(str_repeat('a', 32))],
                ['kty' => 'EC', 'alg' => 'ES256K', 'kid' => 'es256k', 'crv' => 'secp256k1', 'x' => self::encode(str_repeat('a', 32)), 'y' => self::encode(str_repeat('b', 32))],
            ]];
        }
    }

    function check(string $label, bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException("Failed: {$label}");
        }

        echo "{$label}: PASS\n";
    }

    function json(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    function owner(array $responses = [], ?array &$history = null, string $clientId = BOT_ID): FixtureOwner
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        $owner = new FixtureOwner();
        $owner->clientId = $clientId;
        $owner->clientSecret = CLIENT_SECRET;
        $owner->redirectUri = CALLBACK;
        $owner->getOAuthProvider()->setHttpClient(new Client(['handler' => $stack]));

        return $owner;
    }

    function claims(array $changes = []): array
    {
        $claims = array_replace([
            'iss' => 'https://oauth.telegram.org',
            'aud' => BOT_ID,
            'sub' => '1234123412341234123',
            'iat' => time(),
            'exp' => time() + 3600,
            'id' => 987654321,
            'name' => 'Test Person',
            'given_name' => 'Test',
            'family_name' => 'Person',
            'preferred_username' => 'testperson',
            'picture' => 'https://example.test/picture.jpg',
        ], $changes);

        return array_filter($claims, static fn($value) => $value !== null);
    }

    function idToken(array $changes = [], string $key = 'rsa', string $alg = 'RS256', ?string $kid = null): string
    {
        return JWT::encode(claims($changes), Keys::$private[$key], $alg, $kid ?? $key);
    }

    function profile(mixed $idToken, ?array $keys = null, string $clientId = BOT_ID): UserProfile
    {
        $provider = owner([json($keys ?? Keys::published())], clientId: $clientId)->getOAuthProvider();

        return new UserProfile($provider->getResourceOwner(new AccessToken(['access_token' => 'fixture-token', 'id_token' => $idToken])));
    }

    function refused(mixed $idToken, ?array $keys = null): bool
    {
        try {
            profile($idToken, $keys);
        } catch (IdentityProviderException $e) {
            return !is_string($idToken) || $idToken === '' || !str_contains($e->getMessage(), $idToken);
        }

        return false;
    }

    Keys::generate();

    // Connecting
    $owner = owner();
    $url = $owner->getAuthorizationUrl();
    parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
    $transaction = $owner->getOAuthTransactionData();
    check('Sign-in opens on Telegram', str_starts_with($url, 'https://oauth.telegram.org/auth?'));
    check('The documented parameters are sent', $query['client_id'] === BOT_ID && $query['response_type'] === 'code' && $query['redirect_uri'] === CALLBACK && $query['scope'] === 'openid profile');
    check('Auth keeps the state that was sent', strlen($query['state']) >= 32 && $transaction['state'] === $query['state'] && $transaction['transactionKey'] === $query['state']);
    check('PKCE is used', $query['code_challenge_method'] === 'S256' && $query['code_challenge'] === Keys::encode(hash('sha256', $transaction['pkceCode'], true)));
    check('Parameters from the old login are gone', !array_intersect(['bot_id', 'embed', 'origin', 'return_to', 'request_access', 'approval_prompt'], array_keys($query)));

    // Older setup instructions had people enter the bot's access token as the Client ID.
    $url = owner(clientId: BOT_ID . ':fixture-only-bot-token')->getAuthorizationUrl();
    parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
    check('A bot token in the Client ID is never put in the URL', !str_contains($url, 'fixture-only-bot-token') && $query['client_id'] === BOT_ID);

    // The callback
    $owner = owner([json(['access_token' => 'fixture-token', 'token_type' => 'Bearer', 'expires_in' => 3600, 'id_token' => idToken()]), json(Keys::published())], $history);
    $owner->setOAuthTransactionData($transaction);
    Craft::$app->params = ['code' => 'fixture-code', 'state' => $transaction['state']];
    $token = $owner->getAccessToken();
    $request = $history[0]['request'];
    parse_str((string)$request->getBody(), $body);
    check('The code is exchanged with Telegram', $request->getMethod() === 'POST' && (string)$request->getUri() === 'https://oauth.telegram.org/token' && $token->getToken() === 'fixture-token');
    check('Credentials are sent as documented', $request->getHeaderLine('Authorization') === 'Basic ' . base64_encode(BOT_ID . ':' . CLIENT_SECRET) && !isset($body['client_secret']));
    ksort($body);
    check('The documented values are exchanged', $body === [
        'client_id' => BOT_ID,
        'code' => 'fixture-code',
        'code_verifier' => $transaction['pkceCode'],
        'grant_type' => 'authorization_code',
        'redirect_uri' => CALLBACK,
    ]);

    $profile = new UserProfile($owner->getOAuthProvider()->getResourceOwner($token));
    check('Keys come from Telegram', count($history) === 2 && (string)$history[1]['request']->getUri() === 'https://oauth.telegram.org/.well-known/jwks.json');
    check('The ID is the Telegram user ID, not the new sub value', $profile->id === 987654321);
    check('Profile details are read', $profile->name === 'Test Person' && $profile->firstName === 'Test' && $profile->lastName === 'Person' && $profile->username === 'testperson' && $profile->avatar === 'https://example.test/picture.jpg');
    check('Saved field mappings still work', $profile->first_name === 'Test' && $profile->last_name === 'Person' && $profile->photo_url === 'https://example.test/picture.jpg');
    check('Telegram has no email', $profile->email === null);

    foreach (['missing' => [], 'different' => ['state' => 'other-state']] as $label => $params) {
        $owner = owner([], $history);
        $owner->setOAuthTransactionData($transaction);
        Craft::$app->params = ['code' => 'fixture-code'] + $params;

        try {
            $owner->getAccessToken();
            $rejected = false;
        } catch (Exception) {
            $rejected = $history === [];
        }

        check("A {$label} state is refused before the exchange", $rejected);
    }

    // Telegram reports this with a 200 status.
    foreach ([200, 400] as $status) {
        $owner = owner([json(['error' => 'invalid_grant'], $status)]);

        try {
            $owner->getOAuthProvider()->getAccessToken('authorization_code', ['code' => 'fixture-code']);
            $message = null;
        } catch (IdentityProviderException $e) {
            $message = $e->getMessage();
        }

        check("Telegram's own error is reported ({$status})", $message === 'invalid_grant');
    }

    // Identity tokens
    check('An ES256 token is accepted', profile(idToken([], 'ec', 'ES256'))->id === 987654321);
    check('A list of audiences is accepted', profile(idToken(['aud' => [BOT_ID]]))->id === 987654321);
    check('A numeric audience is accepted', profile(idToken(['aud' => (int)BOT_ID]))->id === 987654321);
    check('A clock a few seconds behind is accepted', profile(idToken(['iat' => time() + 20]))->id === 987654321);
    check('The clock allowance is not left on for other providers', JWT::$leeway === 0);
    check('A bot token in the Client ID still matches the audience', profile(idToken(), clientId: BOT_ID . ':fixture-only-bot-token')->id === 987654321);

    $sparse = profile(idToken(['name' => null, 'given_name' => null, 'family_name' => null, 'preferred_username' => null, 'picture' => null]));
    check('Optional details may be missing', $sparse->id === 987654321 && $sparse->name === null && $sparse->username === null && $sparse->avatar === null);

    $hmac = JWT::encode(claims(), CLIENT_SECRET . str_repeat('x', 32), 'HS256', 'rsa');
    $publicKeyHmac = JWT::encode(claims(), openssl_pkey_get_details(openssl_pkey_get_private(Keys::$private['rsa']))['key'], 'HS256', 'rsa');
    [$header, $payload, $signature] = explode('.', idToken());
    $refusals = [
        'missing' => null,
        'empty' => '',
        'malformed' => 'not-a-token',
        'list' => [idToken()],
        'unsigned' => Keys::encode('{"alg":"none","kid":"rsa","typ":"JWT"}') . '.' . $payload . '.',
        'tampered' => $header . '.' . Keys::encode(json_encode(claims(['id' => 1]))) . '.' . $signature,
        'forged key' => idToken([], 'other-rsa', 'RS256', 'rsa'),
        'unknown key' => idToken([], 'other-rsa'),
        'shared secret' => $hmac,
        'public key as secret' => $publicKeyHmac,
        'other issuer' => idToken(['iss' => 'https://oauth.telegram.org.evil.test']),
        'no issuer' => idToken(['iss' => null]),
        'other bot' => idToken(['aud' => '999']),
        'partly matching bot' => idToken(['aud' => BOT_ID . '1']),
        'no audience' => idToken(['aud' => null]),
        'expired' => idToken(['iat' => time() - 7200, 'exp' => time() - 3600]),
        'no expiry' => idToken(['exp' => null]),
        'no user ID' => idToken(['id' => null]),
        'text user ID' => idToken(['id' => '555 OR 1']),
        'negative user ID' => idToken(['id' => -555]),
        'decimal user ID' => idToken(['id' => 555.5]),
        'true user ID' => idToken(['id' => true]),
        'zero user ID' => idToken(['id' => 0]),
    ];

    foreach ($refusals as $label => $idToken) {
        check("Identity token refused: {$label}", refused($idToken));
    }

    foreach (['no keys' => ['keys' => []], 'no usable keys' => ['keys' => [['kty' => 'OKP', 'alg' => 'EdDSA', 'kid' => 'rsa']]], 'unexpected response' => ['ok' => false]] as $label => $keys) {
        check("Identity token refused with {$label}", refused(idToken(), $keys));
    }
}
