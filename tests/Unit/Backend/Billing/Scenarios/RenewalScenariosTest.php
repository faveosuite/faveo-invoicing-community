<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Scenarios;

use App\Billing\Events\BillingEvent;
use App\Billing\Listeners\SendBillingEmail;
use App\Billing\Listeners\SyncEntitlement;
use App\Billing\Payments\PaymentMethodService;
use App\Billing\Subscriptions\BillingStatus;
use App\Billing\Subscriptions\SubscriptionActions;
use App\Model\Order\Invoice;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Dto\RecurringCapabilities;
use App\Services\Payment\PostPaymentService;
use App\Services\Payment\ProcessingFee;
use App\Services\Payment\WebhookInbox;
use App\Services\Tax\TaxService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

/** Whole renewal stories, driven by the real commands with time moved forward. */
class RenewalScenariosTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private FakeRecurringGateway $stripe;

    /** @var list<string> templates sent, in order */
    private array $emails = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->app->instance(TaxService::class, Mockery::mock(TaxService::class, ['legacyCondition' => ['name' => 'GST', 'value' => '18%']]));
        ProcessingFee::store('stripe', 0);
        ProcessingFee::store('razorpay', 0);
        $this->stripe = FakeRecurringGateway::install('Stripe');
        $this->app->instance(SyncEntitlement::class, Mockery::spy(SyncEntitlement::class)); // license server sync is covered elsewhere
        $emails = &$this->emails;
        $this->app->instance(SendBillingEmail::class, new class($emails) extends SendBillingEmail
        {
            public function __construct(private array &$emails)
            {
            }

            protected function send(string $template, mixed $to, array $data): void
            {
                $this->emails[] = $template;
            }
        });
        BillingEvent::query()->whereNull('dispatched_at')->update(['dispatched_at' => now()]);
        $this->travelTo(CarbonImmutable::parse('2027-01-20 03:00:00'));
    }

    /** Runs the scheduler's billing commands at $at. */
    private function at(string $at): void
    {
        $this->travelTo(CarbonImmutable::parse($at));
        Artisan::call('billing:reconcile');
        Artisan::call('billing:run');
        Artisan::call('billing:dispatch-events');
    }

    private function sub(string $periodEnd = '2027-01-30'): Subscription
    {
        $sub = $this->billingSubscription($periodEnd, price: 1000);
        $sub->forceFill(['created_at' => '2026-12-01'])->save();

        return $sub;
    }

    private function invoices(Subscription $sub): int
    {
        return Invoice::where('subscription_id', $sub->id)->count();
    }

    public function test_auto_renew_success_monthly_three_cycles_anchor_31(): void
    {
        $sub = $this->sub('2027-01-30');
        $this->autoCollect($sub);

        foreach (['2027-01-24 03:00', '2027-01-31 03:00', '2027-02-28 03:00', '2027-03-31 03:00'] as $day) {
            $this->at($day);
        }

        $this->assertSame('2027-04-29', $sub->fresh()->current_period_end->toDateString());
        $this->assertCount(3, $this->stripe->charges());
        $this->assertSame(3, $this->invoices($sub));
        $this->assertContains('renewal_upcoming', $this->emails);
        $this->assertSame(3, count(array_keys($this->emails, 'subscription_extended')));
    }

    public function test_decline_retry_then_success_before_suspend(): void
    {
        $sub = $this->sub();
        $this->autoCollect($sub);
        $this->stripe->willReturn(new ChargeResult(ChargeOutcome::Declined, 'pi_1', 'insufficient_funds'), new ChargeResult(ChargeOutcome::Succeeded, 'pi_2'));

        $this->at('2027-01-31 03:00');
        $this->at('2027-02-01 04:00');

        $this->assertCount(2, $this->stripe->charges());
        $this->assertSame(BillingStatus::Active, $sub->fresh()->billing_status);
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
        $this->assertContains('renewal_payment_failed', $this->emails);
    }

    public function test_hard_decline_then_customer_adds_card_immediate_retry(): void
    {
        $sub = $this->sub();
        $this->autoCollect($sub);
        $this->stripe->willReturn(new ChargeResult(ChargeOutcome::Declined, 'pi_1', 'expired_card', hardDecline: true));

        $this->at('2027-01-31 03:00');
        $this->assertContains('payment_method_invalid', $this->emails);

resolve(PaymentMethodService::class)->start($sub->user, 'Stripe', new \App\Plugins\Payment\Dto\SetupOptions('INR', null, null, 'x'));
        $new = resolve(PaymentMethodService::class)->complete($sub->user, 'Stripe', 'seti_new');
        resolve(SubscriptionActions::class)->enableAuto($sub->fresh(), $new);
        $this->at('2027-01-31 05:00');

        $this->assertCount(2, $this->stripe->charges());
        $this->assertSame('pm_seti_new', $this->stripe->charges()[1]->methodRef);
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
    }

    public function test_unknown_then_reconcile_success_no_double_charge(): void
    {
        $sub = $this->sub();
        $this->autoCollect($sub);
        $this->stripe->throwOnNextCharge(new \RuntimeException('read timeout'));

        $this->at('2027-01-31 03:00');
        $key = (string) \App\Model\Payment\PaymentAttempt::where('payable_type', Invoice::class)->value('idempotency_key');
        $this->stripe->fetchResults[$key] = new ChargeResult(ChargeOutcome::Succeeded, 'pi_found');
        $this->at('2027-01-31 03:10');
        $this->at('2027-02-02 03:00');

        $this->assertCount(1, $this->stripe->charges());
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
    }

    public function test_requires_action_expires_then_retry(): void
    {
        $sub = $this->sub();
        $this->autoCollect($sub);
        $this->stripe->willReturn(new ChargeResult(ChargeOutcome::RequiresAction, 'pi_3ds'));

        $this->at('2027-01-31 03:00');
        $this->assertContains('renewal_action_required', $this->emails);
        $this->at('2027-01-31 07:00'); // the approval link (3 h) ran out: the next try is scheduled
        $this->at('2027-02-01 08:00'); // the D+1 retry runs

        $this->assertCount(2, $this->stripe->charges());
        $this->assertSame(BillingStatus::Active, $sub->fresh()->billing_status);
    }

    public function test_unpaid_past_due_suspended_cancelled(): void
    {
        $sub = $this->sub();
        $cloud = Mockery::spy(SyncEntitlement::class);
        $this->app->instance(SyncEntitlement::class, $cloud);

        $this->at('2027-02-02 03:00');
        $this->assertSame(BillingStatus::PastDue, $sub->fresh()->billing_status);
        $this->at('2027-02-09 03:00');
        $this->assertSame(BillingStatus::Suspended, $sub->fresh()->billing_status);
        $this->at('2027-02-15 03:00');

        $this->assertSame(BillingStatus::Expired, $sub->fresh()->billing_status);
        $this->assertSame('void', Invoice::where('subscription_id', $sub->id)->sole()->getRawOriginal('status'));
        $this->assertSame(['subscription_past_due', 'subscription_suspended', 'subscription_cancelled'],
            array_values(array_intersect($this->emails, ['subscription_past_due', 'subscription_suspended', 'subscription_cancelled'])));
        $cloud->shouldHaveReceived('handle')->atLeast()->times(2); // suspended + cancelled reach license/cloud sync
    }

    public function test_pay_while_suspended_resumes_and_keeps_period(): void
    {
        $sub = $this->sub();
        $this->at('2027-02-10 03:00');
        $this->assertSame(BillingStatus::Suspended, $sub->fresh()->billing_status);

        resolve(PostPaymentService::class)->handle(Invoice::where('subscription_id', $sub->id)->sole(), 'Razorpay', 'pay_late');
        $this->at('2027-02-10 04:00');

        $this->assertSame(BillingStatus::Active, $sub->fresh()->billing_status);
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
        $this->assertTrue(BillingEvent::where('type', 'subscription.resumed')->where('subject_id', $sub->id)->exists());
    }

    public function test_cancel_at_period_end_and_undo(): void
    {
        $sub = $this->sub();
        $this->autoCollect($sub);
        resolve(SubscriptionActions::class)->cancelAtPeriodEnd($sub, 'customer');
        $this->at('2027-01-30 03:00');
        $this->assertSame(0, $this->invoices($sub));

        resolve(SubscriptionActions::class)->undoCancel($sub->fresh());
        $this->at('2027-01-31 03:00');

        $this->assertCount(1, $this->stripe->charges());
        $this->assertContains('subscription_cancel_scheduled', $this->emails);
        $this->assertContains('subscription_cancel_undone', $this->emails);
    }

    public function test_cancel_takes_effect_after_period_end(): void
    {
        $sub = $this->sub();
        resolve(SubscriptionActions::class)->cancelAtPeriodEnd($sub, 'customer');

        $this->at('2027-01-31 03:00');

        $this->assertSame(BillingStatus::Cancelled, $sub->fresh()->billing_status);
        $this->assertContains('subscription_cancelled', $this->emails);
    }

    public function test_manual_collection_gets_pay_link_and_no_charges(): void
    {
        $sub = $this->sub();

        $this->at('2027-01-30 03:00');

        $this->assertCount(0, $this->stripe->charges());
        $this->assertContains('invoice_created', $this->emails);
    }

    public function test_razorpay_async_pending_then_webhook_captured(): void
    {
        $razorpay = FakeRecurringGateway::install('Razorpay', new RecurringCapabilities(['INR'], ['card'], true, 48, 1500000, 'INR', 72));
        $razorpay->willReturn(new ChargeResult(ChargeOutcome::Pending, 'order_1'));
        $sub = $this->sub();
        $this->autoCollect($sub, 'razorpay', ['mandate_max_minor' => 500000, 'mandate_currency' => 'INR', 'mandate_status' => 'active']);

        $this->at('2027-01-29 03:00'); // 48 h lead: the debit starts two days early
        $this->assertCount(1, $razorpay->charges());
        $this->assertSame('2027-01-30', $sub->fresh()->current_period_end->toDateString());

        $key = $razorpay->charges()[0]->idempotencyKey;
        $razorpay->webhookEvents = [new ChargeResult(ChargeOutcome::Succeeded, 'order_1', raw: ['attempt_key' => $key])];
        $event = \App\Model\Payment\GatewayEvent::create(['gateway' => 'razorpay', 'event_id' => 'evt_'.uniqid(), 'payload' => ['event' => 'payment.captured'], 'received_at' => now()]);
        resolve(WebhookInbox::class)->process($event);

        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
    }

    public function test_credit_covers_renewal_no_charge(): void
    {
        $sub = $this->sub();
        $this->autoCollect($sub);
        \App\Model\Payment\TaxOption::query()->update(['inclusive' => 0]);
        resolve(\App\Services\Payment\CreditBalanceService::class)->grant($sub->user_id, 'INR', 5000, 'manual_grant');

        $this->at('2027-01-30 03:00');
        $this->at('2027-01-31 03:00');

        $this->assertCount(0, $this->stripe->charges());
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
    }
}
