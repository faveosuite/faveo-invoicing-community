<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use Illuminate\Http\Request;

/**
 * Masks licence codes for integrations that only need to recognise a licence, not use it.
 */
final class LicenceMask
{
    /**
     * "XXXX-XXXX-XXXX-1234": the last four characters (the agent count) stay readable.
     */
    public static function mask(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return 'XXXX-XXXX-XXXX-'.substr($code, -4);
    }

    /**
     * Licence codes are masked when asked for (?mask_licence=1) and always for scoped tokens
     * without helpdesk.subscriptions.
     */
    public static function shouldMask(Request $request): bool
    {
        return $request->boolean('mask_licence')
            || ! HelpdeskScopes::allows($request, HelpdeskScopes::SUBSCRIPTIONS);
    }
}
