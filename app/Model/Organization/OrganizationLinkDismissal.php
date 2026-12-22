<?php

declare(strict_types=1);

namespace App\Model\Organization;

use Illuminate\Database\Eloquent\Model;

/**
 * A removed link between an organisation and a record in another system (e.g. Faveo Helpdesk
 * organisation 1207): matching no longer offers this organisation for that record until someone
 * links them again.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $system
 * @property string $external_id
 * @property string|null $dismissed_by
 */
class OrganizationLinkDismissal extends Model
{
    protected $fillable = ['organization_id', 'system', 'external_id', 'dismissed_by'];

    /**
     * Ids of the organisations someone unlinked from this external record.
     *
     * @return list<int>
     */
    public static function organizationIds(string $system, string $externalId): array
    {
        if ($externalId === '') {
            return [];
        }

        return array_values(self::query()->where('system', OrganizationExternalRef::normalizeSystem($system))
            ->where('external_id', OrganizationExternalRef::normalizeId($externalId))
            ->pluck('organization_id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * Remember that this organisation is not that external record.
     */
    public static function record(int $organizationId, string $system, string $externalId, ?string $by): void
    {
        self::query()->updateOrCreate(
            ['organization_id' => $organizationId, 'system' => $system, 'external_id' => $externalId],
            ['dismissed_by' => $by],
        );
    }
}
