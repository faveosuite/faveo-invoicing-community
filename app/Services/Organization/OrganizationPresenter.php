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
    public const WITH = ['domains:id,organization_id,domain', 'externalRefs', 'accountManager:id,first_name,last_name,email'];

    /**
     * @return array<string, mixed>
     */
    public static function present(Organization $organization): array
    {
        $manager = $organization->accountManager;

        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'slug' => $organization->slug,
            'domains' => $organization->domains->pluck('domain')->sort()->values()->all(),
            'account_manager' => $manager instanceof User
                ? ['id' => $manager->id, 'name' => trim($manager->first_name.' '.$manager->last_name), 'email' => $manager->email]
                : null,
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
        $known = ['faveo' => 'Faveo Helpdesk', 'faveo_helpdesk' => 'Faveo Helpdesk', 'faveo-helpdesk' => 'Faveo Helpdesk'];

        return $known[strtolower($system)] ?? ucwords(str_replace(['_', '-'], ' ', strtolower($system)));
    }

    /**
     * Short form used inside other payloads: {id, name, external_refs: {system: id}}.
     *
     * @return array{id: int, name: string, external_refs: object}
     */
    public static function brief(Organization $organization): array
    {
        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'external_refs' => self::externalRefMap($organization),
        ];
    }

    /**
     * {system: external_id}, always a JSON object — an empty PHP array would encode as [].
     */
    public static function externalRefMap(Organization $organization): object
    {
        return (object) $organization->externalRefs->pluck('external_id', 'system')->map(fn ($v): string => (string) $v)->all();
    }
}
