<?php
namespace verbb\auth\helpers;

use Error;
use Exception;
use ReflectionProperty;
use Throwable;

class ExceptionMessage
{
    // Static Methods
    // =========================================================================

    /**
     * Removes secrets from an exception's message. Request exceptions include the full URL, which can hold secrets for
     * providers that send them as query params.
     */
    public static function redact(Throwable $e, array $secrets = []): void
    {
        $message = $e->getMessage();
        $redacted = $message;

        foreach (array_unique(array_filter($secrets, static fn($secret): bool => is_string($secret) && $secret !== '')) as $secret) {
            $redacted = str_replace([$secret, rawurlencode($secret), urlencode($secret)], '[redacted]', $redacted);
        }

        $redacted = preg_replace('/([?&](?:access_token|refresh_token|client_secret|oauth_token|appsecret_proof)=)[^&#\s`\'"]+/i', '$1[redacted]', $redacted) ?? $redacted;

        if ($redacted === $message) {
            return;
        }

        // Update the message in place so callers still receive the original exception, with its class, code, request and response
        $property = new ReflectionProperty($e instanceof Exception ? Exception::class : Error::class, 'message');
        $property->setValue($e, $redacted);
    }
}
