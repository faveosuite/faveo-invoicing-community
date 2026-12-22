<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationSuggestion;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Works out which clients look like one organisation, from their free-text company names and
 * corporate e-mail domains. It only reads; OrganizationSuggester stores the proposals.
 *
 * Signals: same corporate domain + same company = strong; same corporate domain = medium;
 * same company with only free-mail addresses = weak.
 */
class OrganizationProposalBuilder
{
    /** Company values that say nothing about the employer. */
    private const JUNK_COMPANIES = [
        '', 'na', 'n a', 'none', 'nil', 'null', 'test', 'testing', 'self', 'self employed', 'individual',
        'personal', 'home', 'private', 'freelance', 'freelancer', 'student', 'no', 'nothing', 'abc', 'xyz',
        'demo', 'company', 'my company', 'unknown', 'other', 'others',
    ];

    /**
     * @return array<string, array<string, mixed>> suggestion key => name, domain, user_ids, score
     */
    public function build(int $minMembers): array
    {
        [$byDomain, $byCompany] = $this->groupUnaffiliatedClients();

        $covered = [];

        return $this->domainProposals($byDomain, $minMembers, $covered)
            + $this->companyProposals($byCompany, $minMembers, $covered);
    }

    /**
     * Clients who belong to no organisation, grouped by corporate e-mail domain and by
     * normalised company name. Members of a deleted organisation are free to be suggested again.
     *
     * @return array{0: array<string, list<array{id: int, company: string, norm: string}>>, 1: array<string, list<array{id: int, company: string, domain: string|null}>>}
     */
    private function groupUnaffiliatedClients(): array
    {
        $members = DB::table('organization_user')
            ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
            ->whereNull('organizations.deleted_at')
            ->pluck('organization_user.user_id')->flip();

        $byDomain = [];
        $byCompany = [];

        User::query()->where('role', '!=', 'admin')->select(['id', 'email', 'company'])
            ->orderBy('id')
            ->chunk(2000, function (Collection $users) use ($members, &$byDomain, &$byCompany): void {
                foreach ($users as $user) {
                    if ($members->has($user->id)) {
                        continue;
                    }
                    $company = trim((string) $user->company);
                    $norm = $this->meaningfulCompany($company);
                    $corporate = $this->corporateDomain($user->email);

                    if ($corporate !== null) {
                        $byDomain[$corporate][] = ['id' => (int) $user->id, 'company' => $company, 'norm' => $norm];
                    }
                    if ($norm !== '') {
                        $byCompany[$norm][] = ['id' => (int) $user->id, 'company' => $company, 'domain' => $corporate];
                    }
                }
            });

        return [$byDomain, $byCompany];
    }

    /**
     * The normalised company name, or '' when it says nothing about the employer.
     */
    private function meaningfulCompany(string $company): string
    {
        $norm = Organization::normaliseName($company);

        return in_array($norm, self::JUNK_COMPANIES, true) || strlen($norm) < 2 ? '' : $norm;
    }

    private function corporateDomain(?string $email): ?string
    {
        $domain = DomainNormalizer::fromEmail($email);

        return $domain !== null && ! DomainNormalizer::isFreeMail($domain) ? $domain : null;
    }

    /**
     * A domain an organisation already owns is still proposed (its clients are not members
     * yet); the admin page shows it as matching that organisation, to be merged into it.
     *
     * @param  array<string, list<array{id: int, company: string, norm: string}>>  $byDomain
     * @param  array<string, true>  $covered  company names a domain proposal already stands for
     * @return array<string, array<string, mixed>>
     */
    private function domainProposals(array $byDomain, int $minMembers, array &$covered): array
    {
        $proposals = [];
        foreach ($byDomain as $domain => $rows) {
            if (count($rows) < $minMembers) {
                continue;
            }
            $norms = collect($rows)->pluck('norm')->filter()->countBy()->sortDesc();
            $topNorm = (string) $norms->keys()->first();
            $sameCompany = $topNorm !== '' && $norms->first() >= 2;
            $name = $sameCompany
                ? (string) (collect($rows)->firstWhere('norm', $topNorm)['company'] ?? $topNorm)
                : $this->nameFromDomain((string) $domain);

            $proposals['domain:'.$domain] = [
                'name' => $name,
                'domain' => (string) $domain,
                'user_ids' => array_column($rows, 'id'),
                'score' => $sameCompany ? OrganizationSuggestion::STRONG : OrganizationSuggestion::MEDIUM,
            ];
            if ($topNorm !== '') {
                $covered[$topNorm] = true;
            }
        }

        return $proposals;
    }

    /**
     * Same company, but no shared corporate domain (free-mail addresses): weak.
     *
     * @param  array<string, list<array{id: int, company: string, domain: string|null}>>  $byCompany
     * @param  array<string, true>  $covered
     * @return array<string, array<string, mixed>>
     */
    private function companyProposals(array $byCompany, int $minMembers, array $covered): array
    {
        $proposals = [];
        foreach ($byCompany as $norm => $rows) {
            if (isset($covered[$norm]) || count($rows) < $minMembers || collect($rows)->pluck('domain')->filter()->isNotEmpty()) {
                continue;
            }
            $proposals['company:'.$norm] = [
                'name' => (string) collect($rows)->pluck('company')->countBy()->sortDesc()->keys()->first(),
                'domain' => null,
                'user_ids' => array_column($rows, 'id'),
                'score' => OrganizationSuggestion::WEAK,
            ];
        }

        return $proposals;
    }

    private function nameFromDomain(string $domain): string
    {
        $label = explode('.', $domain)[0];

        return ucwords(str_replace(['-', '_'], ' ', $label));
    }
}
