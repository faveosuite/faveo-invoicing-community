<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationDomain;
use App\Model\Organization\OrganizationExternalRef;
use App\Model\Organization\OrganizationLinkDismissal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Matches an organisation from another system (Faveo Helpdesk) to a Faveo Invoicing organisation.
 *
 * Rules, first decisive hit wins:
 *  1. stored external reference          → matched, exact   (auto-link allowed)
 *  2. one organisation owns a domain     → matched, high    (auto-link allowed)
 *  3. shared member e-mails              → ambiguous, medium (staff/agent confirms)
 *  4. normalised name                    → ambiguous, low    (never auto-linked)
 *  5. nothing                            → none
 * More than one candidate at any rule is "ambiguous". An organisation someone unlinked from this
 * record (OrganizationLinkDismissal) is never offered for it again by rules 2-4, and one already
 * linked to another record of the system is only a candidate (linking it would move that link).
 */
class OrganizationMatcher
{
    public const MAX_MEMBER_EMAILS = 50;

    public const MAX_BATCH = 100;

    /**
     * @param  array<string, mixed>  $item  key, external_system, external_id, name, domains (list or comma string), member_emails[]
     * @return array<string, mixed>
     */
    public function match(array $item): array
    {
        $result = ['key' => $item['key'] ?? ($item['external_id'] ?? null)];
        $system = OrganizationExternalRef::normalizeSystem((string) ($item['external_system'] ?? OrganizationExternalRef::FAVEO));
        $externalId = OrganizationExternalRef::normalizeId($item['external_id'] ?? '');

        // 1. External reference.
        $decision = $this->matchByExternalRef($system, $externalId);
        if ($decision !== null) {
            return $result + $decision;
        }

        // Organisations someone unlinked from this record are not it.
        $dismissed = OrganizationLinkDismissal::organizationIds($system, $externalId);

        // 2. Domain, 3. member e-mails, 4. name.
        $decision = $this->matchByDomain($item, $system, $externalId, $dismissed)
            ?? $this->matchByMembers($item, $dismissed)
            ?? $this->matchByName($item, $dismissed);
        if ($decision !== null) {
            return $result + $decision;
        }

        // "unlinked": nothing matches because someone removed this record's link, so the helpdesk can say so instead of "none found".
        return $result + ['status' => 'none', 'organization' => null, 'matched_by' => null, 'confidence' => null, 'candidates' => [], 'unlinked' => $dismissed !== []];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function matchByExternalRef(string $system, string $externalId): ?array
    {
        if ($externalId === '') {
            return null;
        }
        $ref = OrganizationExternalRef::where('system', $system)->where('external_id', $externalId)
            ->whereHas('organization')->first();

        return $ref ? $this->decided($ref->organization_id, 'external_ref', 'exact') : null;
    }

    /**
     * Free-mail domains never match.
     *
     * @param  array<string, mixed>  $item
     * @param  list<int>  $dismissed
     * @return array<string, mixed>|null
     */
    private function matchByDomain(array $item, string $system, string $externalId, array $dismissed): ?array
    {
        $domains = array_values(array_filter(
            DomainNormalizer::many($item['domains'] ?? []),
            fn (string $d): bool => ! DomainNormalizer::isFreeMail($d),
        ));
        if ($domains === []) {
            return null;
        }
        $orgIds = array_values(array_diff(OrganizationDomain::whereIn('domain', $domains)->whereHas('organization')
            ->distinct()->pluck('organization_id')->map(fn ($id): int => (int) $id)->all(), $dismissed));
        if (count($orgIds) === 1 && ! $this->linkedElsewhere($orgIds[0], $system, $externalId)) {
            return $this->decided($orgIds[0], 'domain', 'high');
        }

        return $orgIds !== []
            ? $this->ambiguous(array_map(fn (int $id): array => ['id' => $id, 'matched_by' => 'domain'], $orgIds))
            : null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<int>  $dismissed
     * @return array<string, mixed>|null
     */
    private function matchByMembers(array $item, array $dismissed): ?array
    {
        $emails = collect((array) ($item['member_emails'] ?? []))->filter(fn (mixed $e): bool => is_string($e) && str_contains($e, '@'))
            ->map(fn (string $e): string => strtolower(trim($e)))->unique()->take(self::MAX_MEMBER_EMAILS)->values();
        if ($emails->isEmpty()) {
            return null;
        }
        $shared = DB::table('organization_user')
            ->join('users', 'users.id', '=', 'organization_user.user_id')
            ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
            ->whereNull('organizations.deleted_at')
            ->whereIn(DB::raw('LOWER(users.email)'), $emails->all())
            ->whereNotIn('organization_user.organization_id', $dismissed)
            ->groupBy('organization_user.organization_id')
            ->selectRaw('organization_user.organization_id as id, COUNT(*) as shared')
            ->orderByDesc('shared')
            ->get();

        return $shared->isNotEmpty()
            ? $this->ambiguous(
                $shared->map(fn ($row): array => ['id' => (int) $row->id, 'matched_by' => 'members', 'shared_members' => (int) $row->shared])->values()->all(),
                'members',
                'medium',
            )
            : null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<int>  $dismissed
     * @return array<string, mixed>|null
     */
    private function matchByName(array $item, array $dismissed): ?array
    {
        $name = Organization::normaliseName((string) ($item['name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $candidates = $this->byNormalisedName($name)->diff($dismissed)->values();

        return $candidates->isNotEmpty()
            ? $this->ambiguous($candidates->map(fn (int $id): array => ['id' => $id, 'matched_by' => 'name'])->values()->all(), 'name', 'low')
            : null;
    }

    /**
     * Single lookup (GET organizations/lookup): by member e-mail, domain, external ref or name.
     *
     * @param  array<string, mixed>  $query  email, domain, external_system, external_id, name
     * @return list<array<string, mixed>>
     */
    public function lookup(array $query): array
    {
        if (! empty($query['email'])) {
            $email = strtolower(trim((string) $query['email']));
            $byMember = DB::table('organization_user')
                ->join('users', 'users.id', '=', 'organization_user.user_id')
                ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
                ->whereNull('organizations.deleted_at')
                ->where(DB::raw('LOWER(users.email)'), $email)
                ->orderByDesc('organization_user.is_primary')
                // Stable order for the rest: the organisation the client joined first comes next.
                ->orderBy('organization_user.created_at')
                ->orderBy('organization_user.id')
                ->pluck('organization_user.organization_id')->map(fn ($id): int => (int) $id);
            if ($byMember->isNotEmpty()) {
                return $this->hydrate($byMember->map(fn (int $id): array => ['id' => $id, 'matched_by' => 'member', 'confidence' => 'exact'])->values()->all());
            }
            $query['domain'] = DomainNormalizer::fromEmail($email);
        }

        $match = $this->match([
            'external_system' => $query['external_system'] ?? 'faveo',
            'external_id' => $query['external_id'] ?? null,
            'domains' => array_filter([(string) ($query['domain'] ?? '')]),
            'name' => $query['name'] ?? null,
        ]);

        if ($match['status'] === 'matched') {
            return [['organization' => $match['organization'], 'matched_by' => $match['matched_by'], 'confidence' => $match['confidence']]];
        }

        return array_values(array_map(fn (array $c): array => [
            'organization' => ['id' => $c['id'], 'name' => $c['name']],
            'matched_by' => $c['matched_by'],
            'confidence' => $match['confidence'],
        ], (array) $match['candidates']));
    }

    /**
     * The organisation is already linked to another record of the system: linking it here would
     * move that link, so it is never done without someone choosing it.
     */
    private function linkedElsewhere(int $organizationId, string $system, string $externalId): bool
    {
        return $externalId !== '' && OrganizationExternalRef::where('organization_id', $organizationId)->where('system', $system)
            ->where('external_id', '!=', $externalId)->exists();
    }

    /**
     * @return Collection<int, int>
     */
    private function byNormalisedName(string $normalised): Collection
    {
        $first = explode(' ', $normalised)[0];

        return Organization::query()
            ->where('name', 'like', '%'.addcslashes($first, '%_\\').'%')
            ->limit(200)
            ->get(['id', 'name'])
            ->filter(fn (Organization $o): bool => Organization::normaliseName($o->name) === $normalised)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function decided(int $organizationId, string $by, string $confidence): array
    {
        $org = Organization::find($organizationId);

        return [
            'status' => 'matched',
            'organization' => $org ? ['id' => $org->id, 'name' => $org->name] : null,
            'matched_by' => $by,
            'confidence' => $confidence,
            'candidates' => $org ? [['id' => $org->id, 'name' => $org->name, 'matched_by' => $by]] : [],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<string, mixed>
     */
    private function ambiguous(array $candidates, string $by = 'domain', string $confidence = 'high'): array
    {
        return [
            'status' => 'ambiguous',
            'organization' => null,
            'matched_by' => $by,
            'confidence' => $confidence,
            'candidates' => array_map(fn (array $c): array => array_diff_key($c, ['confidence' => 1]), $this->hydrate($candidates, false)),
        ];
    }

    /**
     * Adds names to {id, ...} candidates, dropping deleted organisations.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function hydrate(array $rows, bool $wrap = true): array
    {
        $names = Organization::whereIn('id', array_column($rows, 'id'))->pluck('name', 'id');

        return array_values(collect($rows)->filter(fn (array $r): bool => $names->has($r['id']))
            ->map(fn (array $r): array => $wrap
                ? ['organization' => ['id' => $r['id'], 'name' => $names[$r['id']]]] + array_diff_key($r, ['id' => 1])
                : ['id' => $r['id'], 'name' => $names[$r['id']]] + array_diff_key($r, ['id' => 1]))
            ->all());
    }
}
