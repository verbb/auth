<?php
namespace verbb\auth\clients\infusionsoft\provider;

use verbb\auth\helpers\ProviderError;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class Infusionsoft extends AbstractProvider
{
    public function getBaseAuthorizationUrl(): string
    {
        return 'https://signin.infusionsoft.com/app/oauth/authorize';
    }

    public function getBaseAccessTokenUrl(array $params): string
    {
        return 'https://api.infusionsoft.com/token';
    }

    public function getResourceOwnerDetailsUrl(AccessToken $token): string
    {
        return 'https://api.infusionsoft.com/crm/rest/v1/oauth/connect/userinfo';
    }

    protected function getDefaultScopes(): array
    {
        return ['full'];
    }

    protected function checkResponse(ResponseInterface $response, $data): void
    {
        $statusCode = $response->getStatusCode();

        if ($statusCode >= 400) {
            throw new IdentityProviderException(
                ProviderError::message($data, $response->getReasonPhrase()),
                $statusCode,
                $response
            );
        }
    }

    protected function createResourceOwner(array $response, AccessToken $token): InfusionsoftResourceOwner
    {
        return new InfusionsoftResourceOwner($response);
    }

    protected function getAccessTokenRequest(array $params): RequestInterface
    {
        if (($params['grant_type'] ?? null) !== 'refresh_token') {
            return parent::getAccessTokenRequest($params);
        }

        // Keap takes the ID and secret in the body when connecting, but in a header when refreshing
        unset($params['client_id'], $params['client_secret']);

        return parent::getAccessTokenRequest($params)
            ->withHeader('Authorization', 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret));
    }

    protected function getAuthorizationHeaders($token = null): array
    {
        if (null === $token) {
            return array_merge(parent::getAuthorizationHeaders($token), [
                'Authorization' => 'Bearer '.base64_encode($this->clientId.':'.$this->clientSecret)
            ]);
        }

        return array_merge(parent::getAuthorizationHeaders($token), [
            'Authorization' => 'Bearer '.$token->getToken()
        ]);
    }
}
