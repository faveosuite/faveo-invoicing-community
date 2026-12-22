<?php

namespace App\License\Console\Commands;

use App\License\Models\LicenseReport;
use App\Model\Mailjob\Condition;
use Illuminate\Console\Command;

class LicenseReportsCleanup extends Command
{
    protected $signature = 'app:license-reports-cleanup';

    protected $description = 'License Reports Cleanup';

    public function handle(): void
    {
        $days = Condition::dayCount('licenseReportsCleanup');
        if ($days === null) {
            return;
        }

        // The rows License Logs → Rejected shows.
        LicenseReport::where(fn ($query) => $query->whereNotNull('reason')->orWhereNotNull('license_code'))
            ->where('report_date_time', '<', now()->subDays($days))
            ->delete();
    }
}
