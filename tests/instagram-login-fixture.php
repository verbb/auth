<?php
require (getenv('VERBB_AUTH_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor') . '/autoload.php';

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
use verbb\auth\clients\instagram\provider\Instagram;

function check(string $label, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException("Failed: {$label}");
    }

    echo "{$label}: PASS\n";
}

function fixtureProvider(array $responses, array &$history): Instagram
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new Instagram([
        'clientId' => 'fixture-client',
        'clientSecret' => 'fixture-secret',
        'redirectUri' => 'https://example.test/callback',
    ], ['httpClient' => new Client(['handler' => $stack, 'http_errors' => false])]);
}

$json = ['Content-Type' => 'application/json'];

// Authorization uses Instagram Login, not the retired Basic Display API.
$history = [];
$provider = fixtureProvider([], $history);
$url = $provider->getAuthorizationUrl();
parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
check('authorizes on www.instagram.com', str_starts_with($url, 'https://www.instagram.com/oauth/authorize?'));
check('requests the instagram_business_basic scope', ($query['scope'] ?? null) === 'instagram_business_basic');
check('no longer requests user_profile', !str_contains($url, 'user_profile'));
check('configured scopes still override the default', str_contains($provider->getAuthorizationUrl(['scope' => ['instagram_business_basic', 'instagram_business_content_publish']]), 'instagram_business_content_publish'));

// The code exchange, in the documented `data` wrapper and the flat shape.
$tokenBodies = [
    'wrapped token response' => '{"data":[{"access_token":"short-token","user_id":"17841400000000000","permissions":"instagram_business_basic"}]}',
    'flat token response' => '{"access_token":"short-token","user_id":"17841400000000000","permissions":["instagram_business_basic"]}',
];

foreach ($tokenBodies as $label => $body) {
    $history = [];
    $provider = fixtureProvider([new Response(200, $json, $body)], $history);
    $token = $provider->getAccessToken('authorization_code', ['code' => 'fixture-code']);
    $request = $history[0]['request'];

    check("{$label}: token read", $token->getToken() === 'short-token');
    check("{$label}: resource owner ID read", $token->getResourceOwnerId() === '17841400000000000');
    check("{$label}: exchanged on api.instagram.com", (string)$request->getUri() === 'https://api.instagram.com/oauth/access_token' && $request->getMethod() === 'POST');
}

// Profile lookups, in both shapes.
$profileBodies = [
    'wrapped profile' => '{"data":[{"id":"app-scoped-1","username":"fixture.account"}]}',
    'flat profile' => '{"id":"app-scoped-1","username":"fixture.account"}',
];

foreach ($profileBodies as $label => $body) {
    $history = [];
    $provider = fixtureProvider([new Response(200, $json, $body)], $history);
    $owner = $provider->getResourceOwner(new League\OAuth2\Client\Token\AccessToken(['access_token' => 'short-token']));

    check("{$label}: ID read", $owner->getId() === 'app-scoped-1');
    check("{$label}: username read", $owner->getNickname() === 'fixture.account');
    $uri = $history[0]['request']->getUri();
    parse_str($uri->getQuery(), $profileQuery);
    check("{$label}: requested from graph.instagram.com", $uri->getHost() === 'graph.instagram.com' && $uri->getPath() === '/me' && ($profileQuery['fields'] ?? null) === 'id,username');
}

// A profile without the expected fields returns nulls instead of raising warnings.
$history = [];
$provider = fixtureProvider([new Response(200, $json, '{"data":[]}')], $history);
$owner = $provider->getResourceOwner(new League\OAuth2\Client\Token\AccessToken(['access_token' => 'short-token']));
check('empty profile has no ID', $owner->getId() === null && $owner->getNickname() === null);

// Long-lived token responses are flat and keep working.
$history = [];
$provider = fixtureProvider([new Response(200, $json, '{"access_token":"long-token","token_type":"bearer","expires_in":5183944}')], $history);
$token = $provider->getLongLivedAccessToken('short-token');
check('long-lived exchange still reads a flat response', $token->getToken() === 'long-token' && $token->getExpires() !== null);
check('long-lived exchange uses graph.instagram.com', str_starts_with((string)$history[0]['request']->getUri(), 'https://graph.instagram.com/access_token?'));
