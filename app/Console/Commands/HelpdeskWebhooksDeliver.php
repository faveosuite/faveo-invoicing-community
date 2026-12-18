<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Model\Webhook\WebhookDelivery;
use App\Services\Webhooks\WebhookDeliverer;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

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
        $limit = max(1, (int) $this->option('limit'));

        // Once an endpoint fails in this run, its other due deliveries wait for the next run: a
        // receiver that is down costs one timeout per run, not one per queued delivery, and a
        // backlog does not run up the endpoint's failure count in a single pass. Its rows are
        // then left out of the query, so a dead endpoint's backlog never fills the batch and
        // holds back deliveries to the endpoints that are up.
        $failedEndpoints = [];
        $seen = [];
        $attempted = 0;
        $sent = 0;
        do {
            $batch = $this->due()
                ->when($failedEndpoints !== [], fn (Builder $q) => $q->whereNotIn('endpoint_id', array_keys($failedEndpoints)))
                ->when($seen !== [], fn (Builder $q) => $q->whereNotIn('id', $seen))
                ->orderBy('next_attempt_at')->orderBy('id')
                ->limit($limit - $attempted)
                ->get(['id', 'endpoint_id', 'attempt']);

            foreach ($batch as $row) {
                $seen[] = (int) $row->id;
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
        } while ($batch->isNotEmpty() && $attempted < $limit);

        $deferred = $failedEndpoints === [] ? 0 : $this->due()->whereIn('endpoint_id', array_keys($failedEndpoints))->count();
        $this->info(sprintf('%d due deliveries attempted, %d delivered, %d deferred.', $attempted, $sent, $deferred));

        return self::SUCCESS;
    }

    /**
     * @return Builder<WebhookDelivery>
     */
    private function due(): Builder
    {
        return WebhookDelivery::where('status', WebhookDelivery::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
    }
}
