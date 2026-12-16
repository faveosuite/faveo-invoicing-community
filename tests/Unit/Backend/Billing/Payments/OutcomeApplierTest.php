<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Payments;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Payments\Collector;
use App\Billing\Payments\OutcomeApplier;
use App\Model\Order\Invoice;
use App\Model\Order\Payment;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Dto\RecurringCapabilities;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

class OutcomeApplierTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private FakeRecurringGateway $stripe;

    private Subscription $sub;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->stripe = FakeRecurringGateway::install('Stripe', new RecurringCapabilities(['INR'], ['card'], false, 0, null, null, 3));
        $this->sub = $this->billingSubscription(now()->subDay()->toDateString());
        $this->autoCollect($this->sub);
        $this->invoice = $this->renewalInvoice($this->sub, 1180, now()->toDateString());
    }

    private function collect(ChargeOutcome|ChargeResult $result): \App\Model\Payment\PaymentAttempt
    {
        $this->stripe->willReturn($result);

        return resolve(Collector::class)->collect($this->invoice, $this->sub->fresh()->paymentMethod(), 'auto');
    }

    private function events(BillingEventType $type): int
    {
        return BillingEvent::where('type', $type)->where('subject_id', $this->invoice->id)->count();
    }

    public function test_success_records_payment_marks_invoice_paid_advances_and_records_event(): void
    {
        $attempt = $this->collect(new ChargeResult(ChargeOutcome::Succeeded, 'pi_ok', amountMinor: 118000, currency: 'INR'));

        $this->assertSame('succeeded', $attempt->outcome);
        $this->assertNotNull($attempt->resolved_at);
        $this->assertSame('success', $this->invoice->fresh()->getRawOriginal('status'));
        $this->assertSame(1, Payment::where('gateway_reference', 'pi_ok')->count());
        $this->assertSame(1, $this->events(BillingEventType::PaymentSucceeded));
        $this->assertSame($this->invoice->fresh()->period_end->toDateString(), $this->sub->fresh()->current_period_end->toDateString());
    }

    public function test_duplicate_success_webhook_is_ignored(): void
    {
        $attempt = $this->collect(new ChargeResult(ChargeOutcome::Succeeded, 'pi_ok'));

        resolve(OutcomeApplier::class)->applyByKey((string) $attempt->idempotency_key, new ChargeResult(ChargeOutcome::Succeeded, 'pi_ok'));

        $this->assertSame(1, Payment::where('gateway_reference', 'pi_ok')->count());
        $this->assertSame(1, $this->events(BillingEventType::PaymentSucceeded));
    }

    public function test_late_pending_after_succeeded_is_ignored(): void
    {
        $attempt = $this->collect(new ChargeResult(ChargeOutcome::Succeeded, 'pi_ok'));

        resolve(OutcomeApplier::class)->apply($attempt, new ChargeResult(ChargeOutcome::Pending, 'pi_ok'));

        $this->assertSame('succeeded', $attempt->fresh()->outcome);
    }

    public function test_reversal_reopens_invoice(): void
    {
        $attempt = $this->collect(new ChargeResult(ChargeOutcome::Succeeded, 'pi_ok'));
        $this->stripe->fetchResults[(string) $attempt->idempotency_key] = new ChargeResult(ChargeOutcome::Declined, 'pi_ok', 'debit_reversed'); // the gateway confirms it

        resolve(OutcomeApplier::class)->apply($attempt, new ChargeResult(ChargeOutcome::Declined, 'pi_ok', 'debit_reversed'));

        $this->assertSame('pending', $this->invoice->fresh()->getRawOriginal('status'));
        $this->assertGreaterThan(0, $this->invoice->fresh()->outstanding());
        $failed = BillingEvent::where('type', BillingEventType::PaymentFailed)->where('subject_id', $this->invoice->id)->sole();
        $this->assertSame('reversed', $failed->payload['reason']);
    }

    public function test_pending_then_webhook_success_by_key(): void
    {
        $attempt = $this->collect(ChargeOutcome::Pending);
        $this->assertSame('pending', $this->invoice->fresh()->getRawOriginal('status'));

        resolve(OutcomeApplier::class)->applyByKey((string) $attempt->idempotency_key, new ChargeResult(ChargeOutcome::Succeeded, 'order_1'));

        $this->assertSame('success', $this->invoice->fresh()->getRawOriginal('status'));
    }

    public function test_hard_decline_invalidates_method_and_records_failure(): void
    {
        $method = $this->sub->fresh()->paymentMethod();

        $attempt = $this->collect(new ChargeResult(ChargeOutcome::Declined, 'pi_x', 'expired_card', hardDecline: true));

        $this->assertSame('invalid', $method->fresh()->status);
        $this->assertNull($attempt->next_retry_at);
        $this->assertSame(1, $this->events(BillingEventType::PaymentFailed));
    }

    public function test_soft_decline_schedules_retry(): void
    {
        $attempt = $this->collect(new ChargeResult(ChargeOutcome::Declined, 'pi_x', 'insufficient_funds'));

        $this->assertNotNull($attempt->next_retry_at);
        $this->assertSame('active', $this->sub->fresh()->paymentMethod()->status);
        $failed = BillingEvent::where('type', BillingEventType::PaymentFailed)->where('subject_id', $this->invoice->id)->sole();
        $this->assertSame($attempt->next_retry_at->toDateTimeString(), $failed->payload['next_retry_at']);
    }

    public function test_requires_action_sets_expiry_from_capabilities(): void
    {
        $attempt = $this->collect(new ChargeResult(ChargeOutcome::RequiresAction, 'pi_3ds', raw: ['client_secret' => 'pi_3ds_secret']));

        $this->assertSame(now()->addHours(3)->toDateTimeString(), $attempt->action_expires_at->toDateTimeString());
        $this->assertSame(1, $this->events(BillingEventType::PaymentActionRequired));
    }

    public function test_technical_error_retries_soon_without_customer_event(): void
    {
        $attempt = $this->collect(new ChargeResult(ChargeOutcome::TechnicalError, null));

        $this->assertSame(now()->addMinutes(5)->toDateTimeString(), $attempt->next_retry_at->toDateTimeString());
        $this->assertSame(0, $this->events(BillingEventType::PaymentFailed));
    }

    public function test_amount_mismatch_flags_attention(): void
    {
        $this->collect(new ChargeResult(ChargeOutcome::Succeeded, 'pi_ok', amountMinor: 100, currency: 'INR'));

        $this->assertTrue(BillingEvent::where('type', BillingEventType::NeedsAttention)->where('subject_id', $this->invoice->id)->exists());
    }
}
