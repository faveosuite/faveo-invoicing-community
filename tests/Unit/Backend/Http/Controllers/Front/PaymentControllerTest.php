<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Front;

use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Order\Payment;
use App\Model\Product\Product;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\OpenPaymentService;
use App\Services\Payment\WebhookInbox;
use App\User;
use Mockery;
use Tests\DBTestCase;

class PaymentControllerTest extends DBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('user');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_stripe_webhook_stores_through_the_inbox_and_answers_200(): void
    {
        $inbox = Mockery::mock(WebhookInbox::class);
        $inbox->shouldReceive('receive')->once()
            ->with('Stripe', Mockery::type('string'), 'good-sig', null)
            ->andReturn(true);
        $this->app->instance(WebhookInbox::class, $inbox);
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class));

        $this->postJson('/pay/webhook/stripe', ['id' => 'evt_1'], ['Stripe-Signature' => 'good-sig'])->assertStatus(200);
    }

    public function test_razorpay_webhook_passes_signature_and_event_id_headers(): void
    {
        $inbox = Mockery::mock(WebhookInbox::class);
        $inbox->shouldReceive('receive')->once()
            ->with('Razorpay', Mockery::type('string'), 'rzp-sig', 'evt_rzp_1')
            ->andReturn(true);
        $this->app->instance(WebhookInbox::class, $inbox);
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class));

        $this->postJson('/pay/webhook/razorpay', ['event' => 'payment.captured'], ['X-Razorpay-Signature' => 'rzp-sig', 'X-Razorpay-Event-Id' => 'evt_rzp_1'])
            ->assertStatus(200);
    }

    public function test_webhook_for_unknown_gateway_is_404(): void
    {
        $inbox = Mockery::mock(WebhookInbox::class);
        $inbox->shouldNotReceive('receive');
        $this->app->instance(WebhookInbox::class, $inbox);
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class));

        $this->postJson('/pay/webhook/paypal', [])->assertStatus(404);
    }

    public function test_stripe_webhook_returns_400_for_invalid_signature(): void
    {
        $inbox = Mockery::mock(WebhookInbox::class);
        $inbox->shouldReceive('receive')->andReturn(false);
        $this->app->instance(WebhookInbox::class, $inbox);
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class));

        $this->postJson('/pay/webhook/stripe', [], ['Stripe-Signature' => 'invalid_signature'])->assertStatus(400);
    }

    public function test_pay_init_returns_error_for_nonexistent_invoice(): void
    {
        $invoiceMock = Mockery::mock(InvoicePaymentService::class);
        $webhookMock = Mockery::mock(OpenPaymentService::class);

        $this->app->instance(InvoicePaymentService::class, $invoiceMock);
        $this->app->instance(OpenPaymentService::class, $webhookMock);

        $response = $this->getJson('/invoice/999999/pay-init');
        // 404 for non-existent invoice
        $this->assertContains($response->status(), [400, 404, 500]);
    }

    // =========================================================================
    // payInit — with owned invoice returns invoice data
    // =========================================================================

    public function test_pay_init_returns_200_for_owned_invoice(): void
    {
        $invoiceMock = Mockery::mock(InvoicePaymentService::class)->makePartial();
        $invoiceMock->shouldReceive('outstanding')->andReturn(100.0);
        $invoiceMock->shouldReceive('gatewaysFor')->andReturn([]);
        $invoiceMock->shouldReceive('publishableKey')->andReturn('pk_test_abc');
        $this->app->instance(InvoicePaymentService::class, $invoiceMock);
        $this->app->instance(OpenPaymentService::class, Mockery::mock(OpenPaymentService::class));

        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'currency' => 'USD',
            'grand_total' => 100.00,
            'status' => 'pending',
        ]);

        $response = $this->getJson('/invoice/'.$invoice->id.'/pay-init');

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['data' => ['invoice', 'gateways', 'amount', 'currency']]);

        $this->assertEquals($invoice->id, $response->json('data.invoice.id'));
    }

    // =========================================================================
    // paySuccess — with owned invoice returns success data
    // =========================================================================

    public function test_pay_success_returns_200_for_owned_invoice(): void
    {
        $invoiceMock = Mockery::mock(InvoicePaymentService::class)->makePartial();
        $this->app->instance(InvoicePaymentService::class, $invoiceMock);
        $this->app->instance(OpenPaymentService::class, Mockery::mock(OpenPaymentService::class));

        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'currency' => 'USD',
            'grand_total' => 100.00,
            'status' => 'success',
        ]);

        $response = $this->getJson('/invoice/'.$invoice->id.'/pay-success');

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['data' => ['invoice', 'orders']]);
    }

    /**
     * A renewal showed the order's original purchase price instead of its own line, and a
     * credit + gateway payment showed only the last method.
     */
    public function test_pay_success_shows_this_invoices_line_price_and_every_payment_method(): void
    {
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class)->makePartial());
        $this->app->instance(OpenPaymentService::class, Mockery::mock(OpenPaymentService::class));

        $product = Product::create(['name' => 'PaySuccess '.uniqid()]);
        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id, 'currency' => 'INR', 'grand_total' => 9321.62, 'status' => 'success',
        ]);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'regular_price' => 7707, 'quantity' => 1, 'subtotal' => 7707]);
        $order = Order::create(['client' => $this->user->id, 'product' => $product->id,
            'order_status' => 'executed', 'number' => (string) random_int(10000000, 99999999), 'price_override' => 15413.6, 'qty' => 1]);
        OrderInvoiceRelation::create(['order_id' => $order->id, 'invoice_id' => $invoice->id]);
        foreach (['Credit Balance' => '2026-10-18 10:00:00', 'Razorpay' => '2026-10-18 10:00:05'] as $method => $at) {
            $payment = Payment::create(['user_id' => $this->user->id, 'amount' => 1,
                'payment_method' => $method, 'payment_status' => 'success', 'created_at' => $at]);
            $payment->invoices()->attach($invoice->id, ['amount' => 1]);
        }

        $data = $this->getJson('/invoice/'.$invoice->id.'/pay-success')->assertOk()->json('data');

        $this->assertSame('Credit Balance + Razorpay', $data['payment_method']);
        $this->assertSame(currencyFormat(7707, 'INR', includeSymbol: false), $data['orders'][0]['price']);
    }

    // =========================================================================
    // paySuccess — forbidden when different user
    // =========================================================================

    public function test_pay_init_returns_403_for_invoice_owned_by_other(): void
    {
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class));
        $this->app->instance(OpenPaymentService::class, Mockery::mock(OpenPaymentService::class));

        $otherUser = User::factory()->create(['email' => 'other-pay-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $otherUser->id,
            'currency' => 'USD',
            'grand_total' => 50.00,
            'status' => 'pending',
        ]);

        $response = $this->getJson('/invoice/'.$invoice->id.'/pay-init');

        $response->assertStatus(403);
    }

    // =========================================================================
    // stripeSession — forbidden for unowned invoice
    // =========================================================================

    public function test_stripe_session_returns_403_for_unowned_invoice(): void
    {
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class));
        $this->app->instance(OpenPaymentService::class, Mockery::mock(OpenPaymentService::class));

        $otherUser = User::factory()->create(['email' => 'stripe-pay-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $otherUser->id,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $response = $this->postJson('/invoice/'.$invoice->id.'/stripe/session');

        $response->assertStatus(403);
    }

    // =========================================================================
    // razorpayWebhook — invalid signature → 400
    // =========================================================================

    public function test_razorpay_webhook_returns_400_for_invalid_signature(): void
    {
        $inbox = Mockery::mock(WebhookInbox::class);
        $inbox->shouldReceive('receive')->with('Razorpay', Mockery::any(), 'bad-sig', Mockery::any())->andReturn(false);
        $this->app->instance(WebhookInbox::class, $inbox);
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class));

        $this->postJson('/pay/webhook/razorpay', ['event' => 'payment.captured'], ['X-Razorpay-Signature' => 'bad-sig'])->assertStatus(400);
    }

    public function test_razorpay_webhook_passes_the_event_id_header_to_the_inbox(): void
    {
        $inbox = Mockery::mock(WebhookInbox::class);
        $inbox->shouldReceive('receive')->once()->with('Razorpay', Mockery::any(), 'sig', 'evt_rzp_7')->andReturn(true);
        $this->app->instance(WebhookInbox::class, $inbox);
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class));

        $this->postJson('/pay/webhook/razorpay', ['event' => 'payment.captured'], [
            'X-Razorpay-Signature' => 'sig', 'X-Razorpay-Event-Id' => 'evt_rzp_7',
        ])->assertStatus(200);
    }

    // =========================================================================
    // razorpayConfirm — forbidden for unowned invoice, fulfils an owned one
    // =========================================================================

    public function test_every_payment_endpoint_refuses_another_customers_invoice(): void
    {
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class)); // any call would fail
        $invoice = Invoice::factory()->create(['user_id' => User::factory()->create()->id, 'currency' => 'USD', 'status' => 'pending']);

        foreach (['apply-credit', 'stripe/session', 'stripe/confirm', 'razorpay/order', 'razorpay/confirm'] as $action) {
            $this->postJson("/invoice/{$invoice->id}/{$action}")->assertForbidden();
        }
        foreach (['pay-init', 'pay-success'] as $page) {
            $this->getJson("/invoice/{$invoice->id}/{$page}")->assertForbidden();
        }
    }

    public function test_a_payment_under_review_says_so_and_a_gateway_error_is_not_shown(): void
    {
        $invoice = Invoice::factory()->create(['user_id' => $this->user->id, 'currency' => 'USD', 'grand_total' => 50, 'status' => 'pending']);
        $service = Mockery::mock(InvoicePaymentService::class);
        $service->shouldReceive('confirm')->andReturnUsing(fn () => throw new \App\Services\Payment\PaymentUnderReview(__('message.payment_under_review')));
        $service->shouldReceive('start')->andThrow(new \RuntimeException('Invalid API Key provided: sk_live_x'));
        $this->app->instance(InvoicePaymentService::class, $service);

        $this->postJson("/invoice/{$invoice->id}/stripe/confirm", ['payment_intent' => 'pi_1'])->assertStatus(409)->assertJsonPath('data.under_review', true);
        $this->postJson("/invoice/{$invoice->id}/stripe/session")->assertStatus(400)->assertJsonPath('message', __('message.payment_could_not_start'));
    }

    public function test_razorpay_confirm_returns_403_for_unowned_invoice(): void
    {
        $this->app->instance(InvoicePaymentService::class, Mockery::mock(InvoicePaymentService::class));
        $this->app->instance(OpenPaymentService::class, Mockery::mock(OpenPaymentService::class));

        $otherUser = User::factory()->create(['email' => 'razorpay-pay-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $otherUser->id,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $response = $this->postJson('/invoice/'.$invoice->id.'/razorpay/confirm');

        $response->assertStatus(403);
    }

    public function test_razorpay_confirm_fulfils_owned_invoice(): void
    {
        $invoiceMock = Mockery::mock(InvoicePaymentService::class);
        $invoiceMock->shouldReceive('confirm')
            ->withArgs(fn ($model, $gateway, $payload): bool => $gateway === 'Razorpay'
                && $payload['razorpay_payment_id'] === 'pay_test123')
            ->andReturn(true);
        $this->app->instance(InvoicePaymentService::class, $invoiceMock);
        $this->app->instance(OpenPaymentService::class, Mockery::mock(OpenPaymentService::class));

        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $response = $this->postJson('/invoice/'.$invoice->id.'/razorpay/confirm', [
            'razorpay_order_id' => 'order_test123',
            'razorpay_payment_id' => 'pay_test123',
            'razorpay_signature' => 'sig_test123',
        ]);

        $response->assertStatus(200)->assertJson(['success' => true]);
    }
}
