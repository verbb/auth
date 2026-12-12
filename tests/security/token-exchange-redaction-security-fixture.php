<?php
namespace verbb\auth {
    class Auth
    {
        public static array $errors = [];

        public static function error(string $message, array $params = []): void
        {
            self::$errors[] = [$message, $params];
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

    use GuzzleHttp\Client;
    use GuzzleHttp\Exception\ConnectException;
    use GuzzleHttp\Handler\MockHandler;
    use GuzzleHttp\Psr7\Response;
    use verbb\auth\Auth;
    use verbb\auth\base\OAuthProvider;
    use verbb\auth\providers\Etsy;
    use verbb\auth\providers\Instagram;
    use verbb\auth\providers\StackExchange;
    use verbb\auth\services\OAuth;

    class FixtureRequest
    {
        public array $params = [];

        public function getParam(string $name): mixed
        {
            return $this->params[$name] ?? null;
        }
    }

    Craft::$app = new class(new FixtureRequest()) {
        public function __construct(public FixtureRequest $request)
        {
        }

        public function getRequest(): FixtureRequest
        {
            return $this->request;
        }
    };

    class FixtureProvider extends OAuthProvider
    {
        public static string $providerClass;

        public static function getOAuthProviderClass(): string
        {
            return self::$providerClass;
        }

        public function connectWith(callable|Response ...$responses): void
        {
            $this->getOAuthProvider()->setHttpClient(new Client(['handler' => new MockHandler($responses)]));
        }
    }

    function check(string $label, bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException("Failed: {$label}");
        }

        echo "{$label}: PASS\n";
    }

    // Reserved characters make sure the encoded form in the URL is covered.
    $secret = 'fixture secret/+=1';
    $code = 'fixture-code/+=2';
    $verifier = 'fixture-verifier-3';
    $shortLivedToken = 'fixture-short-lived-token-4';

    $failure = static fn($request) => throw new ConnectException('cURL error 28: Operation timed out for ' . $request->getUri(), $request);
    $tokenResponse = new Response(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => $shortLivedToken, 'user_id' => 1]));

    $cases = [
        'Etsy' => [Etsy::class, [$failure], 'https://openapi.etsy.com/v3/public/oauth/token'],
        'Stack Exchange' => [StackExchange::class, [$failure], 'https://stackexchange.com/oauth/access_token'],
        'Instagram' => [Instagram::class, [$tokenResponse, $failure], 'https://graph.instagram.com/access_token'],
    ];

    foreach ($cases as $name => [$class, $responses, $url]) {
        FixtureProvider::$providerClass = $class;
        Craft::$app->request->params = ['code' => $code, 'state' => 'fixture-state'];

        $provider = new FixtureProvider(['clientId' => 'fixture-id', 'clientSecret' => $secret, 'redirectUri' => 'https://site.test/callback']);
        $provider->connectWith(...$responses);

        $oauth = new OAuth();
        (fn() => $this->_activeTransaction = [
            'ownerHandle' => 'fixture',
            'providerClass' => FixtureProvider::class,
            'reference' => null,
            'providerData' => ['state' => 'fixture-state', 'pkceCode' => $verifier],
        ])->call($oauth);

        $exception = null;

        try {
            $oauth->callback('fixture', $provider);
        } catch (Throwable $e) {
            $exception = $e;
        }

        check("{$name} still throws the original connection error", $exception instanceof ConnectException);

        $message = $exception->getMessage();
        check("{$name} error still names the endpoint", str_contains($message, $url) && str_contains($message, 'Operation timed out'));

        foreach (['client secret' => $secret, 'authorization code' => $code, 'code verifier' => $verifier, 'access token' => $shortLivedToken] as $label => $value) {
            check("{$name} error has no {$label}", !str_contains($message, $value) && !str_contains($message, rawurlencode($value)) && !str_contains($message, urlencode($value)));
        }
    }
}
