<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Billing\Runner\BillingRunner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class BillingRun extends Command
{
    protected $signature = 'billing:run {--as-of= : Run as if today were this date (YYYY-MM-DD); not allowed in production}';

    protected $description = 'Send renewal reminders, issue renewal invoices, charge saved payment methods, retry and apply overdue steps';

    public function handle(BillingRunner $runner): int
    {
        $asOf = $this->option('as-of');
        if ($asOf !== null && app()->isProduction()) {
            $this->error('--as-of is for testing only and is refused in production.');

            return self::FAILURE;
        }
        $report = $runner->run($asOf !== null ? CarbonImmutable::parse((string) $asOf) : CarbonImmutable::today());
        foreach ($report->counts as $step => $count) {
            $this->line(str_pad($step, 18).$count);
        }

        return self::SUCCESS;
    }
}
