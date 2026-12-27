<?php
namespace verbb\auth {
    class Auth
    {
        public static function getInstance(): object
        {
            return new class {
                public function getTokens(): object
                {
                    return new class {
                        public function getTokenById(int $id): mixed
                        {
                            return null;
                        }

                        public function getTokenByOwnerReference(string $ownerHandle, mixed $reference): mixed
                        {
                            return null;
                        }
                    };
                }
            };
        }

        public static function error(string $message, array $params = []): void
        {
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
    use GuzzleHttp\HandlerStack;
    use GuzzleHttp\Promise\Create;
    use GuzzleHttp\Psr7\Response;
    use League\OAuth2\Client\Token\AccessToken;
    use Psr\Http\Message\RequestInterface;
    use verbb\auth\base\CredentialsProviderTrait;
    use verbb\auth\base\OAuthProviderTrait;
    use verbb\auth\models\Token;
    use verbb\auth\providers\HubSpot;

    // Stands in for `config/guzzle.php` and the general config.
    class FixtureConfig
    {
        public array $guzzle = [];

        public function getConfigFromFile(string $filename): array
        {
            return $this->guzzle;
        }

        public function getGeneral(): object
        {
            return (object)['httpProxy' => null, 'pathParam' => 'p'];
        }
    }

    class FixtureOwner
    {
        use OAuthProviderTrait;

        public static function getOAuthProviderClass(): string
        {
            return HubSpot::class;
        }

        public function getToken(): ?Token
        {
            $token = new Token();
            $token->setToken(new AccessToken(['access_token' => 'fixture-access']));

            return $token;
        }
    }

    class FixtureCredentialsOwner
    {
        use CredentialsProviderTrait;

        public array $providerConfig = [];

        public function getCredentialsProviderConfig(): array
        {
            return $this->providerConfig;
        }
    }

    $config = new FixtureConfig();
    Craft::$app = new class($config) {
        public function __construct(private FixtureConfig $config)
        {
        }

        public function getConfig(): FixtureConfig
        {
            return $this->config;
        }

        public function getVersion(): string
        {
            return '5.0.0';
        }
    };

    function check(string $label, bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException("Failed: {$label}");
        }

        echo "{$label}: PASS\n";
    }

    /** A client that answers in memory and records the options each request was sent with. */
    function recordingClient(array &$sent, array $options = []): Client
    {
        return new Client(['handler' => HandlerStack::create(function(RequestInterface $request, array $options) use (&$sent) {
            $sent[] = $options;

            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{}'));
        })] + $options);
    }

