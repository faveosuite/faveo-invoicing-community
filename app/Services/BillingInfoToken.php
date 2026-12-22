<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * What /api/getOrder answers to a license code, and /api/billingInfo takes back as `order`. Installed
 * helpdesks pass it on untouched. It proves the caller has the license, which a guessed order number doesn't.
 */
class BillingInfoToken
{
    private const string PURPOSE = 'billing-info';

    /** Used within seconds; short, because it travels in a URL and URLs end up in logs. */
    private const int VALID_MINUTES = 60;

    public static function for(string $orderNumber): string
    {
        return Crypt::encryptString(implode('|', [self::PURPOSE, now()->addMinutes(self::VALID_MINUTES)->getTimestamp(), $orderNumber]));
    }

    /** The order number inside a valid token, else null (a plain order number, an old or foreign token). */
    public static function orderNumber(string $token): ?string
    {
        try {
            $parts = explode('|', Crypt::decryptString($token), 3);
        } catch (DecryptException) {
            return null;
        }

        return count($parts) === 3 && $parts[0] === self::PURPOSE && (int) $parts[1] >= now()->getTimestamp() ? $parts[2] : null;
    }
}
