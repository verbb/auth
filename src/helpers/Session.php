<?php
namespace verbb\auth\helpers;

use Craft;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;

use yii\web\BadRequestHttpException;
use yii\web\Cookie;
use yii\web\Response;

class Session
{
    // Static Methods
    // =========================================================================

    public static function get(string $key)
    {
        return Craft::$app->getSession()->get("verbb-auth.{$key}");
    }

    public static function set(string $key, mixed $value): void
    {
        Craft::$app->getSession()->set("verbb-auth.{$key}", $value);
    }

    public static function remove(string $key): void
    {
        Craft::$app->getSession()->remove("verbb-auth.{$key}");
    }

    /**
     * Stores the current `verbb-auth.*` session data in the cache, keyed by the OAuth state, so a callback can
     * still find it when the session doesn't survive the trip to the provider (a different callback host, or a
     * cross-site `form_post` callback). The entry is bound to this browser with a secret cookie, so another
     * browser presenting the same state can't adopt it.
     *
     * When the callback lives on a different host, this browser's cookies won't reach it. In that case the entry
     * is stored unbound and the returned URL sends the browser to the callback host to bind it there first.
     */
    public static function storeSession(?string $callbackUri = null, ?string $authorizationUrl = null): ?string
    {
        $sessionData = [];

        foreach (Craft::$app->getSession() as $k => $value) {
            if (str_starts_with($k, 'verbb-auth.')) {
                $sessionData[$k] = $value;
            }
        }

        $state = $sessionData['verbb-auth.state'] ?? null;

        if (!is_string($state) || $state === '') {
            return null;
        }

        $transaction = [
            'data' => $sessionData,
            'initiatingUserId' => Craft::$app->getUser()->getId(),
            'authorizationUrl' => $authorizationUrl,
            'expiresAt' => time() + self::TRANSACTION_DURATION,
            'browserHash' => null,
        ];

        $browserCallbackUri = is_string($callbackUri) && $callbackUri !== '' ? self::_browserCallbackUri($callbackUri) : null;

        if ($browserCallbackUri && is_string($authorizationUrl) && $authorizationUrl !== '' && !self::_hasSameOrigin($browserCallbackUri)) {
            self::_storeTransaction($state, $transaction);

            return UrlHelper::urlWithParams($browserCallbackUri, [
                self::PREPARE_PARAM => $state,
            ]);
        }

        $browserSecret = self::_bindTransaction($transaction);
        self::_storeTransaction($state, $transaction);
        self::_issueCookie($state, $browserSecret, $transaction['expiresAt']);

        return null;
    }

