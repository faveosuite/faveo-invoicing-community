<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Model\Organization\Organization;
use RuntimeException;

/**
 * The organisation a suggestion created has been changed since (other clients added, or linked to
 * another system), so undoing the suggestion would throw that work away.
 */
class SuggestionUndoException extends RuntimeException
{
    public function __construct(public readonly Organization $organization)
    {
        parent::__construct(__('organizations.undo_blocked', ['name' => $organization->name]));
    }
}
