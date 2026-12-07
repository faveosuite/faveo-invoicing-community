<?php

namespace App\Services\Cloud;

use App\Http\Controllers\Tenancy\TenantController;
use App\Model\Common\FaveoCloud;
use App\Model\Mailjob\Condition;
use App\Model\Order\Order;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\Notifier;
use App\User;
use Exception;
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

        $destroy = resolve(TenantController::class)->destroyTenant(new Request(['id' => $domain, 'orderId' => $subscription->order_id]));
        if ($destroy->status() != 200) {
            return;
        }

        $subscription->is_deleted = 1;
        $subscription->save();

        $user = User::find($subscription->user_id);
        if ($user instanceof User) {
            Notifier::send('cloud_deleted', $user, [
                'product' => (string) Product::where('id', $subscription->product_id)->value('name'),
                'number' => $order->number,
                'expiry' => date('j M Y', (int) strtotime((string) $subscription->update_ends_at)),
            ]);
        }
    }
}
