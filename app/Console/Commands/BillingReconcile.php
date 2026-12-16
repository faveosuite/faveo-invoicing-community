<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Billing\Payments\AttemptReconciler;
use Illuminate\Console\Command;

class BillingReconcile extends Command
{
    protected $signature = 'billing:reconcile';

    protected $description = 'Look up billing charges with no final answer (unknown, pending) and expire old approval links';

    public function handle(AttemptReconciler $reconciler): int
    {
        $this->info('Reconciled '.$reconciler->run().' billing charges.');

        return self::SUCCESS;
    }
}
