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
        $due = WebhookDelivery::where('status', WebhookDelivery::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('next_attempt_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get(['id', 'endpoint_id', 'attempt']);

        // Once an endpoint fails in this run, its other due deliveries wait for the next run: a
        // receiver that is down costs one timeout per run, not one per queued delivery, and a
        // backlog does not run up the endpoint's failure count in a single pass.
        $failedEndpoints = [];
        $attempted = 0;
        $sent = 0;
        foreach ($due as $row) {
            if (isset($failedEndpoints[$row->endpoint_id])) {
                continue;
            }
            $delivery = $deliverer->deliver((int) $row->id);
            if ($delivery === null || $delivery->attempt <= $row->attempt) {
                continue; // claimed by another worker, or not sent (endpoint disabled)
            }
            $attempted++;
            if ($delivery->status === WebhookDelivery::SUCCESS) {
                $sent++;
            } else {
                $failedEndpoints[$row->endpoint_id] = true;
            }
        }

        $this->info(sprintf('%d due deliveries attempted, %d delivered, %d deferred.', $attempted, $sent, $due->count() - $attempted));

        return self::SUCCESS;
    }
}
