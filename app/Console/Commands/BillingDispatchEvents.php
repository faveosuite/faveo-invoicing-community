<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Billing\Events\Dispatcher;
use Illuminate\Console\Command;

class BillingDispatchEvents extends Command
{
    protected $signature = 'billing:dispatch-events';

    protected $description = 'Deliver recorded billing events to their listeners (emails, license sync, alerts)';

    public function handle(Dispatcher $dispatcher): int
    {
        $this->info('Dispatched '.$dispatcher->run().' billing events.');

        return self::SUCCESS;
    }
}
