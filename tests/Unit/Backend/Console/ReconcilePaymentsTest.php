<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Console;

use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PostPaymentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Mockery\MockInterface;
use Tests\DBTestCase;

class ReconcilePaymentsTest extends DBTestCase
{
    use DatabaseTransactions;

    private PaymentService&MockInterface $payments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->payments = Mockery::mock(PaymentService::class);
        $this->app->instance(PaymentService::class, $this->payments);
        // Leave older started attempts from other data alone.
        PaymentAttempt::where('status', PaymentAttempt::STARTED)->update(['status' => PaymentAttempt::ABANDONED]);
    }

    private function makeAttempt(int $ageMinutes, string $reference): array
    {
        $invoice = Invoice::factory()->create(['grand_total' => 100.0, 'currency' => 'USD', 'processing_fee' => null, 'status' => 'pending']);
        $attempt = PaymentAttempt::create([
            'payable_type' => Invoice::class, 'payable_id' => $invoice->id, 'user_id' => $invoice->user_id,
            'gateway' => 'stripe', 'gateway_reference' => $reference, 'amount_minor' => 10000, 'currency' => 'USD',
        ]);
        $attempt->forceFill(['created_at' => now()->subMinutes($ageMinutes)])->save();

        return [$invoice, $attempt];
    }

    private function paid(Invoice $invoice, string $reference): PaymentResult
    {
        return new PaymentResult(true, 'Stripe', $reference, 'succeeded', [
            'id' => $reference, 'metadata' => ['invoice_id' => (string) $invoice->id], 'amount_received' => 20000, 'currency' => 'usd', // covers Stripe's processing fee
        ]);
    }

    public function test_paid_at_gateway_attempt_is_fulfilled_once(): void
    {
        [$invoice, $attempt] = $this->makeAttempt(45, 'pi_rec_'.uniqid());
        $this->payments->shouldReceive('fetchPayment')->with('Stripe', $attempt->gateway_reference)->andReturn($this->paid($invoice, $attempt->gateway_reference));
        $post = Mockery::mock(PostPaymentService::class);
        $post->shouldReceive('handle')->once()->andReturnUsing(function (Invoice $inv, string $gw, ?string $ref): array {
            app()->build(PostPaymentService::class)->recordPayment($inv, $gw, $ref);

            return [];
        });
        $this->app->instance(PostPaymentService::class, $post);

        $this->artisan('payments:reconcile')->assertExitCode(0);
        $this->artisan('payments:reconcile')->assertExitCode(0);

        $this->assertSame(1, $invoice->payments()->count());
        $this->assertSame(PaymentAttempt::SUCCEEDED, $attempt->fresh()->status);
        $this->assertDatabaseHas('activity_log', ['subject_type' => PaymentAttempt::class, 'subject_id' => $attempt->id, 'description' => 'Payment recovered by reconciler']);
    }

    public function test_charge_already_recorded_closes_the_attempt_without_claiming_a_recovery(): void
    {
        [$invoice, $attempt] = $this->makeAttempt(45, 'pi_done_'.uniqid());
        app()->build(PostPaymentService::class)->recordPayment($invoice, 'Stripe', $attempt->gateway_reference);
        $this->payments->shouldReceive('fetchPayment')->andReturn($this->paid($invoice, $attempt->gateway_reference));

        $this->artisan('payments:reconcile')->assertExitCode(0);

        $this->assertSame(PaymentAttempt::SUCCEEDED, $attempt->fresh()->status);
        $this->assertDatabaseMissing('activity_log', ['subject_type' => PaymentAttempt::class, 'subject_id' => $attempt->id]);
    }

    public function test_attempt_whose_invoice_is_gone_is_abandoned(): void
    {
        [$invoice, $attempt] = $this->makeAttempt(45, 'pi_gone_'.uniqid());
        $invoice->delete();
        $this->payments->shouldReceive('fetchPayment')->andReturn(new PaymentResult(false, 'Stripe', $attempt->gateway_reference, 'requires_payment_method'));

        $this->artisan('payments:reconcile')->assertExitCode(0);

        $this->assertSame(PaymentAttempt::ABANDONED, $attempt->fresh()->status);
    }

    public function test_a_payment_that_arrived_for_a_deleted_invoice_goes_to_review(): void
    {
        [$invoice, $attempt] = $this->makeAttempt(45, 'pi_gone_'.uniqid());
        $invoice->delete();
        $this->payments->shouldReceive('fetchPayment')->andReturn($this->paid($invoice, $attempt->gateway_reference));

        $this->artisan('payments:reconcile')->assertExitCode(0);

        $this->assertSame([PaymentAttempt::NEEDS_REVIEW, 'payable_missing'], [$attempt->fresh()->status, $attempt->fresh()->status_reason]);
    }

    public function test_recent_attempt_is_skipped(): void
    {
        [, $attempt] = $this->makeAttempt(20, 'pi_new_'.uniqid());
        $this->payments->shouldNotReceive('fetchPayment');

        $this->artisan('payments:reconcile')->assertExitCode(0);

        $this->assertSame(PaymentAttempt::STARTED, $attempt->fresh()->status);
    }

    public function test_day_old_unpaid_attempt_is_abandoned(): void
    {
        [, $attempt] = $this->makeAttempt(25 * 60, 'pi_old_'.uniqid());
        $this->payments->shouldReceive('fetchPayment')->andReturn(new PaymentResult(false, 'Stripe', $attempt->gateway_reference, 'requires_payment_method'));

        $this->artisan('payments:reconcile')->assertExitCode(0);

        $this->assertSame(PaymentAttempt::ABANDONED, $attempt->fresh()->status);
    }

    public function test_cancelled_at_gateway_is_failed(): void
    {
        [, $attempt] = $this->makeAttempt(45, 'pi_can_'.uniqid());
        $this->payments->shouldReceive('fetchPayment')->andReturn(new PaymentResult(false, 'Stripe', $attempt->gateway_reference, 'canceled'));

        $this->artisan('payments:reconcile')->assertExitCode(0);

        $this->assertSame([PaymentAttempt::FAILED, 'canceled'], [$attempt->fresh()->status, $attempt->fresh()->status_reason]);
    }

    public function test_gateway_error_leaves_attempt_unchanged(): void
    {
        [, $attempt] = $this->makeAttempt(25 * 60, 'pi_err_'.uniqid());
        $this->payments->shouldReceive('fetchPayment')->andThrow(new PaymentException('Stripe is down'));

        $this->artisan('payments:reconcile')->assertExitCode(0);

        $this->assertSame(PaymentAttempt::STARTED, $attempt->fresh()->status);
    }
}
