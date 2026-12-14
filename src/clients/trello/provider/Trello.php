<?php
namespace verbb\auth\clients\trello\provider;

use verbb\auth\helpers\ProviderError;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Tool\BearerAuthorizationTrait;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class Trello extends AbstractProvider
{
    // Constants
    // =========================================================================

    public const ACCESS_TOKEN_RESOURCE_OWNER_ID = 'id';

    // Trello's OAuth 1 scope names. Plugins and saved settings still send these, and Atlassian doesn't accept them.
    private const LEGACY_SCOPES = [
        'read' => 'read:board:trello',
        'write' => 'write:board:trello',
        'account' => 'read:member:trello',
    ];


    // Traits
    // =========================================================================

    use BearerAuthorizationTrait;


    // Public Methods
    // =========================================================================

    public function getBaseAuthorizationUrl(): string
    {
        return 'https://auth.atlassian.com/authorize';
    }

    public function getBaseAccessTokenUrl(array $params): string
    {
        // Trello's docs also mention `/authorize/oauth/token`, which doesn't exist.
        return 'https://auth.atlassian.com/oauth/token';
    }

    public function getResourceOwnerDetailsUrl(AccessToken $token): string
    {
        return 'https://api.trello.com/1/members/me';
    }

    public function getDefaultScopes(): array
    {
        // Without `offline_access` there's no refresh token, and the connection ends after an hour.
        return ['read:member:trello', 'offline_access'];
    }

    public function checkResponse(ResponseInterface $response, $data): void
    {
        if ($response->getStatusCode() < 400) {
            return;
        }

        $fallback = $response->getReasonPhrase();

        // Trello's API reports errors as plain text. Atlassian can also return a whole HTML page, which isn't a message.
        if (is_string($data) && trim($data) !== '' && str_starts_with($this->getContentType($response), 'text/plain')) {
            $fallback = trim($data);
        }

        $message = ProviderError::message($data, $fallback);

        // Atlassian doesn't use the standard `invalid_grant` when a refresh token has expired, been used or been revoked.
        // Auth looks for that code to remove a connection that can't be refreshed, so it needs to be in the message.
        if ($message === 'unauthorized_client: refresh_token is invalid') {
            $message = 'invalid_grant: refresh_token is invalid';
        }

        throw new IdentityProviderException($message, $response->getStatusCode(), $response);
    }

    public function createResourceOwner(array $response, AccessToken $token): TrelloUser
    {
        return new TrelloUser($response);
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
        $options['scope'] = $this->_normalizeScopes($options['scope'] ?? []);
        $options += ['prompt' => 'consent'];

        $params = parent::getAuthorizationParameters($options);

        // League adds this older Google parameter, which `prompt` replaces.
        unset($params['approval_prompt']);

        return $params;
    }

    protected function getAccessTokenRequest(array $params): RequestInterface
    {
        // Trello only documents JSON token requests, where League sends form values.
        return $this->getRequest(self::METHOD_POST, $this->getBaseAccessTokenUrl($params), [
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body' => json_encode($params, JSON_THROW_ON_ERROR),
        ]);
    }


    // Private Methods
    // =========================================================================

    /**
     * Scopes can arrive as a list, a joined string or a list with a joined or empty string in it, depending on the plugin.
     * The defaults are always included, as scopes passed to League would otherwise replace them.
     */
    private function _normalizeScopes(array|string $scopes): array
    {
        $scopes = preg_split('/[\s,]+/', implode(' ', (array)$scopes), -1, PREG_SPLIT_NO_EMPTY);
        $scopes = array_map(fn(string $scope): string => self::LEGACY_SCOPES[$scope] ?? $scope, $scopes);

        return array_values(array_unique(array_merge($this->getDefaultScopes(), $scopes)));
    }
}
