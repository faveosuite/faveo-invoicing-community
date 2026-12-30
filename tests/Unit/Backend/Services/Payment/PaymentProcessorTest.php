<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Services\Payment;

use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Model\Order\Invoice;
use App\Model\Payment\OpenPaymentOrder;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\PaymentEvent;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\OpenPaymentService;
use App\Services\Payment\PaymentProcessor;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PostPaymentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Tests\DBTestCase;

class PaymentProcessorTest extends DBTestCase
{
    use DatabaseTransactions;

    private PaymentService&MockInterface $payments;

    private PostPaymentService&MockInterface $postPayment;

    private PaymentProcessor $processor;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);

        $this->payments = Mockery::mock(PaymentService::class);
        $this->postPayment = Mockery::mock(PostPaymentService::class);
        $invoices = new InvoicePaymentService($this->payments, $this->postPayment);
        $this->processor = new PaymentProcessor($this->payments, $invoices, new OpenPaymentService($this->payments));
    }

    private function invoice(): Invoice
    {
        return Invoice::factory()->create(['grand_total' => 100.0, 'currency' => 'USD', 'processing_fee' => null, 'status' => 'pending']);
    }

    private function makeAttempt(Invoice|OpenPaymentOrder $payable, string $gateway, string $reference, int $minor = 10000): PaymentAttempt
    {
        return PaymentAttempt::create([
            'payable_type' => $payable::class, 'payable_id' => $payable->id, 'gateway' => $gateway,
            'gateway_reference' => $reference, 'amount_minor' => $minor, 'currency' => 'USD',
        ]);
    }

    private function event(string $type, string $reference, array $metadata, ?string $chargeId = null, int $minor = 10000, ?string $reason = null, ?string $refundId = null): PaymentEvent
    {
        return new PaymentEvent($type, $reference, $chargeId, $minor, 'USD', $metadata, $reason, $refundId);
    }

    /** Like the gateway's own record: raw id is the fetched object (PaymentIntent or Checkout Session). */
    private function paidResult(Invoice $invoice, string $pi, ?string $fetched = null): PaymentResult
    {
        return new PaymentResult(true, 'NoFeeGateway', $pi, 'succeeded', [
            'id' => $fetched ?? $pi, 'metadata' => ['invoice_id' => (string) $invoice->id], 'amount_received' => 10000, 'currency' => 'usd',
        ]);
    }

    /** fulfilment records the payment like the real one does, so a second event sees it */
    private function fulfilmentRecordsPayment(): void
    {
        $this->postPayment->shouldReceive('handle')->once()->andReturnUsing(function (Invoice $invoice, string $gateway, ?string $ref): array {
            app(PostPaymentService::class)->recordPayment($invoice, $gateway, $ref);

            return [];
        });
    }

    public function test_succeeded_event_fulfils_via_apply_payment(): void
    {
        $invoice = $this->invoice();
        $this->payments->shouldReceive('fetchPayment')->once()->with('Nofeegateway', 'pi_1')->andReturn($this->paidResult($invoice, 'pi_1'));
        $this->fulfilmentRecordsPayment();

        $this->processor->handle('nofeegateway', $this->event('succeeded', 'pi_1', ['invoice_id' => (string) $invoice->id], 'pi_1'), 'webhook');

        $this->assertSame(1, $invoice->payments()->where('gateway_reference', 'pi_1')->count());
    }

    public function test_pi_and_checkout_session_events_for_one_payment_fulfil_once(): void
    {
        $invoice = $this->invoice();
        $attempt = $this->makeAttempt($invoice, 'nofeegateway', 'cs_1');
        $this->payments->shouldReceive('fetchPayment')->with('Nofeegateway', 'cs_1')->andReturn($this->paidResult($invoice, 'pi_1', 'cs_1'));
        $this->payments->shouldReceive('fetchPayment')->with('Nofeegateway', 'pi_1')->andReturn($this->paidResult($invoice, 'pi_1'));
        $this->fulfilmentRecordsPayment();

        $meta = ['invoice_id' => (string) $invoice->id];
        $this->processor->handle('nofeegateway', $this->event('succeeded', 'cs_1', $meta, 'pi_1'), 'webhook');
        $this->processor->handle('nofeegateway', $this->event('succeeded', 'pi_1', $meta, 'pi_1'), 'webhook');

        $this->assertSame(1, $invoice->payments()->count());
        $this->assertSame(PaymentAttempt::SUCCEEDED, $attempt->fresh()->status);
        Queue::assertNotPushed(SendEmail::class);
    }

    public function test_failed_event_marks_attempt_failed_and_emails_customer_only_when_old(): void
    {
        $invoice = $this->invoice();
        $fresh = $this->makeAttempt($invoice, 'stripe', 'pi_new');
        $old = $this->makeAttempt($invoice, 'stripe', 'pi_old');
        $old->forceFill(['created_at' => now()->subMinutes(20)])->save();
        $meta = ['invoice_id' => (string) $invoice->id];

        $this->processor->handle('stripe', $this->event('failed', 'pi_new', $meta, reason: 'Card declined'), 'webhook');
        Queue::assertNotPushed(SendEmail::class); // the customer is still on the page; declines go in the daily summary

        $this->processor->handle('stripe', $this->event('failed', 'pi_old', $meta, reason: 'Card declined'), 'webhook');
        Queue::assertPushed(SendEmail::class, 1); // the customer left: "pay again"

        $this->assertSame([PaymentAttempt::FAILED, 'Card declined'], [$fresh->fresh()->status, $fresh->fresh()->status_reason]);
        $this->assertSame(PaymentAttempt::FAILED, $old->fresh()->status);
    }

    public function test_refund_is_recorded_once_and_tells_the_admin_and_the_customer(): void
    {
        $invoice = $this->invoice();
        $attempt = $this->makeAttempt($invoice, 'stripe', 'pi_r');
        $refund = $this->event('refunded', 'pi_r', ['invoice_id' => (string) $invoice->id], 'pi_r', 10000, refundId: 're_1');

        $this->processor->handle('stripe', $refund, 'webhook');
        $this->processor->handle('stripe', $refund, 'webhook');

        $this->assertDatabaseCount('payment_refunds', 1, null);
        $this->assertSame(1, \App\Model\Payment\PaymentRefund::where('gateway_refund_id', 're_1')->count());
        $this->assertSame(PaymentAttempt::REFUNDED, $attempt->fresh()->status);
        $this->assertNotSame('refunded', $invoice->fresh()->status);
        Queue::assertPushed(SendEmail::class, 2);
        Queue::assertPushed(SendEmail::class, fn (SendEmail $job): bool => (fn () => $this->to)->call($job) === $invoice->user->email);
    }

    public function test_refund_without_metadata_finds_the_invoice_from_the_original_payment(): void
    {
        $invoice = $this->invoice();
        $this->makeAttempt($invoice, 'stripe', 'pi_nm');

        $this->processor->handle('stripe', $this->event('refunded', 'pi_nm', [], 'pi_nm', 10000, refundId: 're_nm'), 'webhook');

        Queue::assertPushed(SendEmail::class, fn (SendEmail $job): bool => (fn () => $this->to)->call($job) === $invoice->user->email);
    }

    public function test_partial_refund_keeps_the_attempt_status(): void
    {
        $invoice = $this->invoice();
        $attempt = $this->makeAttempt($invoice, 'stripe', 'pi_p');
        $attempt->update(['status' => PaymentAttempt::SUCCEEDED]);

        $this->processor->handle('stripe', $this->event('refunded', 'pi_p', [], 'pi_p', 4000, refundId: 're_p'), 'webhook');

        $this->assertSame(PaymentAttempt::SUCCEEDED, $attempt->fresh()->status);
    }

    public function test_refunds_mark_the_paid_invoice_partly_then_fully_refunded_but_keep_it_paid(): void
    {
        $invoice = $this->invoice();
        $invoice->update(['status' => 'success']);
        $payment = \App\Model\Order\Payment::create(['user_id' => $invoice->user_id, 'amount' => 100, 'payment_status' => 'success', 'payment_method' => 'Stripe', 'currency' => 'USD']);
        \App\Model\Order\PaymentInvoice::create(['payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'amount' => 100]);
        $this->makeAttempt($invoice, 'stripe', 'pi_rs');
        $this->assertNull($invoice->refundStatus());

        $this->processor->handle('stripe', $this->event('refunded', 'pi_rs', [], 'pi_rs', 4000, refundId: 're_rs1'), 'webhook');
        $this->assertSame($invoice->id, \App\Model\Payment\PaymentRefund::where('gateway_refund_id', 're_rs1')->value('invoice_id'));
        $this->assertSame([40.0, 'partially refunded'], [$invoice->refundedTotal(), $invoice->refundStatus()]);

        $this->processor->handle('stripe', $this->event('refunded', 'pi_rs', [], 'pi_rs', 6000, refundId: 're_rs2'), 'webhook');
        $this->assertSame('refunded', $invoice->refundStatus());
        $this->assertSame('success', strtolower((string) $invoice->fresh()->status)); // still paid: not offered for payment again
    }

    public function test_dispute_alerts_admin_without_state_change(): void
    {
        $invoice = $this->invoice();
        $attempt = $this->makeAttempt($invoice, 'stripe', 'pi_d');

        $this->processor->handle('stripe', $this->event('disputed', 'pi_d', ['invoice_id' => (string) $invoice->id], 'pi_d', reason: 'needs_response'), 'webhook');

        $this->assertSame(PaymentAttempt::STARTED, $attempt->fresh()->status);
        $this->assertSame('pending', strtolower((string) $invoice->fresh()->status));
        Queue::assertPushed(SendEmail::class, 1);
    }

    private function openOrder(): OpenPaymentOrder
    {
        return OpenPaymentOrder::create(['name' => 'A', 'email' => 'a@example.com', 'amount' => 50, 'currency' => 'USD', 'gateway' => 'Stripe', 'transaction_id' => 'OP'.uniqid(), 'payment_status' => 'pending']);
    }

    public function test_open_pay_succeeded_marks_the_order_paid(): void
    {
        $order = $this->openOrder();
        $attempt = $this->makeAttempt($order, 'stripe', 'pi_o', 5000);

        $this->processor->handle('stripe', $this->event('succeeded', 'pi_o', ['order_id' => (string) $order->id], 'pi_o', 5000), 'webhook');

        $this->assertTrue($order->fresh()->isPaid());
        $this->assertSame(PaymentAttempt::SUCCEEDED, $attempt->fresh()->status);
    }

    public function test_payment_we_did_not_open_never_touches_an_open_payment_with_the_same_order_id(): void
    {
        $order = $this->openOrder();
        $this->makeAttempt($order, 'stripe', 'pi_ours', 5000);

        foreach (['succeeded', 'failed'] as $type) {
            $this->processor->handle('stripe', $this->event($type, 'pi_other', ['order_id' => (string) $order->id], 'pi_other', 5000), 'webhook');
        }

        $this->assertSame('pending', $order->fresh()->payment_status);
        Queue::assertNothingPushed();
    }

    public function test_open_pay_with_a_short_amount_or_wrong_currency_goes_to_review_and_alerts_once(): void
    {
        foreach (['amount_short' => [100, 'USD'], 'currency_mismatch' => [5000, 'INR']] as $reason => [$minor, $currency]) {
            Queue::fake();
            $order = $this->openOrder();
            $attempt = $this->makeAttempt($order, 'stripe', 'pi_'.$reason, 5000);
            $event = new PaymentEvent('succeeded', 'pi_'.$reason, 'pi_'.$reason, $minor, $currency, ['order_id' => (string) $order->id], null);

            $this->processor->handle('stripe', $event, 'webhook');
            $this->processor->handle('stripe', $event, 'reconciler');

            $this->assertSame('pending', $order->fresh()->payment_status);
            $this->assertSame([PaymentAttempt::NEEDS_REVIEW, $reason], [$attempt->fresh()->status, $attempt->fresh()->status_reason]);
            Queue::assertPushed(SendEmail::class, 1); // the admin alert only, no receipt
        }
    }

    public function test_open_pay_failed_event_marks_our_order_failed(): void
    {
        $order = $this->openOrder();
        $this->makeAttempt($order, 'stripe', 'pi_f', 5000);

        $this->processor->handle('stripe', $this->event('failed', 'pi_f', ['order_id' => (string) $order->id], reason: 'Card declined'), 'webhook');

        $this->assertSame('failed', $order->fresh()->payment_status);
    }
}
