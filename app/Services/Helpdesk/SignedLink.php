<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use DateTimeInterface;

/**
 * Builds expiring signed URLs for web (non-/v3) paths, verifiable by Laravel's "signed"
 * middleware. URL::temporarySignedRoute() cannot be used from a /v3 request: only the /v3
 * mirror of the routes is registered then, so it would sign the /v3 URL instead of the
 * browser page.
 */
final class SignedLink
{
    /**
     * @param  array<string, scalar>  $query
     */
    public static function make(string $path, array $query, DateTimeInterface $expiresAt): string
    {
        $query['expires'] = $expiresAt->getTimestamp();
        ksort($query);

        $url = url($path).'?'.http_build_query($query);

        return $url.'&signature='.hash_hmac('sha256', $url, self::key());
    }

    /**
     * True when $signature was made by make() for this path and query and has not expired.
     *
     * @param  array<string, scalar|null>  $query  the signed parameters, including "expires"
     */
    public static function verify(string $path, array $query, string $signature): bool
    {
        $expires = (int) ($query['expires'] ?? 0);
        if ($signature === '' || $expires < time()) {
            return false;
        }

        $query = array_map(strval(...), $query);
        ksort($query);
        $expected = hash_hmac('sha256', url($path).'?'.http_build_query($query), self::key());

        return hash_equals($expected, $signature);
    }

    private static function key(): string
    {
        return (string) config('app.key');
    }
}
