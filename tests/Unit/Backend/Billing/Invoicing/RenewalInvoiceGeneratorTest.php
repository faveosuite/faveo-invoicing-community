<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Invoicing;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Invoicing\RenewalInvoiceGenerator;
use App\Model\Order\Invoice;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\PostPaymentService;
use App\Services\Payment\ProcessingFee;
use App\Services\Tax\TaxService;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

class RenewalInvoiceGeneratorTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->app->instance(TaxService::class, Mockery::mock(TaxService::class, ['legacyCondition' => ['name' => 'GST', 'value' => '18%']]));
        ProcessingFee::store('stripe', 2);
    }

    public function test_creates_invoice_for_next_period_with_due_date(): void
    {
        $sub = $this->billingSubscription('2027-01-30', days: 30, price: 1000);

        $invoice = resolve(RenewalInvoiceGenerator::class)->createFor($sub);

        $this->assertSame('2027-01-31', $invoice->period_start->toDateString());
        $this->assertSame('2027-02-27', $invoice->period_end->toDateString());
        $this->assertSame('2027-01-31', $invoice->due_date->toDateString());
        $this->assertSame('renewal', $invoice->billing_reason);
        $this->assertSame($sub->id, $invoice->subscription_id);
        $this->assertSame(1180.0, (float) $invoice->grand_total);
        $this->assertSame('pending', $invoice->getRawOriginal('status'));
        $this->assertTrue($invoice->orders()->where('orders.id', $sub->order_id)->exists());
        $issued = BillingEvent::where('type', BillingEventType::InvoiceIssued)->where('subject_id', $invoice->id)->sole();
        $this->assertFalse($issued->payload['auto']);
    }

    public function test_auto_collected_invoice_includes_the_gateway_fee(): void
    {
        $sub = $this->billingSubscription('2027-01-30', price: 1000);
        $this->autoCollect($sub);

        $invoice = resolve(RenewalInvoiceGenerator::class)->createFor($sub->fresh());

        $this->assertSame(1203.6, (float) $invoice->grand_total);
        $this->assertTrue(BillingEvent::where('type', BillingEventType::InvoiceIssued)->where('subject_id', $invoice->id)->sole()->payload['auto']);
    }

    public function test_voided_invoice_is_replaced_by_a_fresh_one_for_the_same_period(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $first = resolve(RenewalInvoiceGenerator::class)->createFor($sub);
        $first->update(['status' => 'void']);

        $second = resolve(RenewalInvoiceGenerator::class)->createFor($sub->fresh());

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame([$first->period_start->toDateString(), 'pending'], [$second->period_start->toDateString(), $second->getRawOriginal('status')]);
    }

    public function test_second_call_returns_same_invoice(): void
    {
        $sub = $this->billingSubscription('2027-01-30');

        $first = resolve(RenewalInvoiceGenerator::class)->createFor($sub);
        $second = resolve(RenewalInvoiceGenerator::class)->createFor($sub->fresh());

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Invoice::where('subscription_id', $sub->id)->count());
    }

    public function test_credit_covering_total_marks_paid_without_charge_and_advances(): void
    {
        $sub = $this->billingSubscription('2027-01-30', price: 1000);
        $credit = Mockery::mock(InvoicePaymentService::class)->makePartial();
        $credit->shouldReceive('creditApplied')->andReturnUsing(fn (Invoice $i): float => $i->outstanding());
        $credit->shouldReceive('applyCredit')->once()->andReturnUsing(function (Invoice $i): array {
            resolve(PostPaymentService::class)->handle($i, 'Credit Balance');

            return ['status' => 'success'];
        });
        $this->app->instance(InvoicePaymentService::class, $credit);

        $invoice = resolve(RenewalInvoiceGenerator::class)->createFor($sub);

        $this->assertSame('success', $invoice->fresh()->getRawOriginal('status'));
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
    }

    public function test_preview_writes_nothing(): void
    {
        $sub = $this->billingSubscription('2027-01-30', price: 1000);
        $before = Invoice::count();

        $preview = resolve(RenewalInvoiceGenerator::class)->preview($sub);

        $this->assertSame(Invoice::count(), $before);
        $this->assertSame('2027-01-31', $preview->periodStart->toDateString());
        $this->assertSame(118000, $preview->price->totalMinor);
    }

    public function test_checkout_payment_of_a_renewal_invoice_advances_the_period(): void
    {
        $sub = $this->billingSubscription('2027-01-30', price: 1000);
        $invoice = resolve(RenewalInvoiceGenerator::class)->createFor($sub);

        resolve(PostPaymentService::class)->handle($invoice->fresh(), 'Razorpay', 'pay_123');

        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
        $this->assertTrue(BillingEvent::where('type', BillingEventType::SubscriptionRenewed)->where('subject_id', $sub->id)->exists());
    }
}
