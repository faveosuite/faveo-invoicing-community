<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Billing\Events\Dispatcher;
use Illuminate\Console\Command;

class BillingDispatchEvents extends Command
{
    protected $signature = 'billing:dispatch-events {--failed : Also try the events that were given up on}';

    protected $description = 'Deliver recorded billing events to their listeners (emails, license sync, alerts)';

    public function handle(Dispatcher $dispatcher): int
    {
        if ($this->option('failed')) {
            $this->info($dispatcher->retryFailed().' failed billing events are tried again.');
        }
        $this->info('Dispatched '.$dispatcher->run().' billing events.');

        return self::SUCCESS;
    }
}
