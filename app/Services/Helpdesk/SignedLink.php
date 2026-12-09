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

    private static function key(): string
    {
        return (string) config('app.key');
    }
}
