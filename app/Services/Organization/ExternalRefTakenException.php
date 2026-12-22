<?php

declare(strict_types=1);

namespace App\Services\Organization;

use RuntimeException;

/**
 * The (system, external_id) pair is already linked to another organisation.
 */
class ExternalRefTakenException extends RuntimeException
{
    public function __construct(public readonly int $organizationId)
    {
        parent::__construct('External reference already linked to organisation '.$organizationId);
    }
}
