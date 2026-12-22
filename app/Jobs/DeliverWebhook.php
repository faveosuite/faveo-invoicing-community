<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Webhooks\WebhookDeliverer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * First attempt of a webhook delivery. Retries are not queued jobs: helpdesk:webhooks-deliver
 * picks up due deliveries every minute, so they also go out on installs without a queue worker.
 */
class DeliverWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $deliveryId)
    {
        $this->onQueue('webhooks');
    }

    public function handle(WebhookDeliverer $deliverer): void
    {
        $deliverer->deliver($this->deliveryId);
    }
}
