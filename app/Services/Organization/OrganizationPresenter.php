<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationExternalRef;
use App\User;

/**
 * The organisation JSON shape shared by the admin SPA, the /v3 API and webhooks.
 */
final class OrganizationPresenter
{
    /**
     * Relations to eager-load before present().
     *
     * @var list<string>
     */
    public const WITH = ['domains:id,organization_id,domain', 'externalRefs', 'accountManager:id,first_name,last_name,email', self::SALES_MANAGER];

    /**
     * Relations to eager-load before brief().
     *
     * @var list<string>
     */
    public const BRIEF_WITH = ['externalRefs', self::SALES_MANAGER];

    /** The sales manager relation with only the columns the payloads show. */
    public const SALES_MANAGER = 'salesManager:id,first_name,last_name,email';

    /** Display name of the "faveo" external system and its aliases. */
    private const FAVEO_HELPDESK = 'Faveo Helpdesk';

    /**
     * @return array<string, mixed>
     */
    public static function present(Organization $organization): array
    {
        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'slug' => $organization->slug,
            'domains' => $organization->domains->pluck('domain')->sort()->values()->all(),
            'account_manager' => self::staff($organization->accountManager),
            'sales_manager' => self::staff($organization->salesManager),
            'notes' => $organization->notes,
            'source' => $organization->source,
            'external_refs' => $organization->externalRefs->map(fn (OrganizationExternalRef $ref): array => [
                'system' => $ref->system,
                'system_label' => self::systemLabel($ref->system),
                'external_id' => $ref->external_id,
                'external_url' => $ref->external_url,
                'linked_at' => $ref->created_at,
                'linked_by' => $ref->linked_by,
            ])->values()->all(),
            'members_count' => (int) ($organization->members_count ?? $organization->members()->count()),
            'created_at' => $organization->created_at,
            'updated_at' => $organization->updated_at,
        ];
    }

    /**
     * Readable name of an external system id: "faveo" / "faveo_helpdesk" → "Faveo Helpdesk",
     * anything else with "_" / "-" as spaces and words capitalised ("zendesk_eu" → "Zendesk Eu").
     */
    public static function systemLabel(string $system): string
    {
        $known = ['faveo' => self::FAVEO_HELPDESK, 'faveo_helpdesk' => self::FAVEO_HELPDESK, 'faveo-helpdesk' => self::FAVEO_HELPDESK];

        return $known[strtolower($system)] ?? ucwords(str_replace(['_', '-'], ' ', strtolower($system)));
    }

    /**
     * Short form used inside other payloads: {id, name, external_refs: {system: id}, sales_manager}.
     *
     * @return array{id: int, name: string, external_refs: object, sales_manager: array{id: int, name: string, email: string}|null}
     */
    public static function brief(Organization $organization): array
    {
        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'external_refs' => self::externalRefMap($organization),
            'sales_manager' => self::staff($organization->salesManager),
        ];
    }

    /**
     * A staff member named on an organisation (account or sales manager): {id, name, email}, or null.
     *
     * @return array{id: int, name: string, email: string}|null
     */
    public static function staff(?User $user): ?array
    {
        return $user instanceof User
            ? ['id' => (int) $user->id, 'name' => trim($user->first_name.' '.$user->last_name), 'email' => $user->email]
            : null;
    }

    /**
     * {system: external_id}, always a JSON object — an empty PHP array would encode as [].
     */
    public static function externalRefMap(Organization $organization): object
    {
        return (object) $organization->externalRefs->pluck('external_id', 'system')->map(fn ($v): string => (string) $v)->all();
    }
}
