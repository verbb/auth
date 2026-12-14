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
    $vendorDir = getenv('VERBB_AUTH_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';

    require $vendorDir . '/autoload.php';
    require $vendorDir . '/yiisoft/yii2/Yii.php';
    require $vendorDir . '/craftcms/cms/src/Craft.php';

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
    use GuzzleHttp\Psr7\Response as HttpResponse;
    use verbb\auth\base\OAuthProviderInterface;
    use verbb\auth\base\OAuthProviderTrait;
    use verbb\auth\providers\StackExchange;
    use verbb\auth\services\OAuthTransactions;
    use yii\caching\ArrayCache;
    use yii\web\CookieCollection;
    use yii\web\Response;

    class FixtureRequest extends yii\web\Request
    {
        public array $params = [];
        public CookieCollection $fixtureCookies;

        public function getQueryParams(): array
        {
            return $this->params;
        }

        public function getBodyParams(): array
        {
            return [];
        }

        public function getParam(string $name, mixed $defaultValue = null): mixed
        {
            return $this->params[$name] ?? $defaultValue;
        }

        public function getHostInfo(): string
        {
            return 'https://site.test';
        }

        public function getBaseUrl(): string
        {
            return '';
        }

        public function getReferrer(): string
        {
            return 'https://site.test/start';
        }

        public function getIsSecureConnection(): bool
        {
            return true;
        }

        public function getCookies(): CookieCollection
        {
            return $this->fixtureCookies;
        }
    }

    class FixtureSession extends ArrayObject
    {
        public function set(string $key, mixed $value): void
        {
            $this[$key] = $value;
        }
    }

    class FixtureApp
    {
        public string $charset = 'UTF-8';
        public string $language = 'en-US';
        private array $services;

        public function __construct()
        {
            Craft::$app = Yii::$app = $this;

            $this->services = [
                'getCache' => new ArrayCache(),
                'getRequest' => new FixtureRequest(),
                'getResponse' => new Response(),
                'getSession' => new FixtureSession(),
                'getSecurity' => new yii\base\Security(),
                'getUser' => new class {
                    public function getId(): int
                    {
                        return 42;
                    }
                },
                'getMutex' => new class {
                    public function acquire(): bool
                    {
                        return true;
                    }

                    public function release(): bool
                    {
                        return true;
                    }
                },
                'getConfig' => new class {
                    public function getGeneral(): object
                    {
                        return (object)['useSecureCookies' => true, 'defaultCookieDomain' => '', 'sameSiteCookieValue' => 'Lax'];
                    }
                },
            ];
        }

        public function __call(string $name, array $arguments): mixed
        {
            return $this->services[$name] ?? throw new BadMethodCallException($name);
        }

        public function has(string $id): bool
        {
            return false;
        }
    }

    // Consume always passes its scopes as a list, even when there aren't any.
    class FixtureClient implements OAuthProviderInterface
    {
        use OAuthProviderTrait;

        public array $fixtureScopes = [''];

        public static function getOAuthProviderClass(): string
        {
            return StackExchange::class;
        }

        public function getAuthorizationUrlOptions(): array
        {
            return ['scope' => $this->fixtureScopes];
        }
    }

    function check(string $label, bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException("Failed: {$label}");
        }

        echo "{$label}: PASS\n";
    }

    function client(array $scopes = ['']): FixtureClient
    {
        $client = new FixtureClient();
        $client->clientId = 'fixture-client';
        $client->clientSecret = 'fixture-secret';
        $client->redirectUri = 'https://site.test/callback';
        $client->fixtureScopes = $scopes;

        return $client;
    }

    function begin(FixtureClient $client): array
    {
        $url = $client->getAuthorizationUrl();
        $response = (new OAuthTransactions())->begin('consume', $client, 1, ['id' => 1], $url);
        parse_str((string)parse_url($response->getHeaders()->get('location'), PHP_URL_QUERY), $query);

        return $query;
    }

    $app = new FixtureApp();
    $request = $app->getRequest();
    $request->fixtureCookies = new CookieCollection();

    $client = client();
    $first = begin($client);
    check('Connecting starts with a state', is_string($first['state'] ?? null) && strlen($first['state']) >= 32);
    check('Auth keeps the state that was sent', $client->getOAuthTransactionData()['state'] === $first['state']);
    check('Client details are sent', $first['client_id'] === 'fixture-client' && $first['response_type'] === 'code' && $first['redirect_uri'] === 'https://site.test/callback');
    check('Each attempt gets a new state', begin($client)['state'] !== $first['state']);
    check('Custom scopes are sent as text', begin(client(['read_inbox,no_expiry']))['scope'] === 'read_inbox,no_expiry');

    // The whole round trip, with the state check left in place.
    $client = client();
    $state = begin($client)['state'];

    foreach ($app->getResponse()->getCookies() as $cookie) {
        $request->fixtureCookies->add($cookie);
    }

    $request->params = ['code' => 'fixture-code', 'state' => $state];
    $transaction = (new OAuthTransactions())->claim('consume');
    $callbackClient = client();
    $callbackClient->setOAuthTransactionData($transaction['providerData']);
    $callbackClient->getOAuthProvider()->setHttpClient(new Client(['handler' => HandlerStack::create(new MockHandler([
        new HttpResponse(200, ['Content-Type' => 'text/plain'], 'access_token=fixture-token&expires=86400'),
    ]))]));
    check('The callback with that state gets a token', $callbackClient->getAccessToken()?->getToken() === 'fixture-token');

    foreach (['missing' => [], 'different' => ['state' => 'other-state']] as $label => $params) {
        $request->params = ['code' => 'fixture-code'] + $params;

        try {
            $callbackClient->getAccessToken();
            $rejected = false;
        } catch (Exception $e) {
            $rejected = str_contains($e->getMessage(), 'Invalid callback state');
        }

        check("A {$label} state is still refused", $rejected);
    }
}
