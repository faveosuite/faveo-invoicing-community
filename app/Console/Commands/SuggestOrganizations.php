<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Organization\OrganizationSuggester;
use Illuminate\Console\Command;

/**
 * Proposes organisations from clients' company names and corporate e-mail domains. Nothing is
 * created unless --auto-accept-strong is given; staff review the rest under Organisations › Suggestions.
 */
class SuggestOrganizations extends Command
{
    protected $signature = 'organizations:suggest
        {--min-members=2 : Smallest group of clients worth suggesting}
        {--dry-run : Report what would be suggested without saving}
        {--auto-accept-strong : Create organisations for strong suggestions right away}';

    protected $description = 'Suggest organisations from client company names and e-mail domains';

    public function handle(OrganizationSuggester $suggester): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $stats = $suggester->build((int) $this->option('min-members'), $dryRun);

        $this->table(['Created', 'Updated', 'Pending', 'Strong', 'Medium', 'Weak'], [[
            $stats['created'], $stats['updated'], $stats['total_pending'], $stats['strong'], $stats['medium'], $stats['weak'],
        ]]);

        if ($dryRun) {
            $this->info('Dry run: nothing was saved.');

            return self::SUCCESS;
        }

        if ($this->option('auto-accept-strong')) {
            $created = $suggester->acceptStrong();
            foreach ($created as $organization) {
                $this->line(sprintf('Created organisation #%d %s', $organization->id, $organization->name));
            }
            $this->info(count($created).' organisation(s) created from strong suggestions.');
        }

        return self::SUCCESS;
    }
}
