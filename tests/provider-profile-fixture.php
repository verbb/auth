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
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Token\AccessToken;
use verbb\auth\models\UserProfile;

// Craft turns warnings into exceptions in dev mode, so a missing array key breaks a profile there.
set_error_handler(static function(int $severity, string $message, string $file, int $line): bool {
    if ($severity & (E_DEPRECATED | E_USER_DEPRECATED)) {
        return true;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

$failures = [];

function same(string $label, mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("{$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function scenario(string $label, callable $callback): void
{
    global $failures;

    try {
        $callback();
        echo "{$label}: PASS\n";
    } catch (Throwable $e) {
        $failures[] = $label;
        echo "{$label}: FAIL (" . $e::class . ': ' . $e->getMessage() . ")\n";
    }
}

function provider(string $name, array $options, array $responses, array &$history): AbstractProvider
{
    $responses = array_map(static fn(array $body) => new Response(200, ['Content-Type' => 'application/json'], json_encode($body)), $responses);
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    $class = "verbb\\auth\\providers\\{$name}";
    $provider = new $class($options + [
        'clientId' => 'fixture-client',
        'clientSecret' => 'fixture-secret',
        'redirectUri' => 'https://example.test/callback',
    ]);
    $provider->setHttpClient(new Client(['handler' => $stack]));

    return $provider;
}

function profile(string $name, array $responses, array &$history = [], array $options = []): UserProfile
{
    return new UserProfile(provider($name, $options, $responses, $history)->getResourceOwner(new AccessToken([
        'access_token' => 'fixture-token',
    ])));
}

// Slack
$slackProfile = ['first_name' => 'Test', 'last_name' => 'Person', 'email' => 'person@example.test', 'image_192' => 'https://example.test/192.png'];
$slackTest = ['ok' => true, 'user_id' => 'U1001'];

scenario('Slack profile is read', static function() use ($slackProfile, $slackTest) {
    $profile = profile('Slack', [$slackTest, ['ok' => true, 'user' => ['id' => 'U1001', 'name' => 'testperson', 'profile' => $slackProfile]]]);

    same('ID', 'U1001', $profile->id);
    same('email', 'person@example.test', $profile->email);
    same('profile', $slackProfile, $profile->profile);
    same('first name', 'Test', $profile->firstName);
    same('image', 'https://example.test/192.png', $profile->image192);
});

scenario('Slack profile without optional details is read', static function() use ($slackTest) {
    $profile = profile('Slack', [$slackTest, ['ok' => true, 'user' => ['id' => 'U1001']]]);

    same('ID', 'U1001', $profile->id);
    same('email', null, $profile->email);
    same('profile', null, $profile->profile);
});

// Yahoo
$yahoo = [
    'sub' => 'FSVIDUW3D7FSVIDUW3D72F2F',
    'name' => 'Test Person',
    'given_name' => 'Test',
    'family_name' => 'Person',
    'email' => 'person@example.test',
    'email_verified' => true,
    'profile_images' => ['image64' => 'https://example.test/64.png', 'image192' => 'https://example.test/192.png'],
    'picture' => 'https://example.test/picture.png',
];

scenario('Yahoo profile is read', static function() use ($yahoo) {
    $history = [];
    $profile = profile('Yahoo', [$yahoo], $history);

    // Yahoo documents `sub` as the new name for the GUID that older connections were saved with.
    same('ID', 'FSVIDUW3D7FSVIDUW3D72F2F', $profile->id);
    same('name', 'Test Person', $profile->name);
    same('first name', 'Test', $profile->firstName);
    same('last name', 'Person', $profile->lastName);
    same('email', 'person@example.test', $profile->email);
    same('avatar', 'https://example.test/192.png', $profile->avatar);
    same('requests', 1, count($history));
    same('URL', 'https://api.login.yahoo.com/openid/v1/userinfo', (string)$history[0]['request']->getUri());
    same('token', 'Bearer fixture-token', $history[0]['request']->getHeaderLine('Authorization'));
});

scenario('Yahoo profile without optional details is read', static function() {
    $profile = profile('Yahoo', [['sub' => 'FSVIDUW3D7FSVIDUW3D72F2F']]);

    same('ID', 'FSVIDUW3D7FSVIDUW3D72F2F', $profile->id);
    same('name', '', $profile->name);
    same('email', null, $profile->email);
    same('avatar', null, $profile->avatar);
});

scenario('Yahoo asks for the scopes its profile needs', static function() {
    $history = [];
    $provider = provider('Yahoo', [], [], $history);
    parse_str(parse_url($provider->getAuthorizationUrl(), PHP_URL_QUERY), $query);
    same('default scopes', 'openid profile email', $query['scope']);
    parse_str(parse_url($provider->getAuthorizationUrl(['scope' => ['openid']]), PHP_URL_QUERY), $query);
    same('custom scopes', 'openid', $query['scope']);
});

// Twitch
$twitch = [
    'id' => '1001',
    'login' => 'testperson',
    'display_name' => 'TestPerson',
    'type' => '',
    'broadcaster_type' => '',
    'description' => '',
    'profile_image_url' => 'https://example.test/twitch.png',
    'offline_image_url' => '',
    'view_count' => 0,
    'created_at' => '2020-01-01T00:00:00Z',
];

scenario('Twitch profile is read', static function() use ($twitch) {
    $history = [];
    $profile = profile('Twitch', [['data' => [$twitch + ['email' => 'person@example.test']]]], $history);

    same('ID', 1001, $profile->id);
    same('email', 'person@example.test', $profile->email);
    same('URL', 'https://api.twitch.tv/helix/users', (string)$history[0]['request']->getUri());
    same('client ID', 'fixture-client', $history[0]['request']->getHeaderLine('Client-ID'));
    same('token', 'Bearer fixture-token', $history[0]['request']->getHeaderLine('Authorization'));
});

// Square
scenario('Square profile is read', static function() {
    $history = [];
    $profile = profile('Square', [['merchant' => [
        'id' => 'MERCHANT1001',
        'business_name' => 'Example Business',
        'country' => 'AU',
        'language_code' => 'en-AU',
        'currency' => 'AUD',
        'status' => 'ACTIVE',
        'main_location_id' => 'LOCATION1001',
        'created_at' => '2021-12-10T19:25:52.484Z',
    ]]], $history);

    same('ID', 'MERCHANT1001', $profile->id);
    same('name', 'Example Business', $profile->name);
    same('business name', 'Example Business', $profile->businessName);
    same('country', 'AU', $profile->countryCode);
    same('language', 'en-AU', $profile->languageCode);
    same('currency', 'AUD', $profile->currencyCode);
    same('email', '', $profile->email);
    same('URL', 'https://connect.squareup.com/v2/merchants/me', (string)$history[0]['request']->getUri());
    same('token', 'Bearer fixture-token', $history[0]['request']->getHeaderLine('Authorization'));
});

scenario('Square profile without optional details is read', static function() {
    $profile = profile('Square', [['merchant' => ['id' => 'MERCHANT1001', 'country' => 'AU', 'business_name' => null]]]);

    same('ID', 'MERCHANT1001', $profile->id);
    same('name', '', $profile->name);
});

// Each profile has everything its client reads, so only the email is missing.
$person = ['first_name' => 'Test', 'last_name' => 'Person'];
$emailProfiles = [
    'GitLab' => [1001, static fn(array $email) => ['id' => 1001, 'name' => 'Test Person', 'username' => 'testperson'] + $email],
    'Linode' => [null, static fn(array $email) => $person + ['company' => '', 'phone' => '', 'tax_id' => '', 'balance' => 0, 'credit_card' => []] + $email],
    'Shopify' => [1001, static fn(array $email) => ['shop' => ['id' => 1001, 'name' => 'Example', 'domain' => 'example.test'] + $email]],
    'Stripe' => ['acct_1001', static fn(array $email) => [
        'id' => 'acct_1001', 'object' => 'account', 'country' => 'AU', 'default_currency' => 'aud', 'display_name' => 'Example',
        'statement_descriptor' => '', 'timezone' => 'Australia/Melbourne', 'details_submitted' => true, 'charges_enabled' => true,
        'transfers_enabled' => true, 'currencies_supported' => ['aud'], 'business_name' => '', 'business_url' => '', 'support_phone' => '',
        'business_logo' => '', 'metadata' => [], 'managed' => false,
    ] + $email],
    'Twitch' => [1001, static fn(array $email) => ['data' => [$twitch + $email]]],
    'FreshBooks' => [1001, static fn(array $email) => ['response' => $person + ['id' => 1001, 'profile' => []] + $email]],
    'GotoWebinar' => ['1001', static fn(array $email) => [
        'key' => '1001', 'accountKey' => '1', 'firstName' => 'Test', 'lastName' => 'Person', 'locale' => 'en_AU', 'createTime' => '1',
    ] + $email],
    'Infusionsoft' => [1001, static fn(array $email) => [
        'global_user_id' => 1001, 'family_name' => 'Person', 'given_name' => 'Test', 'infusionsoft_id' => '1', 'sub' => '1',
        'middle_name' => null, 'preferred_name' => null,
    ] + $email],
    'Mailru' => ['1001', static fn(array $email) => [$person + ['uid' => '1001', 'nick' => 'testperson', 'has_pic' => 0, 'sex' => 0] + $email]],
];

foreach ($emailProfiles as $name => [$id, $response]) {
    $options = $name === 'Shopify' ? ['shop' => 'example.myshopify.com'] : [];

    foreach (['with an email' => ['email' => 'person@example.test'], 'without an email' => [], 'with an empty email value' => ['email' => null]] as $label => $email) {
        scenario("{$name} profile {$label} is read", static function() use ($name, $id, $response, $email, $options) {
            $history = [];
            $profile = profile($name, [$response($email)], $history, $options);

            same('ID', $id, $profile->id);
            same('email', $email['email'] ?? null, $profile->email);
        });
    }
}

if ($failures) {
    echo count($failures) . " failed\n";
    exit(1);
}

echo "All profiles passed\n";
