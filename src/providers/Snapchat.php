<?php
namespace verbb\auth\providers;

use verbb\auth\base\ProviderTrait;
use verbb\auth\clients\snapchat\provider\Snapchat as SnapchatProvider;
use verbb\auth\models\Token;

class Snapchat extends SnapchatProvider
{
    // Traits
    // =========================================================================

    use ProviderTrait;


    // Public Methods
    // =========================================================================

    public function getBaseApiUrl(?Token $token): ?string
    {
        return 'https://adsapi.snapchat.com/v1/';
    }
}
