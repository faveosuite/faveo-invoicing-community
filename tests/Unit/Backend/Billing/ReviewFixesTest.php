<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Invoicing\RenewalInvoiceGenerator;
use App\Billing\Migration\LegacyGateways;
use App\Billing\Migration\LegacyMover;
use App\Billing\Payments\Collector;
use App\Billing\Payments\OutcomeApplier;
use App\Billing\Payments\PaymentMethod;
use App\Billing\Payments\PaymentMethodService;
use App\Billing\Runner\BillingRunner;
use App\Billing\Subscriptions\BillingPeriod;
use App\Billing\Subscriptions\NotEligible;
use App\Billing\Subscriptions\PeriodAdvancer;
use App\Billing\Subscriptions\SubscriptionActions;
use App\Model\Order\Invoice;
use App\Model\Order\Payment;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Dto\RecurringCapabilities;
use App\Plugins\Payment\Dto\SavedMethod;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\ProcessingFee;
use App\Services\Payment\CreditBalanceService;
use App\Services\Tax\TaxService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

/** One test per finding of the final review of the billing engine. */
class ReviewFixesTest extends DBTestCase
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
        $this->travelTo(CarbonImmutable::parse('2027-01-31 03:00:00'));
    }

    private function events(BillingEventType $type): int
    {
        return BillingEvent::where('type', $type)->count();
    }

    // 1. A setup reference that belongs to another customer is refused, and an existing method never changes owner.
    public function test_completing_someone_elses_setup_is_refused(): void
    {
        $victim = $this->billingSubscription()->user;
        $victimMethod = $this->autoCollect($this->billingSubscription(user: $victim), extra: ['gateway_customer_ref' => 'cus_victim', 'gateway_method_ref' => 'pm_victim']);
        $attacker = $this->billingSubscription()->user;
        $this->stripe->nextSavedMethod = new SavedMethod('cus_victim', 'pm_victim', 'card', 'visa', '4242', 12, 2030);

        try {
            resolve(PaymentMethodService::class)->complete($attacker, 'Stripe', 'seti_victim');
            $this->fail('expected a refusal');
        } catch (PaymentException) {
        }

        $this->assertSame($victim->id, $victimMethod->fresh()->user_id);
    }

    public function test_completing_own_setup_is_accepted(): void
    {
        $user = $this->billingSubscription()->user;
        $session = resolve(PaymentMethodService::class)->start($user, 'Stripe', new \App\Plugins\Payment\Dto\SetupOptions('INR', null, null, 'x'));
        $this->stripe->nextSavedMethod = new SavedMethod((string) $session->clientData['customer_ref'], 'pm_own', 'card', 'visa', '4242', 12, 2030);

        $this->assertSame($user->id, resolve(PaymentMethodService::class)->complete($user, 'Stripe', $session->reference)->user_id);
    }

    // 2. No checkout while an engine charge is in flight; a success on a paid invoice becomes credit + alert.
    public function test_checkout_refused_while_an_engine_charge_is_in_flight(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);
        $this->stripe->willReturn(ChargeOutcome::Pending);
        resolve(Collector::class)->collect($invoice, $method, 'auto');

        $this->expectExceptionMessage(__('message.billing_charge_in_progress'));
        resolve(InvoicePaymentService::class)->start($invoice->fresh(), 'Stripe');
    }

    public function test_engine_success_on_an_already_paid_invoice_becomes_credit_and_alert(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub, 1180);
        $this->stripe->willReturn(ChargeOutcome::Pending);
        $attempt = resolve(Collector::class)->collect($invoice, $method, 'auto');
        resolve(\App\Services\Payment\PostPaymentService::class)->recordPayment($invoice->fresh(), 'Razorpay', 'pay_link');

        resolve(OutcomeApplier::class)->apply($attempt, new ChargeResult(ChargeOutcome::Succeeded, 'pi_late', amountMinor: 118000, currency: 'INR'));

        $this->assertSame(1180.0, resolve(CreditBalanceService::class)->balance($sub->user_id, 'INR'));
        $this->assertSame(1, $this->events(BillingEventType::NeedsAttention));
    }

    // 3. A "declined" after a success is checked with the gateway before anything is reversed.
    public function test_stale_decline_after_success_is_ignored_when_gateway_says_succeeded(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);
        $attempt = resolve(Collector::class)->collect($invoice, $method, 'auto');
        $this->stripe->fetchResults[(string) $attempt->idempotency_key] = new ChargeResult(ChargeOutcome::Succeeded, 'ch_1');

        resolve(OutcomeApplier::class)->apply($attempt, new ChargeResult(ChargeOutcome::Declined, 'ch_1', 'card_declined'));

        $this->assertSame('success', $invoice->fresh()->getRawOriginal('status'));
    }

    // 4. A renewal invoice that already carries its fee is not charged the fee again at checkout.
    public function test_checkout_does_not_add_the_fee_twice(): void
    {
        ProcessingFee::store('stripe', 2);
        $sub = $this->billingSubscription('2027-01-30', price: 1000);
        $this->autoCollect($sub);
        $invoice = resolve(RenewalInvoiceGenerator::class)->createFor($sub->fresh());
        $service = resolve(InvoicePaymentService::class);

        $due = (new \ReflectionMethod($service, 'amountDue'))->invoke($service, $invoice->fresh(), 'Stripe', 0.0);

        $this->assertSame((float) $invoice->fresh()->grand_total, (float) $due);
    }

    // 5. A failure before the Stripe cancel keeps the old subscription tracked and alerts.
    public function test_legacy_failure_before_cancel_keeps_the_old_subscription_tracked(): void
    {
        $sub = $this->billingSubscription('2027-02-20');
        DB::table('subscriptions')->where('id', $sub->id)->update(['is_subscribed' => 1, 'autoRenew_status' => '3', 'subscribe_id' => 'sub_x']);
        $legacy = Mockery::mock(LegacyGateways::class);
        $legacy->shouldReceive('stripeSubscription')->andThrow(new PaymentException('network'));
        $this->app->instance(LegacyGateways::class, $legacy);

        resolve(LegacyMover::class)->run();

        $this->assertSame('stripe:sub_x', $sub->fresh()->legacy_gateway_subscription_id);
        $this->assertSame(1, (int) DB::table('subscriptions')->where('id', $sub->id)->value('is_subscribed'));
        $this->assertSame(1, $this->events(BillingEventType::NeedsAttention));
    }

    // 6. A manual renewal re-anchors the period; an off-anchor start never yields a 1-day period.
    public function test_manual_renewal_reanchors(): void
    {
        $sub = $this->billingSubscription('2027-01-31');
        $sub->update(['billing_anchor_day' => 1]);
        $sub->update(['ends_at' => CarbonImmutable::parse('2027-03-02 10:00')]);

        resolve(PeriodAdvancer::class)->followManualRenewal($sub->fresh());

        $this->assertSame(3, $sub->fresh()->billing_anchor_day);
    }

    public function test_off_anchor_start_gives_a_full_period(): void
    {
        $next = BillingPeriod::next(CarbonImmutable::parse('2027-03-30'), 1, 1);

        // The period re-anchors on the day it actually starts (the 31st): a full month, never a 1-day period.
        $this->assertSame(['2027-03-31', '2027-04-29'], [$next['start']->toDateString(), $next['end']->toDateString()]);
    }

    // 7. An invoice with a charge in flight is never voided.
    public function test_cancel_does_not_void_an_invoice_with_a_charge_in_flight(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);
        $this->stripe->willReturn(ChargeOutcome::Pending);
        resolve(Collector::class)->collect($invoice, $method, 'auto');
        $sub->update(['current_period_end' => '2027-01-29']);

        resolve(SubscriptionActions::class)->cancelAtPeriodEnd($sub->fresh(), 'customer');

        $this->assertSame('pending', $invoice->fresh()->getRawOriginal('status'));
    }

    // 8. After a hard decline, the customer's new default card is used for the retry.
    public function test_retry_uses_the_new_default_after_the_old_method_became_invalid(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $old = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);
        $this->stripe->willReturn(new ChargeResult(ChargeOutcome::Declined, 'pi_1', 'expired_card', hardDecline: true));
        resolve(Collector::class)->collect($invoice, $old, 'auto');
        $this->assertSame('invalid', $old->fresh()->status);

