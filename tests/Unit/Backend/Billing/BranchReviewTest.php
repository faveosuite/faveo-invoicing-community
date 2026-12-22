<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing;

use App\Billing\Collections\BillingSettings;
use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\Dispatcher;
use App\Billing\Events\Recorder;
use App\Billing\Listeners\SyncEntitlement;
use App\Billing\Migration\LegacyChargeRecorder;
use App\Billing\Migration\LegacyGateways;
use App\Billing\Payments\AttemptReconciler;
use App\Billing\Payments\Collector;
use App\Billing\Payments\OutcomeApplier;
use App\Billing\Payments\PaymentMethodService;
use App\Billing\Runner\BillingRunner;
use App\Billing\Subscriptions\BillingStatus;
use App\Billing\Subscriptions\PeriodAdvancer;
use App\Billing\Subscriptions\SubscriptionActions;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Payment\PaymentAttempt;
use App\Model\Payment\Plan;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Dto\LegacySubscriptionCharge;
use App\Plugins\Payment\Dto\SetupOptions;
use App\Services\Payment\CreditBalanceService;
use App\Services\Payment\InvoicePaymentService;
use App\Services\SubscriptionRenewalService;
use Illuminate\Support\Facades\Cache;
use Mockery;
use RuntimeException;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

/** One test per billing problem found in the review of the whole branch (December 2026). */
class BranchReviewTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private FakeRecurringGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->stripe = FakeRecurringGateway::install('Stripe');
    }

    /** @return array{0: Subscription, 1: Invoice, 2: PaymentAttempt} a due renewal and its first charge */
    private function charged(ChargeOutcome|ChargeResult $result): array
    {
        $sub = $this->billingSubscription(now()->subDay()->toDateString());
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub, 1180, now()->toDateString());
        $this->stripe->willReturn($result);

        return [$sub, $invoice, resolve(Collector::class)->collect($invoice, $method, 'auto')];
    }

    private function credit(int $userId): float
    {
        return resolve(CreditBalanceService::class)->balance($userId, 'INR');
    }

    private function alerted(int $subjectId, string $reason): bool
    {
        return BillingEvent::where('type', BillingEventType::NeedsAttention)->where('subject_id', $subjectId)->where('payload->reason', $reason)->exists();
    }

    private function succeed(PaymentAttempt $attempt): void
    {
        resolve(OutcomeApplier::class)->apply($attempt, new ChargeResult(ChargeOutcome::Succeeded, 'pi_late', amountMinor: 118000, currency: 'INR'));
    }

    // ── Money that arrives when the invoice can't take it ──

    public function test_a_charge_for_a_deleted_invoice_becomes_credit(): void
    {
        [$sub, $invoice, $attempt] = $this->charged(ChargeOutcome::Pending);
        Invoice::whereKey($invoice->id)->delete();

        $this->succeed($attempt);
        $this->succeed($attempt); // the same webhook again

        $this->assertSame(1180.0, $this->credit($sub->user_id));
        $this->assertTrue($this->alerted($attempt->id, 'charged_after_invoice_deleted'));
    }

    public function test_a_charge_for_a_closed_order_becomes_credit_and_does_not_renew_it(): void
    {
        [$sub, $invoice, $attempt] = $this->charged(ChargeOutcome::Pending);
        $end = $sub->fresh()->current_period_end->toDateString();
        resolve(SubscriptionActions::class)->closeForOrder(Order::findOrFail($sub->order_id));

        $this->succeed($attempt);

        $this->assertSame(1180.0, $this->credit($sub->user_id));
        $this->assertSame([BillingStatus::Cancelled, $end], [$sub->fresh()->billing_status, $sub->fresh()->current_period_end->toDateString()]);
        $this->assertTrue($this->alerted($invoice->id, 'charged_after_order_closed'));
    }

    public function test_only_what_was_owed_is_applied_and_the_rest_becomes_credit(): void
    {
        [$sub, $invoice, $attempt] = $this->charged(ChargeOutcome::Pending);
        $part = Payment::create(['invoice_id' => $invoice->id, 'parent_id' => 0, 'user_id' => $sub->user_id, 'amount' => 180, 'payment_method' => 'Cash',
            'payment_status' => 'success', 'currency' => 'INR', 'created_at' => now()]);
        $part->invoices()->syncWithoutDetaching([$invoice->id => ['amount' => 180]]);
        $owed = $invoice->fresh()->outstanding();
        $this->assertSame(1000.0, $owed);

        $this->succeed($attempt);

        $this->assertSame('success', $invoice->fresh()->getRawOriginal('status'));
        $this->assertSame(180.0, $this->credit($sub->user_id));
    }

    public function test_reversing_a_charge_that_became_credit_takes_the_credit_back(): void
    {
        [$sub, $invoice, $attempt] = $this->charged(ChargeOutcome::Pending);
        $invoice->update(['status' => 'void']);
        $this->succeed($attempt);
        $this->assertSame(1180.0, $this->credit($sub->user_id));
        $reversed = new ChargeResult(ChargeOutcome::Declined, 'pi_late', 'debit_reversed');
        $this->stripe->fetchResults[(string) $attempt->idempotency_key] = $reversed;

        resolve(OutcomeApplier::class)->apply($attempt->fresh(), $reversed);

        $this->assertSame(0.0, $this->credit($sub->user_id));
        $this->assertSame('void', $invoice->fresh()->getRawOriginal('status'));
    }

    // ── A cancelled invoice can't be paid ──

    public function test_a_cancelled_invoice_is_refused_at_checkout_and_with_credit(): void
    {
        $sub = $this->billingSubscription();
        $invoice = $this->renewalInvoice($sub);
        $invoice->update(['status' => 'void']);
        resolve(CreditBalanceService::class)->grant($sub->user_id, 'INR', 5000, 'manual_grant');

        foreach (['start' => ['Stripe'], 'applyCredit' => []] as $method => $args) {
            try {
                resolve(InvoicePaymentService::class)->$method($invoice, ...$args);
                $this->fail("$method took a cancelled invoice");
            } catch (\Exception $e) {
                $this->assertSame(__('message.invoice_was_cancelled'), $e->getMessage());
            }
        }
        $this->assertSame(5000.0, $this->credit($sub->user_id));
    }

    // ── Approval and unanswered charges no longer block the customer ──

    public function test_paying_by_link_stops_the_charge_that_waits_for_approval(): void
    {
        [$sub, $invoice, $attempt] = $this->charged(new ChargeResult(ChargeOutcome::RequiresAction, 'pi_3ds'));
        resolve(CreditBalanceService::class)->grant($sub->user_id, 'INR', 5000, 'manual_grant');
        $this->stripe->canCancel = false;
        try {
            resolve(InvoicePaymentService::class)->applyCredit($invoice);
            $this->fail('The waiting charge could still take the money');
        } catch (\Exception $e) {
            $this->assertSame(__('message.billing_charge_in_progress'), $e->getMessage());
        }
        $this->stripe->canCancel = true;

        resolve(InvoicePaymentService::class)->applyCredit($invoice);

        $this->assertSame(['pi_3ds', 'pi_3ds'], $this->stripe->cancelled);
        $this->assertSame('expired', $attempt->fresh()->outcome);
        $this->assertSame('success', $invoice->fresh()->getRawOriginal('status'));
    }

    public function test_a_charge_the_gateway_never_got_is_tried_again_the_same_day(): void
    {
        [, , $attempt] = $this->charged(new ChargeResult(ChargeOutcome::Unknown, null, reason: 'timeout'));
        $this->assertSame('timeout', $attempt->status_reason);
        $this->stripe->fetchResults[(string) $attempt->idempotency_key] = new ChargeResult(ChargeOutcome::Unknown, null, ChargeResult::NOT_FOUND);

        $this->travel(10)->minutes();
        resolve(AttemptReconciler::class)->run();
        $this->assertSame('unknown', $attempt->fresh()->outcome, 'too early to be sure');

        $this->travel(4)->hours();
        resolve(AttemptReconciler::class)->run();
        $this->assertSame('technical_error', $attempt->fresh()->outcome);
        $this->assertNotNull($attempt->fresh()->next_retry_at);
    }

    public function test_an_admin_can_mark_an_unanswered_charge_as_not_charged(): void
    {
        [, , $attempt] = $this->charged(ChargeOutcome::Unknown);

        $this->artisan('billing:not-charged', ['attempt' => $attempt->id])->expectsConfirmation(
            "Did you check at stripe that nothing was charged for key {$attempt->idempotency_key}? If it was, the customer will be charged twice.", 'yes')->assertSuccessful();
        $this->artisan('billing:not-charged', ['attempt' => $attempt->id])->assertFailed(); // answered already

        $this->assertFalse($attempt->fresh()->blocksNewCharge());
    }

    // ── Retries ──

    public function test_our_own_setup_errors_do_not_use_up_the_customers_tries_and_alert_once(): void
    {
        StatusSetting::query()->update(['billing_max_attempts' => 1]);
        Cache::forget('billing:gateway-alert:stripe:gateway_setup');
        [, $invoice, $attempt] = $this->charged(new ChargeResult(ChargeOutcome::TechnicalError, null, ChargeResult::GATEWAY_SETUP, reason: 'Invalid API Key'));

        $this->assertNotNull($attempt->next_retry_at);
        $this->assertTrue($this->alerted($invoice->id, ChargeResult::GATEWAY_SETUP));
    }

    public function test_a_new_card_replaces_the_one_that_failed(): void
    {
        [$sub] = $this->charged(new ChargeResult(ChargeOutcome::Declined, 'pi_1', 'insufficient_funds'));
        $old = $sub->fresh()->payment_method_id;
        $methods = resolve(PaymentMethodService::class);
        $methods->start($sub->user, 'Stripe', new SetupOptions('INR', null, null, 'x'));

        $new = $methods->complete($sub->user, 'Stripe', 'seti_new');

        $this->assertNotSame($old, $new->id);
        $this->assertSame($new->id, $sub->fresh()->payment_method_id);
    }

    public function test_a_retry_waits_while_an_admin_paused_charging(): void
    {
        [, , $attempt] = $this->charged(new ChargeResult(ChargeOutcome::Declined, 'pi_1', 'insufficient_funds'));
        $attempt->update(['next_retry_at' => now()->subMinute()]);
        StatusSetting::query()->update(['stripe_auto_renewal' => 0]);
        resolve(BillingRunner::class)->run(\Carbon\CarbonImmutable::today());
        $this->assertNotNull($attempt->fresh()->next_retry_at);
        $this->assertCount(1, $this->stripe->charges());

        StatusSetting::query()->update(['stripe_auto_renewal' => 1]);
        resolve(BillingRunner::class)->run(\Carbon\CarbonImmutable::today());
        $this->assertCount(2, $this->stripe->charges());
    }

    public function test_no_retries_can_be_saved(): void
    {
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
        $this->assertSame([1, 3, 5], resolve(BillingSettings::class)->retryDays());

        app(\App\Http\Controllers\Common\RenewalSettingsController::class)->update(new \Illuminate\Http\Request(['billing_retry_days' => null]));

        $this->assertSame([], resolve(BillingSettings::class)->retryDays());
    }

    // ── What renews ──

    public function test_a_deleted_cloud_site_gets_no_renewal_invoice(): void
    {
        $sub = $this->billingSubscription(now()->subDay()->toDateString());
        $sub->update(['is_deleted' => 1]);

        resolve(BillingRunner::class)->run(\Carbon\CarbonImmutable::today());

        $this->assertSame(0, Invoice::where('subscription_id', $sub->id)->count());
    }

    public function test_a_trial_plan_does_not_renew(): void
    {
        $plan = Plan::factory()->create(['days' => 30]);
        $this->assertTrue($plan->renews());

        $plan->is_trial = true;

        $this->assertFalse($plan->renews());
    }

    public function test_an_expired_subscription_that_pays_is_switched_back_on(): void
    {
        foreach (['advance', 'followManualRenewal'] as $way) {
            $sub = $this->billingSubscription(now()->subDays(20)->toDateString());
            $sub->update(['billing_status' => 'expired']);
            $invoice = $this->renewalInvoice($sub);
            $way === 'followManualRenewal' && $sub->update(['ends_at' => now()->addDays(30)]);

            resolve(PeriodAdvancer::class)->$way(...($way === 'advance' ? [$sub, $invoice] : [$sub]));

            $this->assertTrue(BillingEvent::where('type', BillingEventType::SubscriptionResumed)->where('subject_id', $sub->id)->exists(), $way);
        }
    }

    public function test_a_later_end_date_set_by_an_admin_moves_the_billing_period(): void
    {
        $sub = $this->billingSubscription(now()->toDateString());
        $invoice = $this->renewalInvoice($sub);
        $end = now()->addDays(60);

        resolve(SubscriptionRenewalService::class)->setDate($sub, 'license', $end->toDateTimeString());

        $this->assertSame($end->toDateString(), $sub->fresh()->current_period_end->toDateString());
        $this->assertSame('void', $invoice->fresh()->getRawOriginal('status'));
    }

    // ── Old gateway subscriptions ──

    public function test_closing_an_order_cancels_its_old_gateway_subscription(): void
    {
        $sub = $this->billingSubscription();
        $sub->update(['legacy_gateway_subscription_id' => 'razorpay:sub_old']);
        $legacy = Mockery::mock(LegacyGateways::class);
        $legacy->shouldReceive('cancel')->once()->with('razorpay', 'sub_old')->andReturn(true);
        $this->app->instance(LegacyGateways::class, $legacy);

        resolve(SubscriptionActions::class)->closeForOrder(Order::findOrFail($sub->order_id));

        $this->assertNull($sub->fresh()->legacy_gateway_subscription_id);
    }

    public function test_an_order_still_closes_when_the_gateway_refuses_and_an_admin_is_told(): void
    {
        $sub = $this->billingSubscription();
        $sub->update(['legacy_gateway_subscription_id' => 'razorpay:sub_old']);
        $legacy = Mockery::mock(LegacyGateways::class);
        $legacy->shouldReceive('cancel')->andThrow(new RuntimeException('no keys'));
        $this->app->instance(LegacyGateways::class, $legacy);

        resolve(SubscriptionActions::class)->closeForOrder(Order::findOrFail($sub->order_id));

        $this->assertSame(BillingStatus::Cancelled, $sub->fresh()->billing_status);
        $this->assertTrue($this->alerted($sub->id, 'legacy_cancel_failed'));
    }

    public function test_a_charge_from_an_unknown_old_subscription_alerts_an_admin_once_a_day(): void
    {
        $id = 'sub_'.uniqid();
        $charge = new LegacySubscriptionCharge($id, 'in_1', 99900, 'INR');

        $this->assertFalse(resolve(LegacyChargeRecorder::class)->record('stripe', $charge));

        $this->assertTrue(Cache::has("billing:unknown-legacy:stripe:{$id}"));
    }

    // ── Events ──

    public function test_a_failing_event_is_spread_over_days_then_an_admin_is_told_and_it_can_be_resent(): void
    {
        BillingEvent::query()->whereNull('dispatched_at')->update(['dispatched_at' => now()]);
        $sub = $this->billingSubscription();
        $dispatcher = new Dispatcher([BillingEventType::SubscriptionRenewed->value => [AlwaysFails::class]]);
        $event = resolve(Recorder::class)->record(BillingEventType::SubscriptionRenewed, $sub);

        $dispatcher->run();
        $dispatcher->run(); // a minute has not passed: not tried
        $this->assertSame(1, $event->fresh()->attempts);
        for ($i = 0; $i < 20; $i++) {
            $this->travel(12)->hours();
            $dispatcher->run();
        }

        $this->assertSame(Dispatcher::MAX_ATTEMPTS, $event->fresh()->attempts);
        $this->assertTrue($this->alerted($sub->id, 'billing_event_failed'));
        $this->assertSame(1, $dispatcher->retryFailed());
        $this->assertSame(0, $event->fresh()->attempts);
    }

    public function test_a_failed_license_update_is_not_swallowed_and_the_next_try_does_it_all(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        Order::findOrFail($sub->order_id)->forceFill(['serial_key' => 'REVIEWTEST000005'])->save();
        $licenses = Mockery::mock(\App\License\Services\LicenseService::class);
        $licenses->shouldReceive('findByCode')->andReturn(null)->once();
        $licenses->shouldReceive('findByCode')->andThrow(new RuntimeException('license database down'));
        $this->app->instance(\App\License\Services\LicenseService::class, $licenses);
        $event = resolve(Recorder::class)->record(BillingEventType::SubscriptionRenewed, $sub, ['period_end' => '2027-03-01']);

        try {
            resolve(SyncEntitlement::class)->handle($event);
            $this->fail('The failure was swallowed');
        } catch (RuntimeException $e) {
            $this->assertSame('license database down', $e->getMessage());
        }

        $this->assertSame('2027-01-30', $sub->fresh()->ends_at->toDateString());
    }
}

class AlwaysFails
{
    public function handle(BillingEvent $event): void
    {
        throw new RuntimeException('down');
    }
}
