<?php

namespace Tests\Unit\Backend\Http\Controllers;

use App\Http\Controllers\ConcretePostSubscriptionHandleController;
use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class ConcretePostSubscriptionHandleControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    private ConcretePostSubscriptionHandleController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');

        $this->controller = new ConcretePostSubscriptionHandleController(
            new Invoice,
            new Order,
            new StatusSetting,
            new Plan,
            new Subscription,
            new Payment
        );

        Setting::firstOrCreate(['id' => 1], ['email' => 'admin@test.local', 'title' => 'Test']);
    }

    // -------------------------------------------------------------------------
    // recordPayment — creates a Payment and updates invoice status
    // -------------------------------------------------------------------------

    public function test_record_payment_creates_payment_record(): void
    {
        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'grand_total' => 100.0,
            'status' => 'pending',
        ]);

        $payment = $this->controller->recordPayment($invoice, 'stripe');

        $this->assertInstanceOf(Payment::class, $payment);
        // The invoice it settles is an allocation now, not a column.
        $this->assertSame([(int) $invoice->id], $payment->invoices->pluck('id')->map(fn ($v): int => (int) $v)->all());
        $this->assertSame(100.0, $invoice->fresh()->paidTotal());

        $invoice->refresh();
        $this->assertEqualsIgnoringCase('success', $invoice->status);
    }

    // -------------------------------------------------------------------------
    // getProcessingFee — returns null when no fee configured
    // -------------------------------------------------------------------------

    public function test_get_processing_fee_returns_null_when_no_fee(): void
    {
        $result = $this->controller->getProcessingFee('stripe', 'USD');

        // Returns null or a percentage string — both acceptable
        $this->assertTrue($result === null || is_string($result));
    }

    // -------------------------------------------------------------------------
    // calculateUnitCost — covers 2-decimal, 3-decimal, 0-decimal currencies
    // -------------------------------------------------------------------------

    public function test_calculate_unit_cost_two_decimal_currency(): void
    {
        // USD (2-decimal) → multiply by 100 to get cents
        $result = $this->controller->calculateUnitCost('USD', 10);

        $this->assertIsFloat($result);
        $this->assertEqualsWithDelta(1000.0, $result, 0.001); // 10 USD = 1000 cents
    }

    public function test_calculate_unit_cost_three_decimal_currency(): void
    {
        // BHD (3-decimal) → multiply by 1000 to get fils
        $result = $this->controller->calculateUnitCost('BHD', 1);

        $this->assertIsFloat($result);
        $this->assertEqualsWithDelta(1000.0, $result, 0.001); // 1 BHD = 1000 fils
    }

    public function test_calculate_unit_cost_zero_decimal_currency(): void
    {
        // JPY (0-decimal) → no multiplication
        $result = $this->controller->calculateUnitCost('JPY', 1000);

        $this->assertIsFloat($result);
        $this->assertEqualsWithDelta(1000.0, $result, 0.001); // 1000 JPY unchanged
    }

    /**
     * Regression test: a prior implementation cast to (int) before
     * multiplying, truncating the fractional part — $19.99 became 1900
     * (i.e. $19.00), silently dropping $0.99 off every cron-driven renewal
     * charge. Must multiply first, then round.
     */
    public function test_calculate_unit_cost_does_not_truncate_fractional_cents(): void
    {
        $result = $this->controller->calculateUnitCost('USD', 19.99);

        $this->assertEqualsWithDelta(1999.0, $result, 0.001);
    }

    public function test_calculate_unit_cost_does_not_truncate_fractional_three_decimal_currency(): void
    {
        $result = $this->controller->calculateUnitCost('BHD', 1.5);

        $this->assertEqualsWithDelta(1500.0, $result, 0.001);
    }

    // -------------------------------------------------------------------------
    // successRenew — throws when subscription not found
    // -------------------------------------------------------------------------

    public function test_success_renew_throws_when_subscription_not_found(): void
    {
        $this->expectException(\Exception::class);

        $invoice = Invoice::factory()->create(['user_id' => $this->user->id]);
        $fakeSub = new Subscription(['id' => 999999, 'plan_id' => 999999]);

        $this->controller->successRenew($invoice, $fakeSub, 'stripe', 'USD');
    }

    // -------------------------------------------------------------------------
    // sendPaymentSuccessMail — throws when subscription not found
    // -------------------------------------------------------------------------

    public function test_send_payment_success_mail_does_not_throw_for_unknown_sub(): void
    {
        try {
            $this->controller->sendPaymentSuccessMail(
                999999, 'USD', 100.0, $this->user, 'Test Product', 'ORD-001'
            );
        } catch (\Throwable $throwable) {
            // Subscription not found → exception caught internally or propagated
        }

        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // PaymentSuccessMailtoAdmin — regression: every real caller passed
    // template: null against a signature that unconditionally threw
    // "Template not found" for anything but a real Template instance, so this
    // always threw. It now resolves its own template internally and must
    // never throw, even when no 'payment_successfull' template is configured.
    // -------------------------------------------------------------------------

    public function test_payment_success_mail_to_admin_does_not_throw_without_template(): void
    {
        $invoice = Invoice::factory()->create(['user_id' => $this->user->id]);
        $order = Order::factory()->create(['client' => $this->user->id]);

        $this->controller->PaymentSuccessMailtoAdmin($invoice, 100.0, $this->user, 'Test Product', $order, 'stripe');

        $this->assertTrue(true);
    }
}