    /**
     * Restores the session data stored by `storeSession()`, but only for the browser and Craft user that started
     * the flow. The entry is single use. Anything else is ignored, so the callback falls back to the live session
     * and its state check.
     *
     * Also handles the cross-host prepare request, which binds the entry to this browser and ends the request with
     * a redirect to the provider.
     */
    public static function restoreSession(?string $stateKey): void
    {
        $prepareKey = Craft::$app->getRequest()->getQueryParam(self::PREPARE_PARAM);

        if (is_string($prepareKey) && $prepareKey !== '') {
            Craft::$app->end(0, self::_prepareTransaction($prepareKey));
        }

        if (!is_string($stateKey) || $stateKey === '') {
            return;
        }

        $transaction = self::_getTransaction($stateKey);

        if (!$transaction || !is_string($transaction['browserHash'] ?? null) || $transaction['browserHash'] === '') {
            return;
        }

        $browserSecret = Craft::$app->getRequest()->getCookies()->getValue(self::_cookieName($stateKey));

        if (!is_string($browserSecret) || $browserSecret === '' || !hash_equals($transaction['browserHash'], hash('sha256', $browserSecret))) {
            return;
        }

        if (!self::_isInitiatingUser($transaction)) {
            return;
        }

        // Consume the entry before restoring, so the same callback can't be restored twice.
        Craft::$app->getCache()->delete(self::_cacheKey($stateKey));
        self::_clearCookie($stateKey);

        foreach ($transaction['data'] ?? [] as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'verbb-auth.')) {
                Craft::$app->getSession()->set($key, $value);
            }
        }
    }

    public static function setFlash(string $namespace, string $key, mixed $value, bool $removeAfterAccess = true): void
    {
        $session = Craft::$app->getSession();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            // Use the regular calls for CP flashes to ensure they are picked up by the toast
            $method = StringHelper::toCamelCase('set' . $key);
            $session->$method($value);

            // Still show our custom flash
            $key = "$namespace:cp-$key";
        } else {
            $key = "$namespace:$key";
        }

        Craft::$app->getSession()->setFlash($key, $value, $removeAfterAccess);
    }

    public static function getFlash(string $namespace, string $key, mixed $defaultValue = null, bool $delete = false): mixed
    {
        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $key = "$namespace:cp-$key";
        } else {
            $key = "$namespace:$key";
        }

        return Craft::$app->getSession()->getFlash($key, $defaultValue, $delete);
    }

    public static function setError(string $namespace, string $message, bool $forceCp = false): void
    {
        self::setFlash($namespace, 'error', $message);

        // This is mostly for when throwing an error in a callback, which is redirected to the control panel origin
        // However, because callback's are typically a site request (for easier routing, `usePathInfo`), the regular
        // flash calls won't work, as they check for `getIsCpRequest()`
        if ($forceCp) {
            self::setNotificationFlash('error', $message, [
                'icon' => 'alert',
                'iconLabel' => Craft::t('app', 'Error'),
            ]);
        }
    }

    public static function setNotice(string $namespace, string $message, bool $forceCp = false): void
    {
        self::setFlash($namespace, 'notice', $message);

        if ($forceCp) {
            self::setNotificationFlash('notice', $message, [
                'icon' => 'info',
                'iconLabel' => Craft::t('app', 'Notice'),
            ]);
        }
    }

    public static function setSuccess(string $namespace, string $message, bool $forceCp = false): void
    {
        self::setFlash($namespace, 'success', $message);

        if ($forceCp) {
            self::setNotificationFlash('success', $message, [
                'icon' => 'check',
                'iconLabel' => Craft::t('app', 'Success'),
            ]);
        }
    }

    public static function getError(string $namespace): mixed
    {
        return self::getFlash($namespace, 'error');
    }

    public static function getNotice(string $namespace): mixed
    {
        return self::getFlash($namespace, 'notice');
    }

    public static function getSuccess(string $namespace): mixed
    {
        return self::getFlash($namespace, 'success');
    }

    public static function setNotificationFlash(string $type, string $message, array $settings = []): void
    {
        Craft::$app->getSession()->setFlash("cp-notification-$type", [$message, $settings]);
    }


    private static function _prepareTransaction(string $stateKey): Response
    {
        $transaction = self::_getTransaction($stateKey);

        if (!$transaction || ($transaction['browserHash'] ?? null) !== null || !self::_isInitiatingUser($transaction)) {
            throw new BadRequestHttpException('The OAuth request is invalid or has expired.');
        }

        $authorizationUrl = $transaction['authorizationUrl'] ?? null;

        if (!is_string($authorizationUrl) || $authorizationUrl === '') {
            throw new BadRequestHttpException('Unable to find the OAuth authorization URL.');
        }

        $browserSecret = self::_bindTransaction($transaction);
        self::_storeTransaction($stateKey, $transaction);
        self::_issueCookie($stateKey, $browserSecret, $transaction['expiresAt']);

        return Craft::$app->getResponse()->redirect($authorizationUrl);
    }

    private static function _bindTransaction(array &$transaction): string
    {
        $browserSecret = Craft::$app->getSecurity()->generateRandomString(64);
        $transaction['browserHash'] = hash('sha256', $browserSecret);

        return $browserSecret;
    }

    private static function _storeTransaction(string $stateKey, array $transaction): void
    {
        $duration = max(1, $transaction['expiresAt'] - time());

        Craft::$app->getCache()->set(self::_cacheKey($stateKey), $transaction, $duration);
    }

    private static function _getTransaction(string $stateKey): ?array
    {
        $transaction = Craft::$app->getCache()->get(self::_cacheKey($stateKey));

        if (!is_array($transaction)) {
            return null;
        }

        if (($transaction['expiresAt'] ?? 0) < time()) {
            Craft::$app->getCache()->delete(self::_cacheKey($stateKey));

            return null;
        }

        return $transaction;
    }

    private static function _isInitiatingUser(array $transaction): bool
    {
        $initiatingUserId = $transaction['initiatingUserId'] ?? null;
        $currentUserId = Craft::$app->getUser()->getId();

        // A flow started by one Craft user can't be finished while a different user is logged in.
        return $initiatingUserId === null || $currentUserId === null || (string)$initiatingUserId === (string)$currentUserId;
    }

    private static function _hasSameOrigin(string $url): bool
    {
        $callback = parse_url($url);
        $current = parse_url(Craft::$app->getRequest()->getHostInfo());

        if (!is_array($callback) || !is_array($current)) {
            return false;
        }

        return strtolower($callback['scheme'] ?? '') === strtolower($current['scheme'] ?? '') &&
            strtolower($callback['host'] ?? '') === strtolower($current['host'] ?? '') &&
            ($callback['port'] ?? null) === ($current['port'] ?? null);
    }

    private static function _browserCallbackUri(string $callbackUri): string
    {
        // Development proxies (`https://proxy.verbb.io?return=...`) forward to the real callback, which is where
        // the browser's cookie needs to be set.
        $query = parse_url($callbackUri, PHP_URL_QUERY);

        if (is_string($query)) {
            parse_str($query, $params);
            $returnUrl = $params['return'] ?? null;

            if (is_string($returnUrl) && preg_match('/^https?:\/\//i', $returnUrl)) {
                return $returnUrl;
            }
        }

        return $callbackUri;
    }

    private static function _issueCookie(string $stateKey, string $browserSecret, int $expiresAt): void
    {
        $request = Craft::$app->getRequest();
        $cookieConfig = Craft::cookieConfig([], $request);
        $secure = $request->getIsSecureConnection() || ($cookieConfig['secure'] ?? false);

        // `SameSite=None` lets cross-site `form_post` callbacks (Apple) carry the cookie. Browsers only accept it on
        // secure cookies, so plain HTTP falls back to `Lax`.
        $cookie = new Cookie(array_merge($cookieConfig, [
            'name' => self::_cookieName($stateKey),
            'value' => $browserSecret,
            'expire' => $expiresAt,
            'httpOnly' => true,
            'secure' => $secure,
            'sameSite' => $secure ? Cookie::SAME_SITE_NONE : Cookie::SAME_SITE_LAX,
        ]));

        Craft::$app->getResponse()->getCookies()->add($cookie);
    }

    private static function _clearCookie(string $stateKey): void
    {
        Craft::$app->getResponse()->getCookies()->remove(new Cookie(Craft::cookieConfig([
            'name' => self::_cookieName($stateKey),
        ], Craft::$app->getRequest())));
    }

    private static function _cookieName(string $stateKey): string
    {
        return 'verbb_auth_oauth_' . substr(hash('sha256', $stateKey), 0, 32);
    }

    private static function _cacheKey(string $stateKey): string
    {
        return 'verbb-auth.oauth-session.' . hash('sha256', $stateKey);
    }


    // Constants
    // =========================================================================

    public const TRANSACTION_DURATION = 900;
    public const PREPARE_PARAM = 'verbbAuthPrepare';
}