    // Every request uses the options as written in the file, not only the first one.
    $cases = [
        'cURL options' => ['curl' => [CURLOPT_SSL_VERIFYPEER => true]],
        'several cURL options' => ['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_TCP_KEEPALIVE => 1]],
        'basic auth' => ['auth' => ['user', 'password']],
        'named options' => ['timeout' => 30, 'headers' => ['X-Fixture' => 'kept']],
    ];

    foreach ($cases as $label => $guzzle) {
        $config->guzzle = $guzzle;
        $sent = [];
        $owner = new FixtureOwner();
        $owner->getOAuthProvider()->setHttpClient(recordingClient($sent));

        foreach ([1, 2, 3] as $number) {
            $owner->request('GET', 'items');
        }

        check("Three requests are sent with {$label}", count($sent) === 3);

        foreach ($sent as $index => $options) {
            $actual = $owner->getOAuthProvider()->getHttpClient()->getConfig();

            foreach ($guzzle as $option => $value) {
                $used = $option === 'headers' ? array_intersect_key($actual['headers'], $value) : $options[$option];
                check('Request ' . ($index + 1) . " uses {$option} as written ({$label})", $used === $value);
            }
        }
    }

    // A client put on the provider between requests is used, along with its own options.
    $config->guzzle = ['curl' => [CURLOPT_SSL_VERIFYPEER => true]];
    $first = [];
    $second = [];
    $owner = new FixtureOwner();
    $owner->getOAuthProvider()->setHttpClient(recordingClient($first));
    $owner->request('GET', 'items');
    $owner->getOAuthProvider()->setHttpClient(recordingClient($second, ['timeout' => 5]));
    $owner->request('GET', 'items');
    $owner->request('GET', 'items');
    check('A replaced client is used for later requests', count($first) === 1 && count($second) === 2);
    check('A replaced client keeps its own options', array_column($second, 'timeout') === [5, 5]);
    check('A replaced client gets the options from the file once', array_column($second, 'curl') === [[CURLOPT_SSL_VERIFYPEER => true], [CURLOPT_SSL_VERIFYPEER => true]]);

    // Some owners wrap the client in a copy, such as to add timeouts.
    $config->guzzle = ['curl' => [CURLOPT_SSL_VERIFYPEER => true], 'auth' => ['user', 'password']];
    $sent = [];
    $owner = new class extends FixtureOwner {
        public function getClient(): Client
        {
            return new Client(['connect_timeout' => 3] + parent::getClient()->getConfig());
        }
    };
    $owner->getOAuthProvider()->setHttpClient(recordingClient($sent));

    foreach ([1, 2, 3] as $number) {
        $owner->request('GET', 'items');
    }

    check('A wrapped client gets the options from the file once', array_column($sent, 'curl') === array_fill(0, 3, $config->guzzle['curl']) && array_column($sent, 'auth') === array_fill(0, 3, $config->guzzle['auth']));
    check('A wrapped client keeps its own options', array_column($sent, 'connect_timeout') === [3, 3, 3]);

    // The provider's own cURL options are kept, and the file wins where both set one.
    $config->guzzle = ['curl' => [CURLOPT_TCP_KEEPALIVE => 1]];
    $sent = [];
    $owner = new FixtureOwner();
    $owner->getOAuthProvider()->setHttpClient(recordingClient($sent, ['curl' => [CURLOPT_TCP_KEEPALIVE => 0, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]]));
    $owner->request('GET', 'items');
    $owner->request('GET', 'items');
    check('The provider’s own cURL options are kept', array_column($sent, 'curl') === array_fill(0, 2, [CURLOPT_TCP_KEEPALIVE => 1, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]));

    // A list in the file replaces the client's rather than adding to it, so only the protocols in the file are allowed.
    $config->guzzle = ['allow_redirects' => ['protocols' => ['https']]];
    $sent = [];
    $owner = new FixtureOwner();
    $owner->getOAuthProvider()->setHttpClient(recordingClient($sent));
    $owner->request('GET', 'items');
    $owner->request('GET', 'items');
    $protocols = $owner->getOAuthProvider()->getHttpClient()->getConfig('allow_redirects')['protocols'];
    check('Redirects only use the protocols in the file', array_unique($protocols) === ['https'] && count($protocols) === 2);

    // Requests with credentials make the client again when there's an endpoint, which already has the options from the file.
    $config->guzzle = ['curl' => [CURLOPT_SSL_VERIFYPEER => true], 'timeout' => 30, 'headers' => ['X-Fixture' => 'kept']];
    $sent = [];
    $urls = [];
    $owner = new FixtureCredentialsOwner();
    $owner->providerConfig = [
        'base_uri' => 'https://api.example.test/v1',
        'connect_timeout' => 3,
        'handler' => HandlerStack::create(function(RequestInterface $request, array $options) use (&$sent, &$urls) {
            $sent[] = $options + ['fixture' => $request->getHeaderLine('X-Fixture')];
            $urls[] = (string)$request->getUri();

            return Create::promiseFor(new Response(200, [], '{}'));
        }),
    ];

    foreach (['', 'items', '/items'] as $uri) {
        $owner->request('GET', $uri);
    }

    check('Credentials requests use the cURL options as written', array_column($sent, 'curl') === array_fill(0, 3, $config->guzzle['curl']));
    check('Credentials requests use the named options as written', array_column($sent, 'timeout') === [30, 30, 30] && array_column($sent, 'fixture') === ['kept', 'kept', 'kept']);
    check('Credentials requests keep the provider’s own options', array_column($sent, 'connect_timeout') === [3, 3, 3]);
    check('Credentials requests keep the path of the base URL', $urls === ['https://api.example.test/v1', 'https://api.example.test/v1/items', 'https://api.example.test/v1/items']);
}
