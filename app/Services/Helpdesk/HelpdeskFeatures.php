<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

/**
 * Feature flags reported by helpdesk/ping so Faveo Helpdesk can degrade gracefully against
 * older Faveo Invoicing releases.
 */
final class HelpdeskFeatures
{
    public const API_VERSION = '2026-12';

    /**
     * @return array<string, bool>
     */
    public static function all(): array
    {
        return [
            'scoped_tokens' => true,
            'licence_masking' => true,
            'exact_filters' => true,
            'organizations' => true,
            'customer_context' => true,
            'search' => true,
        ];
    }
}
