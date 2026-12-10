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
        $takenDomains = OrganizationDomain::whereHas('organization')->pluck('domain')->flip();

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
            if (count($rows) < $minMembers || $takenDomains->has($domain)) {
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
     */
    public function accept(OrganizationSuggestion $suggestion, ?User $actor, ?string $name = null, ?array $userIds = null): Organization
    {
        return DB::transaction(function () use ($suggestion, $actor, $name, $userIds): Organization {
            $domains = $suggestion->domain !== null && ! OrganizationDomain::where('domain', $suggestion->domain)->whereHas('organization')->exists()
                ? [$suggestion->domain] : [];
            $organization = $this->organizations->create(
                ['name' => $name ?: $suggestion->name, 'domains' => $domains],
                $actor,
                'backfill',
            );
            $this->organizations->addMembers($organization, $this->eligible($suggestion, $userIds), 'member', $actor);
            $this->resolve($suggestion, OrganizationSuggestion::ACCEPTED, $actor, $organization->id);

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
            if ($suggestion->domain !== null && ! OrganizationDomain::where('domain', $suggestion->domain)->whereHas('organization')->exists()) {
                $domains = $organization->domains()->pluck('domain')->push($suggestion->domain)->unique()->values()->all();
                $this->organizations->update($organization, ['domains' => $domains], $actor);
            }
            $this->organizations->addMembers($organization, $this->eligible($suggestion, $userIds), 'member', $actor);
            $this->resolve($suggestion, OrganizationSuggestion::MERGED, $actor, $organization->id);

            return $organization;
        });
    }

    public function ignore(OrganizationSuggestion $suggestion, ?User $actor): void
    {
        $this->resolve($suggestion, OrganizationSuggestion::IGNORED, $actor);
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
            $created[] = $this->accept($suggestion, $actor);
        }

        return $created;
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

    private function resolve(OrganizationSuggestion $suggestion, string $status, ?User $actor, ?int $organizationId = null): void
    {
        $suggestion->update([
            'status' => $status,
            'organization_id' => $organizationId,
            'resolved_by' => $actor?->id,
            'resolved_at' => now(),
        ]);
    }

    private function nameFromDomain(string $domain): string
    {
        $label = explode('.', $domain)[0];

        return ucwords(str_replace(['-', '_'], ' ', $label));
    }
}
