<?php
namespace verbb\auth\providers;

use verbb\auth\base\ProviderTrait;
use verbb\auth\clients\wechat\provider\WebProvider as WeChatProvider;
use verbb\auth\models\Token;

class WeChat extends WeChatProvider
{
    // Traits
    // =========================================================================

    use ProviderTrait;


    // Public Methods
    // =========================================================================

    public function getBaseApiUrl(?Token $token): ?string
    {
        return 'https://api.weixin.qq.com/sns';
    }

    public function getApiRequestQueryParams(?Token $token): array
    {
        $accessToken = $token?->getToken();

        // WeChat only accepts the token in the URL, along with the user's OpenID from the token response.
        return array_filter([
            'access_token' => (string)$accessToken,
            'openid' => $accessToken?->getValues()['openid'] ?? null,
        ]);
    }
}
