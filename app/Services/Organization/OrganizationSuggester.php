<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationDomain;
use App\Model\Organization\OrganizationSuggestion;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds organisation suggestions from clients' free-text company names and corporate e-mail
 * domains. Suggestions are only proposals: staff accept, merge or ignore them.
 *
 * Signals: same corporate domain + same company = strong; same corporate domain = medium;
 * same company with only free-mail addresses = weak.
 */
class OrganizationSuggester
{
    /** Company values that say nothing about the employer. */
    private const JUNK_COMPANIES = [
        '', 'na', 'n a', 'none', 'nil', 'null', 'test', 'testing', 'self', 'self employed', 'individual',
        'personal', 'home', 'private', 'freelance', 'freelancer', 'student', 'no', 'nothing', 'abc', 'xyz',
        'demo', 'company', 'my company', 'unknown', 'other', 'others',
    ];

    public function __construct(private readonly OrganizationService $organizations) {}

    /**
     * Rebuilds pending suggestions. Accepted and ignored suggestions keep their status.
     *
     * @return array<string, int> created, updated, total_pending, strong, medium, weak
     */
    public function build(int $minMembers = 2, bool $dryRun = false): array
    {
        $minMembers = max(2, $minMembers);
        // Members of a deleted organisation are free to be suggested again.
        $members = DB::table('organization_user')
            ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
            ->whereNull('organizations.deleted_at')
            ->pluck('organization_user.user_id')->flip();

        /** @var array<string, list<array{id: int, company: string, norm: string}>> $byDomain */
        $byDomain = [];
        /** @var array<string, list<array{id: int, company: string, domain: string|null}>> $byCompany */
        $byCompany = [];

        User::query()->where('role', '!=', 'admin')->select(['id', 'email', 'company'])
            ->orderBy('id')
            ->chunk(2000, function (Collection $users) use ($members, &$byDomain, &$byCompany): void {
                foreach ($users as $user) {
                    if ($members->has($user->id)) {
                        continue;
                    }
                    $company = trim((string) $user->company);
                    $norm = Organization::normaliseName($company);
                    if (in_array($norm, self::JUNK_COMPANIES, true) || strlen($norm) < 2) {
                        $norm = '';
                    }
                    $domain = DomainNormalizer::fromEmail($user->email);
                    $corporate = $domain !== null && ! DomainNormalizer::isFreeMail($domain) ? $domain : null;

                    if ($corporate !== null) {
                        $byDomain[$corporate][] = ['id' => (int) $user->id, 'company' => $company, 'norm' => $norm];
                    }
                    if ($norm !== '') {
                        $byCompany[$norm][] = ['id' => (int) $user->id, 'company' => $company, 'domain' => $corporate];
                    }
                }
            });

        $proposals = [];
        $covered = [];

        foreach ($byDomain as $domain => $rows) {
            // A domain an organisation already owns is still proposed (its clients are not members
            // yet); the admin page shows it as matching that organisation, to be merged into it.
            if (count($rows) < $minMembers) {
                continue;
            }
            $norms = collect($rows)->pluck('norm')->filter()->countBy()->sortDesc();
            $topNorm = (string) $norms->keys()->first();
            $sameCompany = $topNorm !== '' && $norms->first() >= 2;
            $name = $sameCompany
                ? (string) (collect($rows)->firstWhere('norm', $topNorm)['company'] ?? $topNorm)
                : $this->nameFromDomain($domain);

            $proposals['domain:'.$domain] = [
                'name' => $name,
                'domain' => $domain,
                'user_ids' => array_column($rows, 'id'),
                'score' => $sameCompany ? OrganizationSuggestion::STRONG : OrganizationSuggestion::MEDIUM,
            ];
            if ($topNorm !== '') {
                $covered[$topNorm] = true;
            }
        }

        foreach ($byCompany as $norm => $rows) {
            if (isset($covered[$norm]) || count($rows) < $minMembers) {
                continue;
            }
            // Same company, but no shared corporate domain (free-mail addresses): weak.
            if (collect($rows)->pluck('domain')->filter()->isNotEmpty()) {
                continue;
            }
            $proposals['company:'.$norm] = [
                'name' => (string) collect($rows)->pluck('company')->countBy()->sortDesc()->keys()->first(),
                'domain' => null,
                'user_ids' => array_column($rows, 'id'),
                'score' => OrganizationSuggestion::WEAK,
            ];
        }

        $stats = ['created' => 0, 'updated' => 0, 'strong' => 0, 'medium' => 0, 'weak' => 0];
        foreach ($proposals as $proposal) {
            $stats[OrganizationSuggestion::strength($proposal['score'])]++;
        }

        if (! $dryRun) {
            $existing = OrganizationSuggestion::whereIn('key', array_keys($proposals))->get()->keyBy('key');
            foreach ($proposals as $key => $proposal) {
                $row = $existing->get($key);
                if ($row === null) {
                    OrganizationSuggestion::create(['key' => $key, 'status' => OrganizationSuggestion::PENDING] + $proposal);
                    $stats['created']++;
                } elseif ($row->status === OrganizationSuggestion::PENDING) {
                    $row->update($proposal);
                    $stats['updated']++;
                }
            }
            // Pending suggestions that no longer apply (members joined organisations) are dropped.
            OrganizationSuggestion::where('status', OrganizationSuggestion::PENDING)
                ->whereNotIn('key', array_keys($proposals))->delete();
        }

        return $stats + ['total_pending' => $dryRun ? count($proposals) : OrganizationSuggestion::where('status', OrganizationSuggestion::PENDING)->count()];
    }

