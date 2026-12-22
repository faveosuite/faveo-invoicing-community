<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

/**
 * X-Faveo-Signature: "v1=" + hex(HMAC-SHA256(secret, timestamp + "." + raw body)).
 * Receivers recompute it from the X-Faveo-Timestamp header and the raw request body, compare in
 * constant time and reject timestamps more than 5 minutes away from their clock.
 */
final class WebhookSigner
{
    public const VERSION = 'v1';

    public const TOLERANCE_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return self::VERSION.'='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function verify(string $secret, string $timestamp, string $body, string $signature, ?int $now = null): bool
    {
        if (! ctype_digit($timestamp) || abs(($now ?? time()) - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(self::sign($secret, (int) $timestamp, $body), $signature);
    }

    public static function newSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(24));
    }
}
