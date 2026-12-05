<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payment\AutoRenewal\RenewalReconciler;
use Illuminate\Console\Command;

class ReconcileAutoRenewals extends Command
{
    protected $signature = 'auto-renewals:reconcile';

    protected $description = 'Check auto-renewals with the gateway and apply anything a webhook missed';

    public function handle(RenewalReconciler $reconciler): int
    {
        $counts = $reconciler->run();
        $this->info(collect($counts)->map(fn (int $n, string $k): string => "{$k}: {$n}")->implode(', '));

        return self::SUCCESS;
    }
}
