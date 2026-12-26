<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Model\Organization\Organization;
use RuntimeException;

/**
 * A suggestion's domain already belongs to an organisation: creating another one would split the
 * same company in two, so the suggestion has to be merged into the owner instead.
 */
class SuggestionDomainTakenException extends RuntimeException
{
    public function __construct(public readonly string $domain, public readonly Organization $organization)
    {
        parent::__construct(__('organizations.suggestion_domain_taken', ['domain' => $domain, 'name' => $organization->name]));
    }
}
