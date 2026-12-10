<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Model\Webhook\WebhookDelivery;
use App\Services\Webhooks\WebhookDeliverer;
use Illuminate\Console\Command;

/**
 * Sends webhook deliveries that are due: retries on their backoff, and first attempts whose
 * queued job never ran (no queue worker). Scheduled every minute.
 */
class HelpdeskWebhooksDeliver extends Command
{
    protected $signature = 'helpdesk:webhooks-deliver {--limit=100 : Most deliveries to attempt in one run}';

    protected $description = 'Send due outbound webhook deliveries (retries with backoff)';

    public function handle(WebhookDeliverer $deliverer): int
    {
        $ids = WebhookDelivery::where('status', WebhookDelivery::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('next_attempt_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        $sent = 0;
        foreach ($ids as $id) {
            $delivery = $deliverer->deliver((int) $id);
            if ($delivery?->status === WebhookDelivery::SUCCESS) {
                $sent++;
            }
        }

        $this->info(sprintf('%d due deliveries attempted, %d delivered.', $ids->count(), $sent));

        return self::SUCCESS;
    }
}