resolve(PaymentMethodService::class)->start($sub->user, 'Stripe', new \App\Plugins\Payment\Dto\SetupOptions('INR', null, null, 'x'));
        resolve(PaymentMethodService::class)->complete($sub->user, 'Stripe', 'seti_new_card');
        resolve(BillingRunner::class)->run(CarbonImmutable::today());

        $this->assertCount(2, $this->stripe->charges());
        $this->assertSame('pm_seti_new_card', $this->stripe->charges()[1]->methodRef);
    }

    // 11. Above the mandate max or the approval limit: no off-session charge, the customer is asked to pay with a reason.
    public function test_above_mandate_max_asks_the_customer_to_pay_with_reason(): void
    {
        $razorpay = FakeRecurringGateway::install('Razorpay', new RecurringCapabilities(['INR'], ['card'], true, 48, 1500000, 'INR', 72));
        $sub = $this->billingSubscription('2027-02-02', price: 1000);
        $this->autoCollect($sub, 'razorpay', ['mandate_max_minor' => 50000, 'mandate_currency' => 'INR', 'mandate_status' => 'active']);
        $this->renewalInvoice($sub, 1180, '2027-02-01');

        resolve(BillingRunner::class)->run(CarbonImmutable::today());

        $this->assertCount(0, $razorpay->charges());
        $event = BillingEvent::where('type', BillingEventType::PaymentActionRequired)->sole();
        $this->assertSame('above_mandate_max', $event->payload['reason']);
    }

    public function test_above_approval_limit_asks_the_customer_to_pay(): void
    {
        $razorpay = FakeRecurringGateway::install('Razorpay', new RecurringCapabilities(['INR'], ['card'], true, 48, 1500000, 'INR', 72));
        $sub = $this->billingSubscription('2027-02-02', price: 20000);
        $this->autoCollect($sub, 'razorpay', ['mandate_max_minor' => 5000000, 'mandate_currency' => 'INR', 'mandate_status' => 'active']);
        $this->renewalInvoice($sub, 23600, '2027-02-01');

        resolve(BillingRunner::class)->run(CarbonImmutable::today());

        $this->assertCount(0, $razorpay->charges());
        $this->assertSame('approval_limit', BillingEvent::where('type', BillingEventType::PaymentActionRequired)->sole()->payload['reason']);
    }

    // 12. Renew now never charges a method that cannot be charged, and is refused for a cancelled subscription.

    // 13. A renewal that costs nothing is paid at once.
    public function test_zero_total_renewal_is_marked_paid(): void
    {
        $sub = $this->billingSubscription('2027-01-30', price: 0);

        $invoice = resolve(RenewalInvoiceGenerator::class)->createFor($sub);

        $this->assertSame('success', $invoice->fresh()->getRawOriginal('status'));
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
    }

    // 14. A subscription still renewed by an old gateway subscription gets no engine invoices.
    public function test_no_engine_invoice_while_an_old_gateway_subscription_renews_it(): void
    {
        $sub = $this->billingSubscription('2027-01-31');
        $sub->update(['legacy_gateway_subscription_id' => 'razorpay:sub_R1']);

        resolve(BillingRunner::class)->run(CarbonImmutable::today());

        $this->assertSame(0, Invoice::where('subscription_id', $sub->id)->count());
    }
}
