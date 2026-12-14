<?php
namespace verbb\auth\clients\drip\provider;

use verbb\auth\clients\drip\provider\DripUser;
use verbb\auth\helpers\ProviderError;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Tool\BearerAuthorizationTrait;
use Psr\Http\Message\ResponseInterface;

class Drip extends AbstractProvider
{
    use BearerAuthorizationTrait;

    public const ACCESS_TOKEN_RESOURCE_OWNER_ID = 'id';

    /**
     * Constructs an OAuth 2.0 service provider.
     *
     * @param array $options An array of options to set on this provider.
     *     Options include `clientId`, `clientSecret`, `redirectUri`, and `state`.
     *     Individual providers may introduce more options, as needed.
     * @param array $collaborators An array of collaborators that may be used to
     *     override this provider's default behavior. Collaborators include
     *     `grantFactory`, `requestFactory`, `httpClient`, and `randomFactory`.
     *     Individual providers may introduce more collaborators, as needed.
     */
    public function __construct(array $options = [], array $collaborators = [])
    {
        parent::__construct($options, $collaborators);
    }

    public function getBaseAuthorizationUrl(): string
    {
        return 'https://www.getdrip.com/oauth/authorize';
    }

    public function getBaseAccessTokenUrl(array $params): string
    {
        return 'https://www.getdrip.com/oauth/token';
    }

    public function getResourceOwnerDetailsUrl(AccessToken $token): string
    {
        return 'https://api.getdrip.com/v2/user';
    }

    public function getDefaultScopes(): array
    {
        return [];
    }

    public function checkResponse(ResponseInterface $response, $data)
    {
        if ($response->getStatusCode() >= 400 || !empty($data['error']) || !empty($data['errors'])) {
            throw new IdentityProviderException(ProviderError::message($data, $response->getReasonPhrase()), 0, $data);
        }

        return $data;
    }


    protected function createResourceOwner(array $response, AccessToken $token): \verbb\auth\clients\drip\provider\DripUser
    {
        return new DripUser($response);
    }
}
