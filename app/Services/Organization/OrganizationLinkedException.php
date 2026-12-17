<?php

declare(strict_types=1);

namespace App\Services\Organization;

use RuntimeException;

/**
 * The organisation is already linked to another record of the system, and the caller asked to keep
 * that link (keep_existing) rather than replace it.
 */
class OrganizationLinkedException extends RuntimeException
{
    public function __construct(public readonly string $externalId)
    {
        parent::__construct('Organisation already linked to external record '.$externalId);
    }
}
