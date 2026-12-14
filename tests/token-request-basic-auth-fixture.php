<?php
$vendorDir = getenv('VERBB_AUTH_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';

require $vendorDir . '/autoload.php';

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
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use verbb\auth\clients\amazon\provider\Amazon;
use verbb\auth\clients\aweber\provider\Aweber;
use verbb\auth\clients\bitbucket\provider\Bitbucket;
use verbb\auth\clients\cleverreach\provider\CleverReach;
use verbb\auth\clients\freeagent\provider\FreeAgent;
use verbb\auth\clients\front\provider\Front;
use verbb\auth\clients\helpscout\provider\HelpScout;
use verbb\auth\clients\intercom\provider\Intercom;
use verbb\auth\clients\livechat\provider\LiveChat;
use verbb\auth\clients\marketo\provider\Marketo;
use verbb\auth\clients\microsoftentra\provider\MicrosoftEntra;
use verbb\auth\clients\paypal\provider\PayPal;
use verbb\auth\clients\procurios\provider\Procurios;
use verbb\auth\clients\thirtysevensignals\provider\Thirtysevensignals;

function check(string $label, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException("Failed: {$label}");
    }

    echo "{$label}: PASS\n";
}

$clientId = 'fixture-client@example.test';
$clientSecret = 'fixture+secret:/@%41';

$providers = [
    [Aweber::class, [], 'https://auth.aweber.com/oauth2/token'],
    [CleverReach::class, [], 'https://rest.cleverreach.com/oauth/token.php'],
    [Front::class, [], 'https://app.frontapp.com/oauth/token'],
    [HelpScout::class, [], 'https://api.helpscout.net/v2/oauth2/token'],
    [Intercom::class, [], 'https://api.intercom.io/auth/eagle/token'],
    [LiveChat::class, [], 'https://accounts.livechat.com/token'],
    [Marketo::class, ['apiDomain' => 'https://123-abc-456.example.test'], 'https://123-abc-456.example.test/identity/oauth/token'],
    [Procurios::class, [], 'https://identity.procurios.com/oauth/token'],
    [Amazon::class, [], 'https://api.amazon.com/auth/o2/token'],
    [Bitbucket::class, [], 'https://bitbucket.org/site/oauth2/access_token'],
    [FreeAgent::class, [], 'https://api.freeagent.com/v2/token_endpoint'],
    [MicrosoftEntra::class, [], 'https://login.microsoftonline.com/common/oauth2/v2.0/token'],
    [PayPal::class, [], 'https://api-m.paypal.com/v1/oauth2/token'],
    [Thirtysevensignals::class, [], 'https://launchpad.37signals.com/authorization/token'],
];

$grants = [
    'authorization_code' => ['code' => 'fixture-code'],
    'refresh_token' => ['refresh_token' => 'fixture-refresh'],
    'client_credentials' => [],
];

foreach ($providers as [$class, $options, $tokenUrl]) {
    $name = substr(strrchr($class, '\\'), 1);

    foreach ($grants as $grant => $grantOptions) {
        $request = null;
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'access_token' => 'fresh-token',
                'refresh_token' => 'fresh-refresh',
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ], JSON_THROW_ON_ERROR)),
        ]);
        $provider = new $class($options + [
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'redirectUri' => 'https://site.example.test/callback',
        ], [
            'httpClient' => new Client(['handler' => function(RequestInterface $sent, array $transportOptions) use ($mock, &$request) {
                $request = $sent;

                return $mock($sent, $transportOptions);
            }]),
        ]);

        $token = $provider->getAccessToken($grant, $grantOptions);
        parse_str((string)$request->getBody(), $body);

        // Formie's guarded transport refuses any URL containing user info.
        check("{$name} {$grant}: token URL contains no user info", $request->getUri()->getUserInfo() === '');
        check("{$name} {$grant}: token URL is unchanged", (string)$request->getUri() === $tokenUrl);
        check("{$name} {$grant}: credentials use HTTP Basic authentication", $request->getHeader('Authorization') === ['Basic ' . base64_encode($clientId . ':' . $clientSecret)]);
        check("{$name} {$grant}: body is preserved", $request->getMethod() === 'POST' && array_intersect_key($body, $grantOptions) === $grantOptions && ($body['grant_type'] ?? null) === $grant && ($body['client_id'] ?? null) === $clientId && ($body['client_secret'] ?? null) === $clientSecret);
        check("{$name} {$grant}: token response is accepted", $token->getToken() === 'fresh-token' && $token->getRefreshToken() === 'fresh-refresh');
    }
}
