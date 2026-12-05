<?php

namespace Tests\Unit\Backend\Model\Product;

use App\Http\Controllers\Common\CronController;
use App\Model\Mailjob\Condition;
use App\Model\Order\Order;
use App\Model\Product\CloudProducts;
use App\Model\Product\Subscription;
use App\Services\Cloud\ExpiredCloudInstanceCleaner;
use Tests\Concerns\BuildsAutoRenewalOrders;
use Tests\DBTestCase;

/** Review Focus 4: a paying customer whose gateway is still retrying is not treated as expired. */
class SubscriptionGraceTest extends DBTestCase
{
    use BuildsAutoRenewalOrders;

    private function cloudOrder(int $daysPastExpiry, ?string $rowStatus): Order
    {
        $this->offerAutoRenewal();
        $expiry = now()->subDays($daysPastExpiry);
        $order = $this->renewableOrder(expiry: $expiry);
        CloudProducts::create(['cloud_product' => $order->product, 'cloud_free_plan' => \App\Model\Product\Subscription::where('order_id', $order->id)->value('plan_id'), 'cloud_product_key' => 'k'.uniqid()]);
        Condition::where('job', 'cloud')->update(['active' => true, 'days' => '1']);
        if ($rowStatus !== null) {
            $this->autoRenewalRow($order, $rowStatus, extra: ['current_period_end' => $expiry]);
        }

        return $order;
    }

    /** @return array{bool, bool, bool} cloud deletion, post-expiry mail, needs-renewal list */
    private function treatedAsExpired(Order $order, int $daysPastExpiry): array
    {
        return [
            (new ExpiredCloudInstanceCleaner)->dueForDeletion()->contains('order_id', $order->id),
            collect(resolve(CronController::class)->getPostSubscriptions([$daysPastExpiry]))->contains('order_id', $order->id),
            Order::needsRenewal()->pluck('id')->contains($order->id),
        ];
    }

    public function test_past_due_three_days_after_expiry_is_protected_everywhere(): void
    {
        $order = $this->cloudOrder(3, 'past_due');

        $this->assertSame([false, false, false], $this->treatedAsExpired($order, 3));
        $this->assertTrue(Subscription::where('order_id', $order->id)->first()->inAutoRenewalGrace());
    }

    public function test_nine_days_after_expiry_grace_is_over(): void
    {
        $order = $this->cloudOrder(9, 'past_due');

        $this->assertSame([true, true, true], $this->treatedAsExpired($order, 9));
        $this->assertFalse(Subscription::where('order_id', $order->id)->first()->inAutoRenewalGrace());
    }

    public function test_cancelled_row_gives_no_grace(): void
    {
        $order = $this->cloudOrder(3, 'cancelled');

        $this->assertSame([true, true, true], $this->treatedAsExpired($order, 3));
    }

    public function test_expiry_is_updates_then_license_then_support(): void
    {
        $sub = new Subscription(['ends_at' => '2027-01-02 00:00:00', 'support_ends_at' => '2027-01-03 00:00:00']);
        $this->assertSame('2027-01-02', $sub->expiry()?->format('Y-m-d'));
    }
}
