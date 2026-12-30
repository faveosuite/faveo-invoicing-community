<?php

namespace App\Services\Cloud;

use App\Http\Controllers\Tenancy\TenantController;
use App\Model\Common\FaveoCloud;
use App\Model\Mailjob\Condition;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use Exception;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Logger;
use Throwable;

/**
 * The "cloud" cron task: deletes cloud instances expired for longer than its days setting and
 * emails each owner "Order has been deleted". Does nothing while the task is switched off.
 * Queued daily (or as configured) through the DeleteExpiredCloudInstances job.
 */
class ExpiredCloudInstanceCleaner
{
    public function __invoke(): void
    {
        try {
            if (! Condition::isActive('cloud')) {
                return;
            }

            $expired = $this->dueForDeletion();
        } catch (Exception $exception) {
            Logger::exception($exception);

            return;
        }

        foreach ($expired as $subscription) {
            // One broken subscription (e.g. its user was deleted) must not stop the rest.
            try {
                $this->deleteInstance($subscription);
            } catch (Throwable $exception) {
                Logger::exception($exception);
            }
        }
    }

    /**
     * Cloud subscriptions expired longer than the configured days, except paying customers in auto-renewal grace.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Subscription>
     */
    public function dueForDeletion(): \Illuminate\Database\Eloquent\Collection
    {
        $day = Condition::dayCount('cloud');

        // Equivalent to DATE(DATE_ADD(ends_at, INTERVAL $day DAY)) <= $today,
        // rewritten as a sargable range on ends_at itself (verified boundary shift).
        return Subscription::whereNotNull('ends_at')
            ->where('is_deleted', 0)
            ->whereIn('product_id', cloudPopupProducts())
            ->where('ends_at', '<', Date::today()->subDays(((int) $day) - 1))
            // A Terminated order was replaced by a plan change; its tenant lives on under the new order.
            ->whereDoesntHave('order', fn ($q) => $q->where('order_status', 'Terminated'))
            ->outsideAutoRenewalGrace()
            ->get();
    }

    /**
     * Deletes one expired cloud instance and emails its owner.
     */
    private function deleteInstance(Subscription $subscription): void
    {
        $order = Order::find($subscription->order_id);
        if (! $order instanceof Order) {
            return;
        }

        $domain = $order->installedDomains()->first();
        // Last guard before an irreversible delete: an old order's license rows still resolve to
        // the tenant's domain, so only the domain's newest order may delete it.
        if (is_null($domain) || Order::idForDomain($domain) !== $order->id) {
            return;
        }

        $destroy = new TenantController(resolve(Client::class), new FaveoCloud)->destroyTenant(new Request([
            'id' => $domain,
            'orderId' => $subscription->order_id,
            'reason' => __('message.email_cloud_deleted_expired', ['date' => getDateHtml($subscription->ends_at)]),
        ]));
        if ($destroy->status() != 200) {
            return;
        }

        $subscription->is_deleted = 1;
        $subscription->save();
    }
}
