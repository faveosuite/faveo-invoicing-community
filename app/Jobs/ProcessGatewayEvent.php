<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Model\Payment\GatewayEvent;
use App\Services\Payment\WebhookInbox;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ProcessGatewayEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 8;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600, 7200, 21600, 43200];

    public function __construct(public int $gatewayEventId)
    {
    }

    public function handle(WebhookInbox $inbox): void
    {
        $event = GatewayEvent::find($this->gatewayEventId);
        if ($event !== null) {
            $inbox->process($event);
        }
    }
}
