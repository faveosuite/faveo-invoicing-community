<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Subscriptions;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Subscriptions\BillingStatus;
use App\Billing\Subscriptions\NotEligible;
use App\Billing\Subscriptions\SubscriptionActions;
use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Services\Payment\ProcessingFee;
use App\Services\Tax\TaxService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

class SubscriptionActionsTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private FakeRecurringGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->app->instance(TaxService::class, Mockery::mock(TaxService::class, ['legacyCondition' => ['name' => 'GST', 'value' => '18%']]));
        ProcessingFee::store('stripe', 0);
        $this->stripe = FakeRecurringGateway::install('Stripe');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00'));
    }

    private function actions(): SubscriptionActions
    {
        return resolve(SubscriptionActions::class);
    }

    private function events(int $subjectId, BillingEventType $type): int
    {
        return BillingEvent::where('type', $type)->where('subject_id', $subjectId)->count();
    }

    public function test_enable_sets_auto_with_method_and_records_event(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $method = $this->autoCollect($sub);
        $sub->update(['collection' => 'manual', 'payment_method_id' => null]);

        $this->actions()->enableAuto($sub->fresh(), $method);

        $this->assertSame('auto', $sub->fresh()->collection);
        $this->assertSame($method->id, $sub->fresh()->payment_method_id);
        $this->assertSame(1, $this->events($sub->id, BillingEventType::AutoCollectEnabled));
    }

    public function test_enable_accepts_a_mandate_the_bank_has_not_confirmed_yet(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $method = $this->autoCollect($sub, extra: ['mandate_status' => 'pending', 'mandate_currency' => 'INR', 'mandate_max_minor' => 10000000]);
        $sub->update(['collection' => 'manual', 'payment_method_id' => null]);

        $this->actions()->enableAuto($sub->fresh(), $method);

        $this->assertSame('auto', $sub->fresh()->collection); // charged only once the bank confirms it (runner checks again)
    }

    public function test_enable_refuses_a_one_time_plan(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $method = $this->autoCollect($sub);
        $sub->update(['collection' => 'manual', 'payment_method_id' => null]);
        $sub->plan->periods()->attach(\App\Model\Payment\Period::create(['name' => 'Lifetime '.uniqid(), 'days' => 365, 'kind' => \App\Model\Payment\Period::ONE_TIME])->id);

        $this->expectException(NotEligible::class);
        $this->actions()->enableAuto($sub->fresh(), $method);
    }

    public function test_enable_refuses_unusable_method(): void
    {
        $sub = $this->billingSubscription('2027-01-30', price: 1000);
        $method = $this->autoCollect($sub, extra: ['mandate_max_minor' => 50000, 'mandate_currency' => 'INR', 'mandate_status' => 'active']);
        $sub->update(['collection' => 'manual']);

        $this->expectException(NotEligible::class);
        $this->actions()->enableAuto($sub->fresh(), $method);
    }

    public function test_enable_refuses_another_customers_method(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $other = $this->autoCollect($this->billingSubscription('2027-01-30'));

        $this->expectException(NotEligible::class);
        $this->actions()->enableAuto($sub, $other);
    }

    public function test_disable_goes_manual_and_records_event(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($sub);

        $this->actions()->disableAuto($sub->fresh(), 'customer');

        $this->assertSame('manual', $sub->fresh()->collection);
        $this->assertSame(1, $this->events($sub->id, BillingEventType::AutoCollectDisabled));
    }

    public function test_cancel_voids_open_next_invoice_and_stops_retries(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $invoice = $this->renewalInvoice($sub);
        $attempt = PaymentAttempt::create(['payable_type' => Invoice::class, 'payable_id' => $invoice->id, 'gateway' => 'stripe', 'amount_minor' => 1,
            'currency' => 'INR', 'status' => PaymentAttempt::FAILED, 'idempotency_key' => (string) Str::uuid(), 'trigger' => 'auto', 'next_retry_at' => now()->addDay()]);

        $this->actions()->cancelAtPeriodEnd($sub, 'too_expensive');

        $sub->refresh();
        $this->assertSame('2027-01-30', $sub->cancel_at->toDateString());
        $this->assertSame('too_expensive', $sub->cancel_reason);
        $this->assertSame('void', $invoice->fresh()->getRawOriginal('status'));
        $this->assertNull($attempt->fresh()->next_retry_at);
        $this->assertSame(1, $this->events($sub->id, BillingEventType::CancelScheduled));
    }

    public function test_undo_before_cancel_date_only(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->actions()->cancelAtPeriodEnd($sub, 'customer');

        $this->actions()->undoCancel($sub->fresh());
        $this->assertNull($sub->fresh()->cancel_at);
        $this->assertSame(1, $this->events($sub->id, BillingEventType::CancelUndone));

        $this->actions()->cancelAtPeriodEnd($sub->fresh(), 'customer');
        $this->travelTo(CarbonImmutable::parse('2027-02-02'));
        $this->expectException(NotEligible::class);
        $this->actions()->undoCancel($sub->fresh());
    }

    public function test_finalise_cancel_marks_cancelled(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->actions()->cancelAtPeriodEnd($sub, 'customer');

        $this->actions()->finaliseCancel($sub->fresh());

        $this->assertSame(BillingStatus::Cancelled, $sub->fresh()->billing_status);
        $this->assertSame(1, $this->events($sub->id, BillingEventType::SubscriptionCancelled));
    }

    public function test_enable_auto_cancels_old_gateway_subscription_first(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $method = $this->autoCollect($sub);
        $sub->update(['collection' => 'manual', 'legacy_gateway_subscription_id' => 'razorpay:sub_R1']);
        $legacy = Mockery::mock(\App\Billing\Migration\LegacyGateways::class);
        $legacy->shouldReceive('cancel')->once()->with('razorpay', 'sub_R1')->andReturn(true);
        $this->app->instance(\App\Billing\Migration\LegacyGateways::class, $legacy);

        $this->actions()->enableAuto($sub->fresh(), $method);

        $this->assertNull($sub->fresh()->legacy_gateway_subscription_id);
        $this->assertSame('auto', $sub->fresh()->collection);
    }

    public function test_enable_auto_refused_while_old_gateway_subscription_cannot_be_cancelled(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $method = $this->autoCollect($sub);
        $sub->update(['collection' => 'manual', 'legacy_gateway_subscription_id' => 'stripe:sub_1']);
        $legacy = Mockery::mock(\App\Billing\Migration\LegacyGateways::class);
        $legacy->shouldReceive('cancel')->andReturn(false);
        $this->app->instance(\App\Billing\Migration\LegacyGateways::class, $legacy);

        try {
            $this->actions()->enableAuto($sub->fresh(), $method);
            $this->fail('expected NotEligible');
        } catch (NotEligible) {
        }

        $this->assertSame('manual', $sub->fresh()->collection);
        $this->assertSame(1, $this->events($sub->id, BillingEventType::NeedsAttention));
    }

    public function test_close_for_order_stops_billing_without_email(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);

        $this->actions()->closeForOrder($sub->order);

        $sub->refresh();
        $this->assertSame('manual', $sub->collection);
        $this->assertSame(BillingStatus::Cancelled, $sub->billing_status);
        $this->assertSame('void', $invoice->fresh()->getRawOriginal('status'));
        $this->assertSame(0, BillingEvent::where('subject_id', $sub->id)->whereIn('type', [BillingEventType::AutoCollectDisabled, BillingEventType::SubscriptionCancelled])->count());
    }

    public function test_disable_gateway_turns_its_auto_renewals_off(): void
    {
        $stripeSub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($stripeSub, 'stripe');
        $razorpaySub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($razorpaySub, 'razorpay');

        $this->assertSame(1, $this->actions()->disableGateway('Stripe'));

        $this->assertSame('manual', $stripeSub->fresh()->collection);
        $this->assertSame('auto', $razorpaySub->fresh()->collection);
        $this->assertSame(1, $this->events($stripeSub->id, BillingEventType::AutoCollectDisabled));
    }
}
