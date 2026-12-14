<?php
namespace verbb\auth\clients\yahoo\provider;

use verbb\auth\helpers\ProviderError;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Tool\BearerAuthorizationTrait;
use Psr\Http\Message\ResponseInterface;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;

class Yahoo extends AbstractProvider
{
    use BearerAuthorizationTrait;

    public const ACCESS_TOKEN_RESOURCE_OWNER_ID = 'xoauth_yahoo_guid';

    /*
    https://developer.yahoo.com/oauth2/guide/flows_authcode/#step-2-get-an-authorization-url-and-authorize-access
    */
    protected string $language = "en-us";

    public function getBaseAuthorizationUrl(): string
    {
        return 'https://api.login.yahoo.com/oauth2/request_auth';
    }

    public function getBaseAccessTokenUrl(array $params): string
    {
        return 'https://api.login.yahoo.com/oauth2/get_token';
    }

    public function getResourceOwnerDetailsUrl(AccessToken $token): string
    {
        return 'https://api.login.yahoo.com/openid/v1/userinfo';
    }

    protected function getAuthorizationParameters(array $options): array
    {
        $params = parent::getAuthorizationParameters($options);

        $params['language'] = $options['language'] ?? $this->language;

        return $params;
    }

    protected function getDefaultScopes(): array
    {
        return ['openid', 'profile', 'email'];
    }

    protected function getScopeSeparator(): string
    {
        return ' ';
    }

    protected function checkResponse(ResponseInterface $response, $data): void
    {
        if (!empty($data['error'])) {
            $code = 0;
            $error = $data['error'];

            if (is_array($error)) {
                /*
                   No code is returned in the error
                */
                $code = -1;
                $error = $error['description'];
            }

            throw new IdentityProviderException(ProviderError::message($data, $response->getReasonPhrase()), $code, $data);
        }
    }

    protected function createResourceOwner(array $response, AccessToken $token): YahooUser|ResourceOwnerInterface
    {
        return new YahooUser($response);
    }
}
