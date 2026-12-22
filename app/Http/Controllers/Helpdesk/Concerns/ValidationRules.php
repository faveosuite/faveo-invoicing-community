<?php

declare(strict_types=1);

namespace App\Http\Controllers\Helpdesk\Concerns;

/**
 * Validation rule fragments shared by the Helpdesk API and organisation endpoints, so a limit
 * is written (and changed) in one place.
 */
final class ValidationRules
{
    /** At least one item, or a value of at least 1. */
    public const MIN_ONE = 'min:1';

    /** Longest identifier, key or name: the length of an indexed string column. */
    public const MAX_KEY = 'max:191';

    /** Longest free-text value such as an e-mail address, a domain or a reason. */
    public const MAX_TEXT = 'max:255';

    /** Largest page of related records (orders, invoices, payments) in a context call. */
    public const MAX_PAGE_SIZE = 'max:25';

    /** Highest page number of related records in a context call. */
    public const MAX_PAGE = 'max:1000';

    private function __construct()
    {
        // Constants only: never instantiated.
    }
}
