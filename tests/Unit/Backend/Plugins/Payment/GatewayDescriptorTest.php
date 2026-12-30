<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Plugins\Payment;

use App\Plugins\Payment\Contracts\GatewayDescriptor;
use App\Plugins\Payment\Gateways\RazorpayGateway;
use App\Plugins\Payment\Gateways\StripeGateway;
use App\Plugins\Payment\PaymentGatewayManager;
use Tests\TestCase;

class GatewayDescriptorTest extends TestCase
{
    private function manager(): PaymentGatewayManager
    {
        return (new PaymentGatewayManager)
            ->register('Stripe', fn (): StripeGateway => new StripeGateway('sk_test_x', 'pk_test_x'))
            ->register('Razorpay', fn (): RazorpayGateway => new RazorpayGateway('rzp_key', 'secret'));
    }

    public function test_manager_lists_recurring_gateways_by_display_name(): void
    {
        $this->assertSame(['Stripe', 'Razorpay'], $this->manager()->recurring());
    }

    public function test_each_gateway_describes_its_checkout_and_webhooks(): void
    {
        $stripe = $this->manager()->gateway('stripe');
        $razorpay = $this->manager()->gateway('razorpay');
        $this->assertInstanceOf(GatewayDescriptor::class, $stripe);
        $this->assertInstanceOf(GatewayDescriptor::class, $razorpay);

        $this->assertSame('card_element', $stripe->checkoutFlow());
        $this->assertSame('hosted_checkout', $razorpay->checkoutFlow());
        $this->assertSame('Stripe-Signature', $stripe->webhookSignatureHeader());
        $this->assertSame('X-Razorpay-Signature', $razorpay->webhookSignatureHeader());
        $this->assertNull($stripe->webhookEventIdHeader());
        $this->assertSame('X-Razorpay-Event-Id', $razorpay->webhookEventIdHeader());
    }

    public function test_webhook_event_id_comes_from_payload_or_header(): void
    {
        $this->assertSame('evt_1', $this->manager()->gateway('stripe')->webhookEventId(['id' => 'evt_1'], null));
        $this->assertSame('hdr_1', $this->manager()->gateway('razorpay')->webhookEventId(['id' => 'ignored'], 'hdr_1'));
        $this->assertSame('', $this->manager()->gateway('razorpay')->webhookEventId([], null));
    }
}
