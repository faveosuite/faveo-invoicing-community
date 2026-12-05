<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Plugins\Payment;

use App\Plugins\Payment\Dto\PaymentEvent;
use App\Plugins\Payment\Gateways\RazorpayGateway;
use App\Plugins\Payment\Gateways\StripeGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PaymentEventParsingTest extends TestCase
{
    /** @return array<mixed> */
    private function fixture(string $gateway, string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__."/../../../../Fixtures/webhooks/{$gateway}/{$name}.json"), true);
    }

    /** @return array<string, array{string, string, string, ?string, int, string, ?string}> */
    public static function stripeEvents(): array
    {
        return [
            'pi succeeded' => ['payment_intent.succeeded', 'succeeded', 'pi_test_1', 'pi_test_1', 10500, 'USD', null],
            'pi failed' => ['payment_intent.payment_failed', 'failed', 'pi_test_1', null, 10500, 'USD', 'Your card was declined.'],
            'session completed paid' => ['checkout.session.completed', 'succeeded', 'cs_test_1', 'pi_test_2', 5050, 'INR', null],
            'session async succeeded' => ['checkout.session.async_payment_succeeded', 'succeeded', 'cs_test_1', 'pi_test_2', 5050, 'INR', null],
            'session async failed' => ['checkout.session.async_payment_failed', 'failed', 'cs_test_1', null, 5050, 'INR', null],
            'charge refunded' => ['charge.refunded', 'refunded', 'pi_test_1', 'pi_test_1', 10500, 'USD', null],
            'dispute created' => ['charge.dispute.created', 'disputed', 'pi_test_1', 'pi_test_1', 10500, 'USD', 'needs_response'],
            'dispute closed' => ['charge.dispute.closed', 'disputed', 'pi_test_1', 'pi_test_1', 10500, 'USD', 'lost'],
        ];
    }

    /** @return array<string, array{string, string, string, ?string, int, string, ?string}> */
    public static function razorpayEvents(): array
    {
        return [
            'payment captured' => ['payment.captured', 'succeeded', 'order_test_1', 'pay_test_1', 505000, 'INR', null],
            'order paid' => ['order.paid', 'succeeded', 'order_test_1', 'pay_test_1', 505000, 'INR', null],
            'payment failed' => ['payment.failed', 'failed', 'order_test_1', 'pay_test_1', 505000, 'INR', 'Payment failed because card declined'],
            'refund processed' => ['refund.processed', 'refunded', 'order_test_1', 'pay_test_1', 505000, 'INR', null],
            'dispute created' => ['payment.dispute.created', 'disputed', 'order_test_1', 'pay_test_1', 505000, 'INR', 'open'],
            'dispute won' => ['payment.dispute.won', 'disputed', 'order_test_1', 'pay_test_1', 505000, 'INR', 'won'],
            'dispute lost' => ['payment.dispute.lost', 'disputed', 'order_test_1', 'pay_test_1', 505000, 'INR', 'lost'],
        ];
    }

    #[DataProvider('stripeEvents')]
    public function test_stripe_event_is_normalized(string $file, string $type, string $reference, ?string $chargeId, int $amount, string $currency, ?string $reason): void
    {
        $events = (new StripeGateway('sk_test'))->parseWebhook($this->fixture('stripe', $file));

        $this->assertOne($events, $type, $reference, $chargeId, $amount, $currency, $reason);
    }

    #[DataProvider('razorpayEvents')]
    public function test_razorpay_event_is_normalized(string $file, string $type, string $reference, ?string $chargeId, int $amount, string $currency, ?string $reason): void
    {
        $events = (new RazorpayGateway('rzp_test', 'secret'))->parseWebhook($this->fixture('razorpay', $file));

        $this->assertOne($events, $type, $reference, $chargeId, $amount, $currency, $reason);
    }

    public function test_metadata_and_refund_id_are_carried(): void
    {
        [$refund] = (new StripeGateway('sk_test'))->parseWebhook($this->fixture('stripe', 'charge.refunded'));
        [$captured] = (new RazorpayGateway('rzp_test', 'secret'))->parseWebhook($this->fixture('razorpay', 'payment.captured'));
        [$rzpRefund] = (new RazorpayGateway('rzp_test', 'secret'))->parseWebhook($this->fixture('razorpay', 'refund.processed'));

        $this->assertSame('re_test_1', $refund->refundId);
        $this->assertSame(['invoice_id' => '915'], $refund->metadata);
        $this->assertSame(['invoice_id' => '915'], $captured->metadata);
        $this->assertSame('rfnd_test_1', $rzpRefund->refundId);
    }

    public function test_stripe_refund_event_is_normalized(): void
    {
        [$refund] = (new StripeGateway('sk_test'))->parseWebhook($this->fixture('stripe', 'refund.updated'));

        $this->assertSame(['refunded', 'pi_test_1', 'pi_test_1', 4000, 'USD', 're_test_2'], [$refund->type, $refund->gatewayReference, $refund->chargeId, $refund->amountMinor, $refund->currency, $refund->refundId]);
        $this->assertSame([], (new StripeGateway('sk_test'))->parseWebhook($this->fixture('stripe', 'refund.created.pending')));
    }

    public function test_unpaid_checkout_session_completed_returns_empty_list(): void
    {
        $this->assertSame([], (new StripeGateway('sk_test'))->parseWebhook($this->fixture('stripe', 'checkout.session.completed.unpaid')));
    }

    public function test_subscription_invoice_event_returns_empty_list(): void
    {
        // Stripe subscription invoices become RenewalEvents: StripeRenewalParsingTest.
        // Razorpay subscription charges become RenewalEvents: RazorpayRenewalParsingTest.
        $this->assertContainsOnlyInstancesOf(\App\Plugins\Payment\Dto\RenewalEvent::class, (new RazorpayGateway('rzp_test', 'secret'))->parseWebhook($this->fixture('razorpay', 'subscription.charged')));
    }

    public function test_unknown_event_returns_empty_list(): void
    {
        $this->assertSame([], (new StripeGateway('sk_test'))->parseWebhook(['type' => 'customer.created', 'data' => ['object' => []]]));
        $this->assertSame([], (new RazorpayGateway('rzp_test', 'secret'))->parseWebhook(['event' => 'virtual_account.created', 'payload' => []]));
    }

    /** @param list<PaymentEvent> $events */
    private function assertOne(array $events, string $type, string $reference, ?string $chargeId, int $amount, string $currency, ?string $reason): void
    {
        $this->assertCount(1, $events);
        $this->assertSame($type, $events[0]->type);
        $this->assertSame($reference, $events[0]->gatewayReference);
        $this->assertSame($chargeId, $events[0]->chargeId);
        $this->assertSame($amount, $events[0]->amountMinor);
        $this->assertSame($currency, $events[0]->currency);
        $this->assertSame($reason, $events[0]->reason);
    }
}
