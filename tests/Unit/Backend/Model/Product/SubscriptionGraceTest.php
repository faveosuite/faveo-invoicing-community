<?php

namespace Tests\Unit\Backend\Model\Product;

use App\Model\Mailjob\Condition;
use App\Model\Order\Order;
use App\Model\Product\CloudProducts;
use App\Model\Product\Subscription;
use App\Services\Cloud\ExpiredCloudInstanceCleaner;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

/** A customer whose renewal is past due (billing still collecting) is not treated as expired; suspended or ended ones are. */
class SubscriptionGraceTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private function cloudSubscription(int $daysPastExpiry, string $billingStatus): Subscription
    {
        $this->billingSetup();
        $sub = $this->billingSubscription(now()->subDays($daysPastExpiry)->toDateString());
        $sub->update(['billing_status' => $billingStatus]);
        CloudProducts::create(['cloud_product' => $sub->product_id, 'cloud_product_key' => 'k'.uniqid()]);
        Condition::where('job', 'cloud')->update(['active' => true, 'days' => '1']);

        return $sub->fresh();
    }

    /** @return array{bool, bool} cloud deletion, needs-renewal list */
    private function treatedAsExpired(Subscription $sub): array
    {
        return [
            (new ExpiredCloudInstanceCleaner)->dueForDeletion()->contains('order_id', $sub->order_id),
            Order::needsRenewal()->pluck('id')->contains($sub->order_id),
        ];
    }

    public function test_past_due_is_protected_everywhere(): void
    {
        $sub = $this->cloudSubscription(3, 'past_due');

        $this->assertSame([false, false], $this->treatedAsExpired($sub));
        $this->assertTrue($sub->inAutoRenewalGrace());
    }

    public function test_suspended_is_no_longer_in_grace(): void
    {
        $sub = $this->cloudSubscription(9, 'suspended');

        $this->assertSame([true, true], $this->treatedAsExpired($sub));
        $this->assertFalse($sub->inAutoRenewalGrace());
    }

    public function test_ended_subscription_gives_no_grace(): void
    {
        $sub = $this->cloudSubscription(3, 'expired');

        $this->assertSame([true, true], $this->treatedAsExpired($sub));
    }

    public function test_expiry_is_updates_then_license_then_support(): void
    {
        $sub = new Subscription(['ends_at' => '2027-01-02 00:00:00', 'support_ends_at' => '2027-01-03 00:00:00']);
        $this->assertSame('2027-01-02', $sub->expiry()?->format('Y-m-d'));
    }
}
