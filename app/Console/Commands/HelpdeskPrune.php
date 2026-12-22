<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Model\Helpdesk\IdempotencyKey;
use App\Model\Webhook\WebhookDelivery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daily housekeeping for the Helpdesk integration: webhook deliveries older than
 * helpdesk.webhooks.retention_days, idempotency keys past helpdesk.idempotency_ttl_hours and
 * once-only event markers older than a year.
 */
class HelpdeskPrune extends Command
{
    protected $signature = 'helpdesk:prune';

    protected $description = 'Delete old webhook deliveries, idempotency keys and event markers';

    public function handle(): int
    {
        $deliveries = WebhookDelivery::where('created_at', '<', now()->subDays((int) config('helpdesk.webhooks.retention_days', 30)))
            ->where('status', '!=', WebhookDelivery::PENDING)
            ->delete();
        $keys = IdempotencyKey::where('created_at', '<', now()->subHours((int) config('helpdesk.idempotency_ttl_hours', 24)))->delete();
        $markers = DB::table('webhook_event_markers')->where('created_at', '<', now()->subYear())->delete();

        $this->info(sprintf('Deleted %d deliveries, %d idempotency keys, %d event markers.', $deliveries, $keys, $markers));

        return self::SUCCESS;
    }
}