    /**
     * Creates an organisation from the suggestion (optionally renamed / with fewer members).
     *
     * @param  list<int>|null  $userIds
     *
     * @throws SuggestionDomainTakenException when another organisation already owns the domain
     */
    public function accept(OrganizationSuggestion $suggestion, ?User $actor, ?string $name = null, ?array $userIds = null): Organization
    {
        return DB::transaction(function () use ($suggestion, $actor, $name, $userIds): Organization {
            $owner = $this->domainOwner($suggestion->domain);
            if ($owner !== null) {
                throw new SuggestionDomainTakenException((string) $suggestion->domain, $owner);
            }
            $organization = $this->organizations->create(
                ['name' => $name ?: $suggestion->name, 'domains' => $suggestion->domain !== null ? [$suggestion->domain] : []],
                $actor,
                'backfill',
            );
            $added = $this->organizations->addMembers($organization, $this->eligible($suggestion, $userIds), 'member', $actor);
            $this->resolve($suggestion, OrganizationSuggestion::ACCEPTED, $actor, $organization->id, [
                'created_organization' => true,
                'added_user_ids' => $added,
            ]);

            return $organization;
        });
    }

    /**
     * Adds the suggestion's clients (and its domain when free) to an existing organisation.
     *
     * @param  list<int>|null  $userIds
     */
    public function merge(OrganizationSuggestion $suggestion, Organization $organization, ?User $actor, ?array $userIds = null): Organization
    {
        return DB::transaction(function () use ($suggestion, $organization, $actor, $userIds): Organization {
            $addedDomain = null;
            if ($suggestion->domain !== null && ! OrganizationDomain::where('domain', $suggestion->domain)->whereHas('organization')->exists()) {
                $domains = $organization->domains()->pluck('domain')->push($suggestion->domain)->unique()->values()->all();
                $this->organizations->update($organization, ['domains' => $domains], $actor);
                $addedDomain = $suggestion->domain;
            }
            $added = $this->organizations->addMembers($organization, $this->eligible($suggestion, $userIds), 'member', $actor);
            $this->resolve($suggestion, OrganizationSuggestion::MERGED, $actor, $organization->id, [
                'added_user_ids' => $added,
                'added_domain' => $addedDomain,
            ]);

            return $organization;
        });
    }

    public function ignore(OrganizationSuggestion $suggestion, ?User $actor): void
    {
        $this->resolve($suggestion, OrganizationSuggestion::IGNORED, $actor);
    }

    /**
     * Takes back an accept, merge or ignore: the clients it added leave the organisation again (an
     * organisation it created is deleted, a domain it added is removed) and the suggestion is
     * pending once more.
     *
     * @throws SuggestionUndoException when the organisation it created has changed since
     */
    public function undo(OrganizationSuggestion $suggestion, ?User $actor): void
    {
        DB::transaction(function () use ($suggestion, $actor): void {
            $resolution = $suggestion->resolution ?? [];
            $organization = $suggestion->organization_id !== null ? Organization::find($suggestion->organization_id) : null;
            $added = array_map('intval', $resolution['added_user_ids'] ?? []);

            if ($organization !== null && $suggestion->status !== OrganizationSuggestion::IGNORED) {
                if (! empty($resolution['created_organization'])) {
                    $others = $organization->members()->whereNotIn('users.id', $added)->exists();
                    if ($others || $organization->externalRefs()->exists()) {
                        throw new SuggestionUndoException($organization);
                    }
                }

                foreach ($organization->members()->whereIn('users.id', $added)->get() as $member) {
                    $this->organizations->removeMember($organization, $member, $actor);
                }

                if (! empty($resolution['created_organization'])) {
                    $this->organizations->delete($organization, $actor);
                } elseif (! empty($resolution['added_domain'])) {
                    $domains = $organization->domains()->pluck('domain')->reject(fn (string $d): bool => $d === $resolution['added_domain'])->values()->all();
                    $this->organizations->update($organization, ['domains' => $domains], $actor);
                }
            }

            $suggestion->refresh()->update([
                'status' => OrganizationSuggestion::PENDING,
                'organization_id' => null,
                'resolved_by' => null,
                'resolved_at' => null,
                'resolution' => null,
            ]);
        });
    }

