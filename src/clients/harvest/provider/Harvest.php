<?php
namespace verbb\auth\clients\harvest\provider;

use League\OAuth2\Client\Provider\AbstractProvider;
use verbb\auth\clients\harvest\provider\exception\HarvestIdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Tool\BearerAuthorizationTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\RequestInterface;

class Harvest extends AbstractProvider
{
    use BearerAuthorizationTrait;

    protected $userAgent;

    protected $accountId;


    /**
     * Api domain
     *
     * @var string
     */
    public string $apiDomain = 'https://api.harvestapp.com';

    /**
     * Get authorization url to begin OAuth flow
     *
     * @return string
     */
    public function getBaseAuthorizationUrl(): string
    {
        return 'https://id.getharvest.com/oauth2/authorize';
    }

    /**
     * Get access token url to retrieve token
     *
     * @param  array $params
     *
     * @return string
     */
    public function getBaseAccessTokenUrl(array $params): string
    {
        return 'https://id.getharvest.com/api/v2/oauth2/token';
    }

    /**
     * Get provider url to fetch user details
     *
     * @param  AccessToken $token
     *
     * @return string
     */
    public function getResourceOwnerDetailsUrl(AccessToken $token): string
    {
        return $this->apiDomain . '/account/who_am_i';
    }

    /**
     * Get the default scopes used by this provider.
     *
     * This should not be a complete list of all scopes, but the minimum
     * required for the provider user interface!
     *
     * @return array
     */ protected function getDefaultScopes(): array
    {
        return [];
    }


    /**
     * Returns the default headers used by this provider.
     *
     */
    protected function getDefaultHeaders($token = null): array
    {
        return array_filter([
            'Harvest-Account-Id' => $this->accountId,
            'User-Agent' => $this->userAgent,
        ]);
    }
    /**
     * Check a provider response for errors.
     *
     * @throws HarvestIdentityProviderException
     * @param  ResponseInterface $response
     * @param  string $data Parsed response data
     * @return void
     */
    protected function checkResponse(ResponseInterface $response, $data): void
    {
        if ($response->getStatusCode() >= 400) {
            throw HarvestIdentityProviderException::clientException($response, $data);
        }

        if (isset($data['error'])) {
            throw HarvestIdentityProviderException::oauthException($response, $data);
        }
    }

    /**
     * Generate a user object from a successful user details request.
     *
     * @param array $response
     * @param AccessToken $token
     * @return HarvestResourceOwner
     */
    protected function createResourceOwner(array $response, AccessToken $token): HarvestResourceOwner
    {
        $user = new HarvestResourceOwner($response);

        return $user->setDomain($this->apiDomain);
    }

    /**
     * Returns an authenticated PSR-7 request instance.
     *
     * @param  string $method
     * @param  string $url
     * @param  AccessToken|string $token
     * @param  array $options Any of "headers", "body", and "protocolVersion".
     * @return RequestInterface
     */
    public function getAuthenticatedRequest($method, $url, $token, array $options = []): RequestInterface
    {
        $headers = $options['headers'] ?? [];
        unset($options['headers']);

        $request = $this->createRequest($method, $url, $token, $options)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json');

        // Set the given headers last, so they replace the defaults instead of being sent along with them
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }
}
