<?php
namespace verbb\auth {
    class Auth
    {
        // Token reloads find nothing stored, so the in-memory fixture token is used as-is.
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
    use GuzzleHttp\Handler\MockHandler;
    use GuzzleHttp\HandlerStack;
    use GuzzleHttp\Middleware;
    use GuzzleHttp\Psr7\Response;
    use League\OAuth2\Client\Token\AccessToken;
    use Psr\Http\Message\RequestInterface;
    use verbb\auth\models\Token;
    use verbb\auth\providers\Drip;
    use verbb\auth\providers\Foursquare;
    use verbb\auth\providers\HubSpot;
    use verbb\auth\providers\LiveChat;
    use verbb\auth\providers\Vend;
    use verbb\auth\providers\WeChat;

    // `UrlHelper::buildQuery()` only reads the general config's `pathParam`.
    Craft::$app = new class {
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

    function sendRequest(string $class, array $providerOptions, array $tokenValues, array $options): RequestInterface
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"data":[]}'),
        ]));
        $stack->push(Middleware::history($history));

        $provider = new $class($providerOptions, ['httpClient' => new Client(['handler' => $stack])]);
        $token = new Token();
        $token->setToken(new AccessToken($tokenValues));

        check("{$class} returns the response", $provider->getApiRequest('GET', 'items', $token, $options) === ['data' => []]);

        return $history[0]['request'];
    }

    $secret = 'fixture-provider-token';

    $bearerProviders = [
        [Drip::class, [], 'https://api.getdrip.com/v2/items'],
        [LiveChat::class, [], 'https://api.livechatinc.com/items'],
        [HubSpot::class, [], 'https://api.hubapi.com/oauth/v1/items'],
        [Vend::class, ['storeName' => 'example'], 'https://example.vendhq.com/items'],
        [Foursquare::class, [], 'https://api.foursquare.com/v2/items'],
    ];

    foreach ($bearerProviders as [$class, $providerOptions, $url]) {
        $request = sendRequest($class, $providerOptions, ['access_token' => $secret], ['query' => ['page' => 2]]);

        check("{$class} sends the token as a Bearer header", $request->getHeader('Authorization') === ['Bearer ' . $secret]);
        check("{$class} keeps the endpoint and caller query", (string)$request->getUri() === $url . '?page=2');

        // Anyone already adding the header themselves must not end up sending two.
        foreach (['Authorization', 'authorization'] as $header) {
            $request = sendRequest($class, $providerOptions, ['access_token' => $secret], ['headers' => [$header => 'Bearer own-token', 'X-Fixture' => 'kept']]);

            check("{$class} uses only the caller's own {$header} header", $request->getHeader('Authorization') === ['Bearer own-token']);
            check("{$class} keeps other caller headers with {$header}", $request->getHeader('X-Fixture') === ['kept']);
        }
    }

    $request = sendRequest(WeChat::class, [], ['access_token' => $secret, 'openid' => 'fixture-openid'], ['query' => ['lang' => 'en']]);
    check('WeChat sends the token and OpenID as query params', (string)$request->getUri() === "https://api.weixin.qq.com/sns/items?access_token={$secret}&openid=fixture-openid&lang=en");
    check('WeChat sends no Authorization header', !$request->hasHeader('Authorization'));

    $request = sendRequest(WeChat::class, [], ['access_token' => $secret, 'openid' => 'fixture-openid'], ['query' => ['access_token' => 'own-token', 'openid' => 'own-openid']]);
    check('WeChat keeps params the caller sets', (string)$request->getUri() === 'https://api.weixin.qq.com/sns/items?access_token=own-token&openid=own-openid');

    $request = sendRequest(WeChat::class, [], ['access_token' => $secret], []);
    check('WeChat leaves out a missing OpenID', (string)$request->getUri() === "https://api.weixin.qq.com/sns/items?access_token={$secret}");
}
