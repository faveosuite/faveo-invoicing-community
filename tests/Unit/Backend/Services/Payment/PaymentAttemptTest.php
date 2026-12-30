<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Services\Payment;

use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\PaymentResult;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class PaymentAttemptTest extends DBTestCase
{
    use DatabaseTransactions;

    private function makeAttempt(string $gateway, string $reference): PaymentAttempt
    {
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'currency' => 'INR']);

        return PaymentAttempt::create([
            'payable_type' => Invoice::class, 'payable_id' => $invoice->id, 'user_id' => $invoice->user_id,
            'gateway' => $gateway, 'gateway_reference' => $reference, 'amount_minor' => 10000, 'currency' => 'INR',
        ]);
    }

    public function test_matching_finds_razorpay_attempt_by_order_id(): void
    {
        $attempt = $this->makeAttempt('razorpay', 'order_'.uniqid());

        $found = PaymentAttempt::matching('razorpay', new PaymentResult(true, 'Razorpay', 'pay_1', 'captured', ['order_id' => $attempt->gateway_reference]));

        $this->assertTrue($attempt->is($found));
        $this->assertSame(PaymentAttempt::STARTED, $found->status);
        $this->assertInstanceOf(Invoice::class, $found->payable);
    }

    public function test_matching_finds_stripe_attempt_by_reference(): void
    {
        $attempt = $this->makeAttempt('stripe', 'pi_'.uniqid());

        $this->assertTrue($attempt->is(PaymentAttempt::matching('Stripe', new PaymentResult(true, 'Stripe', $attempt->gateway_reference))));
    }

    public function test_matching_ignores_other_gateways_and_unknown_references(): void
    {
        $attempt = $this->makeAttempt('stripe', 'pi_'.uniqid());

        $this->assertNull(PaymentAttempt::matching('razorpay', new PaymentResult(true, 'Razorpay', $attempt->gateway_reference)));
        $this->assertNull(PaymentAttempt::matching('stripe', new PaymentResult(true, 'Stripe', null, '', ['id' => ''])));
    }
}
