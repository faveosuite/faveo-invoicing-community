<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Migration;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Migration\LegacyGateways;
use App\Billing\Migration\LegacyMover;
use App\Billing\Payments\PaymentMethod;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\SavedMethod;
use App\Plugins\Payment\Exceptions\PaymentException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\Concerns\HasLegacyAutoRenewalColumns;
use Tests\DBTestCase;

class LegacyMoverTest extends DBTestCase
{
    use BuildsBillingSubscriptions;
    use HasLegacyAutoRenewalColumns;

    private LegacyGateways&MockInterface $legacy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->legacy = Mockery::mock(LegacyGateways::class);
        $this->app->instance(LegacyGateways::class, $this->legacy);
        $this->travelTo(CarbonImmutable::parse('2027-01-10'));
    }

    /** A subscription the old engine renews: $column = code, subscribe_id = gateway subscription. */
    private function legacySub(string $column, string $code, ?string $gatewaySub): Subscription
    {
        $sub = $this->billingSubscription('2027-01-30');
        DB::table('subscriptions')->where('id', $sub->id)->update(['is_subscribed' => 1, $column => $code, 'subscribe_id' => $gatewaySub]);

        return $sub->fresh();
    }

    private function card(string $country = 'US'): SavedMethod
    {
        return new SavedMethod('cus_1', 'pm_1', 'card', 'visa', '4242', 12, 2030, offSessionCapable: $country !== 'IN');
    }

    private function disabledReason(Subscription $sub): ?string
    {
        return BillingEvent::where('type', BillingEventType::AutoCollectDisabled)->where('subject_id', $sub->id)->first()?->payload['reason'];
    }

    public function test_stripe_moved_with_method_and_period_and_cancelled_at_gateway(): void
    {
        $sub = $this->legacySub('autoRenew_status', '3', 'sub_1');
        $this->legacy->shouldReceive('stripeSubscription')->with('sub_1')->andReturn(['status' => 'active', 'customer' => 'cus_1', 'payment_method' => 'pm_1',
            'period_end' => CarbonImmutable::parse('2027-02-14 10:00')->getTimestamp()]);
        $this->legacy->shouldReceive('stripeMethod')->with('cus_1', 'pm_1')->andReturn($this->card());
        $this->legacy->shouldReceive('cancel')->once()->with('stripe', 'sub_1')->andReturn(true);

        $report = resolve(LegacyMover::class)->run();

        $sub->refresh();
        $this->assertSame('auto', $sub->collection);
        $this->assertSame(PaymentMethod::where('gateway_method_ref', 'pm_1')->value('id'), $sub->payment_method_id);
        $this->assertSame('2027-02-13', $sub->current_period_end->toDateString()); // Stripe renews on the 14th: paid through the 13th
        $this->assertSame(14, $sub->billing_anchor_day);
        $this->assertNull($sub->legacy_gateway_subscription_id);
        $this->assertSame('moved', $report[0]['result']);
    }

    public function test_stripe_cancel_failure_leaves_order_manual_and_alerts(): void
    {
        $sub = $this->legacySub('autoRenew_status', '3', 'sub_1');
        $this->legacy->shouldReceive('stripeSubscription')->andReturn(['status' => 'active', 'customer' => 'cus_1', 'payment_method' => 'pm_1', 'period_end' => null]);
        $this->legacy->shouldReceive('stripeMethod')->andReturn($this->card());
        $this->legacy->shouldReceive('cancel')->andReturn(false);

        $report = resolve(LegacyMover::class)->run();

        $sub->refresh();
        $this->assertSame('manual', $sub->collection);
        $this->assertSame('stripe:sub_1', $sub->legacy_gateway_subscription_id);
        $this->assertTrue(BillingEvent::where('type', BillingEventType::NeedsAttention)->where('subject_id', $sub->id)->exists());
        $this->assertSame('left_on_gateway', $report[0]['result']);
    }

    public function test_indian_card_moved_as_manual(): void
    {
        $sub = $this->legacySub('autoRenew_status', '3', 'sub_1');
        $this->legacy->shouldReceive('stripeSubscription')->andReturn(['status' => 'active', 'customer' => 'cus_1', 'payment_method' => 'pm_1', 'period_end' => null]);
        $this->legacy->shouldReceive('stripeMethod')->andReturn($this->card('IN'));
        $this->legacy->shouldReceive('cancel')->andReturn(true);

        resolve(LegacyMover::class)->run();

        $this->assertSame('manual', $sub->fresh()->collection);
        $this->assertSame('indian_card', $this->disabledReason($sub));
    }

    public function test_razorpay_set_manual_with_reapprove_event(): void
    {
        $sub = $this->legacySub('rzp_subscription', '3', 'sub_R1');
        $this->legacy->shouldNotReceive('cancel');

        resolve(LegacyMover::class)->run();

        $sub->refresh();
        $this->assertSame('manual', $sub->collection);
        $this->assertSame('razorpay:sub_R1', $sub->legacy_gateway_subscription_id);
        $this->assertSame('reapprove_mandate', $this->disabledReason($sub));
    }

    public function test_saved_card_without_gateway_subscription_is_imported_from_its_payment(): void
    {
        $sub = $this->legacySub('autoRenew_status', '1', null);
        DB::table('auto_renewals')->insert(['user_id' => $sub->user_id, 'order_id' => $sub->order_id, 'customer_id' => 'cus_1', 'payment_method' => 'stripe',
            'payment_intent_id' => 'pi_old', 'created_at' => now(), 'updated_at' => now()]);
        $this->legacy->shouldReceive('stripeIntentMethod')->with('pi_old')->andReturn($this->card());

        resolve(LegacyMover::class)->run();

        $this->assertSame('auto', $sub->fresh()->collection);
    }

    /** Failing before the old subscription is cancelled keeps it tracked, so it can be moved again. */
    public function test_failure_before_cancel_keeps_the_old_subscription_tracked(): void
    {
        $sub = $this->legacySub('autoRenew_status', '3', 'sub_x');
        $this->legacy->shouldReceive('stripeSubscription')->andThrow(new PaymentException('network'));

        resolve(LegacyMover::class)->run();

        $this->assertSame('stripe:sub_x', $sub->fresh()->legacy_gateway_subscription_id);
        $this->assertSame(1, (int) DB::table('subscriptions')->where('id', $sub->id)->value('is_subscribed'));
        $this->assertSame(1, BillingEvent::where('type', BillingEventType::NeedsAttention)->where('subject_id', $sub->id)->count());
    }

    public function test_rerun_skips_moved(): void
    {
        $this->legacySub('rzp_subscription', '3', 'sub_R1');

        resolve(LegacyMover::class)->run();
        $second = resolve(LegacyMover::class)->run();

        $this->assertSame([], $second);
    }
}
