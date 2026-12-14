<?php
namespace verbb\auth\clients\yahoo\provider;

use League\OAuth2\Client\Provider\ResourceOwnerInterface;

class YahooUser implements ResourceOwnerInterface
{
    /**
     * @var array
     */
    protected array $response = [];

    /**
     * @param array $response
     */
    public function __construct(array $response)
    {
        $this->response = $response;
    }

    /**
     * Get the user's ID. Yahoo's `sub` is the same value as the GUID its retired profile API returned.
     *
     * @return string|null
     */
    public function getId(): ?string
    {
        return $this->response['sub'] ?? null;
    }

    /**
     * Get preferred display name.
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->response['name'] ?? trim($this->getFirstName() . ' ' . $this->getLastName());
    }

    /**
     * Get preferred first name.
     *
     * @return string
     */
    public function getFirstName(): string
    {
        return $this->response['given_name'] ?? '';
    }

    /**
     * Get preferred last name.
     *
     * @return string
     */
    public function getLastName(): string
    {
        return $this->response['family_name'] ?? '';
    }

    /**
     * Get email address.
     *
     * @return string|null
     */
    public function getEmail(): ?string
    {
        return $this->response['email'] ?? null;
    }

    /**
     * Get avatar image URL.
     *
     * @return string|null
     */
    public function getAvatar(): ?string
    {
        return $this->response['profile_images']['image192'] ?? $this->response['picture'] ?? null;
    }

    /**
     * Get user data as an array.
     *
     * @return array
     */
    public function toArray(): array
    {
        return $this->response;
    }
}
