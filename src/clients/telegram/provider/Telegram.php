<?php
namespace verbb\auth\clients\telegram\provider;

use verbb\auth\helpers\ProviderError;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Tool\BearerAuthorizationTrait;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

use Throwable;

class Telegram extends AbstractProvider
{
    // Constants
    // =========================================================================

    private const ISSUER = 'https://oauth.telegram.org';

    // Telegram also publishes EdDSA and ES256K keys, but refuses the `profile` scope for bots that use them. Some versions
    // of the JWT library can't read those keys, and would reject the whole set.
    private const ALGORITHMS = ['RS256', 'ES256'];

    private const CLOCK_LEEWAY = 60;


    // Traits
    // =========================================================================

    use BearerAuthorizationTrait;


    // Public Methods
    // =========================================================================

    public function __construct(array $options = [], array $collaborators = [])
    {
        // The Client ID is the bot's ID, which is also the first part of its access token. Our setup docs used to have people
        // enter the whole token here, and the Client ID is in a URL that visitors can see.
        $options['clientId'] = explode(':', (string)($options['clientId'] ?? ''), 2)[0];

        parent::__construct($options, $collaborators);
    }

    public function getBaseAuthorizationUrl(): string
    {
        return self::ISSUER . '/auth';
    }

    public function getBaseAccessTokenUrl(array $params): string
    {
        return self::ISSUER . '/token';
    }

    public function getResourceOwnerDetailsUrl(AccessToken $token): string
    {
        // Telegram has no profile endpoint. The details are in the identity token.
        return '';
    }

    public function getDefaultScopes(): array
    {
        // `profile` has the user ID, not only their name.
        return ['openid', 'profile'];
    }

    public function checkResponse(ResponseInterface $response, $data): void
    {
        // Telegram can report an error with a 200 status.
        if ($response->getStatusCode() >= 400 || !empty($data['error'])) {
            throw new IdentityProviderException(ProviderError::message($data, $response->getReasonPhrase()), $response->getStatusCode(), $data);
        }
    }


    // Protected Methods
    // =========================================================================

    protected function getScopeSeparator(): string
    {
        return ' ';
    }

    protected function getPkceMethod(): string
    {
        return AbstractProvider::PKCE_METHOD_S256;
    }

    protected function getAuthorizationParameters(array $options): array
    {
        $params = parent::getAuthorizationParameters($options);

        // League adds this older Google parameter.
        unset($params['approval_prompt']);

        return $params;
    }

    protected function getAccessTokenRequest(array $params): RequestInterface
    {
        // Telegram documents the secret in a Basic header, with the client ID in the body as well.
        unset($params['client_secret']);

        $request = parent::getAccessTokenRequest($params);

        return $request->withHeader('Authorization', 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret));
    }

    protected function fetchResourceOwnerDetails(AccessToken $token): array
    {
        $idToken = $token->getValues()['id_token'] ?? null;

        if (!is_string($idToken) || $idToken === '') {
            throw $this->_identityException('it is missing');
        }

        $claims = $this->_decodeIdToken($idToken, $this->_getVerificationKeys());

        if (($claims['iss'] ?? null) !== self::ISSUER) {
            throw $this->_identityException('it has a different issuer');
        }

        if ($this->clientId === '' || !in_array($this->clientId, array_map(strval(...), (array)($claims['aud'] ?? [])), true)) {
            throw $this->_identityException('it was issued for a different bot');
        }

        // The JWT library only checks the expiry when there is one.
        if (!isset($claims['exp'])) {
            throw $this->_identityException('it has no expiry');
        }

        // This is a different value to `sub`, so never use `sub` in its place. Existing connections use the Telegram user ID.
        $id = $claims['id'] ?? null;

        if ((!is_int($id) && !is_string($id)) || preg_match('/\A[1-9][0-9]*\z/', (string)$id) !== 1) {
            throw $this->_identityException('it has no Telegram user ID');
        }

        return $claims;
    }

    protected function createResourceOwner(array $response, AccessToken $token): TelegramUser
    {
        return new TelegramUser($response);
    }


    // Private Methods
    // =========================================================================

    private function _getVerificationKeys(): array
    {
        $response = $this->getParsedResponse($this->getRequest(self::METHOD_GET, self::ISSUER . '/.well-known/jwks.json'));
        $keys = is_array($response) && is_array($response['keys'] ?? null) ? $response['keys'] : [];

        $keys = array_values(array_filter($keys, static fn($key) => is_array($key) && in_array($key['alg'] ?? null, self::ALGORITHMS, true)));

        try {
            return JWK::parseKeySet(['keys' => $keys]);
        } catch (Throwable) {
            throw $this->_identityException('Telegram’s signing keys could not be read');
        }
    }

    private function _decodeIdToken(string $idToken, array $keys): array
    {
        // The allowance is shared by everything that uses the JWT library, so put it back afterwards.
        $leeway = JWT::$leeway;
        JWT::$leeway = self::CLOCK_LEEWAY;

        try {
            $claims = JWT::decode($idToken, $keys);

            return json_decode(json_encode($claims, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw $this->_identityException(lcfirst($e->getMessage()));
        } finally {
            JWT::$leeway = $leeway;
        }
    }

    private function _identityException(string $reason): IdentityProviderException
    {
        return new IdentityProviderException("Unable to verify the Telegram identity token, because {$reason}.", 0, null);
    }
}
