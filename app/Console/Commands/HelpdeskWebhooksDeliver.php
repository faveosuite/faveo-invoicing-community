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

    /** @var array<int|string, true> endpoints that failed in this run */
    private array $failedEndpoints = [];

    /** @var list<int> delivery ids already looked at in this run */
    private array $seen = [];

    private int $attempted = 0;

    private int $sent = 0;

    public function handle(WebhookDeliverer $deliverer): int
    {
        $limit = max(1, (int) $this->option('limit'));

        // Once an endpoint fails in this run, its other due deliveries wait for the next run: a
        // receiver that is down costs one timeout per run, not one per queued delivery, and a
        // backlog does not run up the endpoint's failure count in a single pass. Its rows are
        // then left out of the query, so a dead endpoint's backlog never fills the batch and
        // holds back deliveries to the endpoints that are up.
        $this->failedEndpoints = [];
        $this->seen = [];
        $this->attempted = 0;
        $this->sent = 0;
        do {
            $batch = $this->nextBatch($limit - $this->attempted);
            foreach ($batch as $row) {
                $this->deliverRow($deliverer, $row);
            }
        } while ($batch->isNotEmpty() && $this->attempted < $limit);

        $deferred = $this->failedEndpoints === [] ? 0 : $this->due()->whereIn('endpoint_id', array_keys($this->failedEndpoints))->count();
        $this->info(sprintf('%d due deliveries attempted, %d delivered, %d deferred.', $this->attempted, $this->sent, $deferred));

        return self::SUCCESS;
    }

    /**
     * Due deliveries not yet looked at in this run, leaving out endpoints that already failed.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, WebhookDelivery>
     */
    private function nextBatch(int $size)
    {
        return $this->due()
            ->when($this->failedEndpoints !== [], fn (Builder $q) => $q->whereNotIn('endpoint_id', array_keys($this->failedEndpoints)))
            ->when($this->seen !== [], fn (Builder $q) => $q->whereNotIn('id', $this->seen))
            ->orderBy('next_attempt_at')->orderBy('id')
            ->limit($size)
            ->get(['id', 'endpoint_id', 'attempt']);
    }

    private function deliverRow(WebhookDeliverer $deliverer, WebhookDelivery $row): void
    {
        $this->seen[] = (int) $row->id;
        if (isset($this->failedEndpoints[$row->endpoint_id])) {
            return;
        }
        $delivery = $deliverer->deliver((int) $row->id);
        if ($delivery === null || $delivery->attempt <= $row->attempt) {
            return; // claimed by another worker, or not sent (endpoint disabled)
        }
        $this->attempted++;
        if ($delivery->status === WebhookDelivery::SUCCESS) {
            $this->sent++;
        } else {
            $this->failedEndpoints[$row->endpoint_id] = true;
        }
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
