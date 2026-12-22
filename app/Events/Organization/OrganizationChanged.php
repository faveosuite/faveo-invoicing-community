<?php

declare(strict_types=1);

namespace App\Events\Organization;

use App\Model\Organization\Organization;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An organisation was created, updated or deleted, or a member was added or removed.
 * Fired after commit; outbound webhooks listen for it (organization.*).
 */
class OrganizationChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const CREATED = 'organization.created';

    public const UPDATED = 'organization.updated';

    public const DELETED = 'organization.deleted';

    public const MEMBER_ADDED = 'organization.member_added';

    public const MEMBER_REMOVED = 'organization.member_removed';

    /**
     * @param  array{user_id: int, email: string, role: string}|null  $member
     * @param  list<string>  $changed
     */
    public function __construct(
        public readonly string $type,
        public readonly Organization $organization,
        public readonly ?array $member = null,
        public readonly array $changed = [],
    ) {}
}
