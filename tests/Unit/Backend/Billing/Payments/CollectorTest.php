<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Payments;

use App\Billing\Payments\Collector;
use App\Billing\Payments\NothingToCollect;
use App\Model\Order\Payment;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeRequest;
use RuntimeException;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

class CollectorTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private FakeRecurringGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->stripe = FakeRecurringGateway::install('Stripe');
    }

    public function test_collect_writes_attempt_before_gateway_call(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub, 1180);
        $seen = null;
        $this->stripe->beforeCharge = function (ChargeRequest $r) use (&$seen): void {
            $seen = PaymentAttempt::where('idempotency_key', $r->idempotencyKey)->first();
        };

        $attempt = resolve(Collector::class)->collect($invoice, $method, 'auto');

        $this->assertNotNull($seen, 'attempt row must exist when the gateway is called');
        $this->assertSame($attempt->id, $seen->id);
        $request = $this->stripe->charges()[0];
        $this->assertSame(118000, $request->amountMinor);
        $this->assertSame('INR', $request->currency);
        $this->assertSame($method->gateway_method_ref, $request->methodRef);
        $this->assertSame($method->gateway_customer_ref, $request->customerRef);
        $this->assertSame($attempt->idempotency_key, $request->metadata['attempt_key']);
        $this->assertSame('auto', $attempt->trigger);
        $this->assertSame(1, $attempt->attempt_no);
    }

    public function test_collect_sends_the_methods_mandate(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $method->update(['mandate_ref' => 'mandate_in_1', 'mandate_status' => 'active']);

        resolve(Collector::class)->collect($this->renewalInvoice($sub, 1180), $method->fresh(), 'auto');

        $this->assertSame('mandate_in_1', $this->stripe->charges()[0]->mandateRef);
    }

    public function test_gateway_that_cannot_be_loaded_is_a_technical_error_and_alerts(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $method->update(['gateway' => 'nosuchgateway']);

        $attempt = resolve(Collector::class)->collect($this->renewalInvoice($sub, 1180), $method->fresh(), 'auto');

        $this->assertSame([ChargeOutcome::TechnicalError->value, PaymentAttempt::FAILED], [$attempt->outcome, $attempt->status]);
        $this->assertNotNull($attempt->next_retry_at);
        $this->assertTrue(\App\Billing\Events\BillingEvent::where('type', \App\Billing\Events\BillingEventType::NeedsAttention)->where('subject_id', $attempt->payable_id)->exists());
    }

    public function test_second_collect_sees_inflight_attempt(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);
        $this->stripe->willReturn(ChargeOutcome::Pending);

        $first = resolve(Collector::class)->collect($invoice, $method, 'auto');
        $second = resolve(Collector::class)->collect($invoice, $method, 'customer');

        $this->assertSame($first->id, $second->id);
        $this->assertCount(1, $this->stripe->charges());
    }

    public function test_exception_after_send_marks_unknown_and_blocks_next_collect(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);
        $this->stripe->throwOnNextCharge(new RuntimeException('connection reset'));

        $attempt = resolve(Collector::class)->collect($invoice, $method, 'auto');
        $again = resolve(Collector::class)->collect($invoice, $method, 'retry');

        $this->assertSame('unknown', $attempt->fresh()->outcome);
        $this->assertSame($attempt->id, $again->id);
        $this->assertCount(1, $this->stripe->charges());
    }

    public function test_paid_invoice_throws_nothing_to_collect(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);
        $invoice->update(['status' => 'success', 'grand_total' => 0]);

        $this->expectException(NothingToCollect::class);
        resolve(Collector::class)->collect($invoice, $method, 'auto');
    }

    public function test_void_invoice_throws_nothing_to_collect(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);
        $invoice->update(['status' => 'void']);

        $this->expectException(NothingToCollect::class);
        resolve(Collector::class)->collect($invoice, $method, 'auto');
    }

    public function test_amount_is_fresh_outstanding_after_partial_payment(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub, 1180);
        $payment = Payment::create(['invoice_id' => 0, 'parent_id' => 0, 'user_id' => $sub->user_id, 'amount' => 180, 'payment_method' => 'credit',
            'payment_status' => 'success', 'currency' => 'INR']);
        $payment->invoices()->attach($invoice->id, ['amount' => 180]);

        resolve(Collector::class)->collect($invoice, $method, 'auto');

        $this->assertSame(100000, $this->stripe->charges()[0]->amountMinor);
    }

    public function test_engine_attempts_are_not_left_for_the_checkout_reconciler(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $this->stripe->willReturn(ChargeOutcome::Pending);

        $attempt = resolve(Collector::class)->collect($this->renewalInvoice($sub), $method, 'auto');

        $this->assertNotSame(PaymentAttempt::STARTED, $attempt->fresh()->status);
    }

    public function test_pay_now_uses_the_default_method(): void
    {
        $sub = $this->billingSubscription();
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);

        $attempt = resolve(Collector::class)->payNow($invoice);

        $this->assertSame($method->id, $attempt->payment_method_id);
        $this->assertSame('customer', $attempt->trigger);
    }
}
