<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Model\Product\Subscription;
use App\Services\Webhooks\HelpdeskWebhooks;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Daily: subscription.expiring when a live subscription is within 30, 7 or 1 days of its end
 * (helpdesk.webhooks.expiring_thresholds), once per threshold and end date, and
 * subscription.expired once its end date has passed. Only the nearest threshold is sent, so
 * turning webhooks on does not replay every earlier reminder.
 */
class HelpdeskSubscriptionExpiryEvents extends Command
{
    protected $signature = 'helpdesk:subscription-expiry-events';

    protected $description = 'Send subscription.expiring and subscription.expired webhooks';

    /** Ended this recently still counts as "just expired". */
    private const EXPIRED_LOOKBACK_DAYS = 3;

    public function handle(HelpdeskWebhooks $webhooks): int
    {
        $thresholds = array_map(intval(...), (array) config('helpdesk.webhooks.expiring_thresholds', [30, 7, 1]));
        sort($thresholds);
        $furthest = (int) max($thresholds ?: [30]);

        $expiring = 0;
        $expired = 0;

        Subscription::query()
            ->whereNotNull('ends_at')
            ->whereBetween('ends_at', [now()->subDays(self::EXPIRED_LOOKBACK_DAYS), now()->addDays($furthest)])
            ->whereHas('order', fn ($q) => $q->where('order_status', '!=', 'Terminated'))
            ->chunkById(500, function ($subscriptions) use ($webhooks, $thresholds, &$expiring, &$expired): void {
                foreach ($subscriptions as $subscription) {
                    $endsAt = Carbon::parse($subscription->ends_at);
                    if ($endsAt->isPast()) {
                        $expired += (int) $webhooks->subscriptionExpired($subscription);

                        continue;
                    }

                    $daysLeft = (int) ceil(now()->diffInHours($endsAt) / 24);
                    foreach ($thresholds as $threshold) {
                        if ($daysLeft <= $threshold) {
                            $expiring += (int) $webhooks->subscriptionExpiring($subscription, $threshold);

                            break;
                        }
                    }
                }
            });

        $this->info(sprintf('%d subscription.expiring and %d subscription.expired events queued.', $expiring, $expired));

        return self::SUCCESS;
    }
}
