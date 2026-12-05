<?php

namespace App\Jobs;

use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The admin switched a gateway's auto-renewal off: cancel its auto-renewals. */
class CancelGatewaySubscriptionsJob implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $gateway)
    {
    }

    public function handle(AutoRenewalManager $manager): void
    {
        $manager->disableGateway($this->gateway);
    }
}