    /**
     * Why the clients were grouped, in plain words for the admin page.
     *
     * @return list<string>
     */
    public function reasons(OrganizationSuggestion $suggestion, ?Organization $owner = null): array
    {
        $count = count($suggestion->user_ids);
        $reasons = [];

        if ($suggestion->domain !== null) {
            $reasons[] = __('organizations.reason_shared_domain', ['count' => $count, 'domain' => $suggestion->domain]);
            $reasons[] = $suggestion->score >= OrganizationSuggestion::STRONG
                ? __('organizations.reason_company_matches', ['name' => $suggestion->name])
                : __('organizations.reason_name_from_domain');
        } else {
            $reasons[] = __('organizations.reason_same_company', ['count' => $count, 'name' => $suggestion->name]);
            $reasons[] = __('organizations.reason_free_mail_only');
        }

        if ($owner !== null) {
            $reasons[] = __('organizations.reason_domain_owned', ['domain' => (string) $suggestion->domain, 'name' => $owner->name]);
        }

        return array_map('strval', $reasons);
    }

    /**
     * Accepts every pending strong suggestion (organizations:suggest --auto-accept-strong).
     *
     * @return list<Organization>
     */
    public function acceptStrong(?User $actor = null): array
    {
        $created = [];
        foreach (OrganizationSuggestion::where('status', OrganizationSuggestion::PENDING)->where('score', '>=', OrganizationSuggestion::STRONG)->get() as $suggestion) {
            // Suggestions matching an existing organisation are left for staff to merge.
            if ($this->domainOwner($suggestion->domain) !== null) {
                continue;
            }
            $created[] = $this->accept($suggestion, $actor);
        }

        return $created;
    }

    /**
     * The (not deleted) organisation that owns the domain, if any.
     */
    public function domainOwner(?string $domain): ?Organization
    {
        return $domain === null ? null : $this->domainOwners([$domain])[$domain] ?? null;
    }

    /**
     * @param  array<array-key, mixed>  $domains  domains (null / empty entries are skipped)
     * @return array<string, Organization> domain => owning organisation
     */
    public function domainOwners(array $domains): array
    {
        $domains = array_values(array_unique(array_filter($domains, fn ($d): bool => is_string($d) && $d !== '')));
        if ($domains === []) {
            return [];
        }

        $owners = [];
        foreach (OrganizationDomain::whereIn('domain', $domains)->whereHas('organization')->with('organization:id,name')->get() as $row) {
            if ($row->organization instanceof Organization) {
                $owners[$row->domain] = $row->organization;
            }
        }

        return $owners;
    }

    /**
     * Suggestion members that still exist and are clients, limited to $userIds when given.
     *
     * @param  list<int>|null  $userIds
     * @return list<int>
     */
    private function eligible(OrganizationSuggestion $suggestion, ?array $userIds): array
    {
        $ids = $userIds === null ? $suggestion->user_ids : array_values(array_intersect($suggestion->user_ids, $userIds));

        return array_values(User::whereIn('id', $ids)->where('role', '!=', 'admin')->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * @param  array<string, mixed>|null  $resolution  what was changed, for undo()
     */
    private function resolve(OrganizationSuggestion $suggestion, string $status, ?User $actor, ?int $organizationId = null, ?array $resolution = null): void
    {
        $suggestion->update([
            'status' => $status,
            'organization_id' => $organizationId,
            'resolved_by' => $actor?->id,
            'resolved_at' => now(),
            'resolution' => $resolution,
        ]);
    }

    private function nameFromDomain(string $domain): string
    {
        $label = explode('.', $domain)[0];

        return ucwords(str_replace(['-', '_'], ' ', $label));
    }
}
