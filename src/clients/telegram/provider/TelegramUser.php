<?php
namespace verbb\auth\clients\telegram\provider;

use League\OAuth2\Client\Provider\ResourceOwnerInterface;

class TelegramUser implements ResourceOwnerInterface
{
    // Properties
    // =========================================================================

    protected array $response = [];


    // Public Methods
    // =========================================================================

    public function __construct(array $response)
    {
        $this->response = $response;
    }

    public function getId(): int|string
    {
        return $this->response['id'];
    }

    public function getName(): ?string
    {
        return $this->response['name'] ?? null;
    }

    public function getFirstName(): ?string
    {
        return $this->response['given_name'] ?? null;
    }

    public function getLastName(): ?string
    {
        return $this->response['family_name'] ?? null;
    }

    public function getUsername(): ?string
    {
        return $this->response['preferred_username'] ?? null;
    }

    public function getAvatar(): ?string
    {
        return $this->response['picture'] ?? null;
    }

    public function getEmail(): ?string
    {
        return null;
    }

    public function toArray(): array
    {
        // Keep the names from Telegram's older login, as saved field mappings use them.
        return $this->response + [
            'first_name' => $this->getFirstName(),
            'last_name' => $this->getLastName(),
            'username' => $this->getUsername(),
            'photo_url' => $this->getAvatar(),
        ];
    }
}
