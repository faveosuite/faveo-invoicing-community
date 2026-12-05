<?php

namespace Tests\Unit\Backend\Plugins\Payment\Gateways;

use App\Plugins\Payment\Dto\RenewalEvent;
use App\Plugins\Payment\Gateways\RazorpayGateway;
use Razorpay\Api\Api;
use Tests\TestCase;

class RazorpayRenewalParsingTest extends TestCase
{
    /** A Razorpay API whose subscription and invoice endpoints answer from arrays. */
    private function api(array $subscription, array $invoices = []): Api
    {
        $wrap = fn (array $data) => new class($data)
        {
            public function __construct(private array $data)
            {
            }

            public function toArray(): array
            {
                return $this->data;
            }
        };

        return new class($wrap($subscription), $wrap(['items' => $invoices])) extends Api
        {
            public object $subscription;

            public object $invoice;

            public function __construct(object $sub, object $inv)
            {
                $this->subscription = new class($sub)
                {
                    public function __construct(private object $sub)
                    {
                    }

                    public function fetch(string $id): object
                    {
                        return $this->sub;
                    }
                };
                $this->invoice = new class($inv)
                {
                    public array $options = [];

                    public function __construct(private object $inv)
                    {
                    }

                    public function all(array $options = []): object
                    {
                        $this->options = $options;

                        return $this->inv;
                    }
                };
            }
        };
    }

    private function gateway(?Api $api = null): RazorpayGateway
    {
        return new RazorpayGateway('rzp_test_key', 'secret', 'Faveo', '', $api);
    }

    /** @return array<mixed> */
    private function event(string $type, array $payment = []): array
    {
        $payload = ['subscription' => ['entity' => ['id' => 'sub_R1', 'entity' => 'subscription', 'current_end' => 1_798_761_600]]];
        if ($payment !== []) {
            $payload['payment'] = ['entity' => $payment];
        }

        return ['entity' => 'event', 'event' => $type, 'payload' => $payload, 'created_at' => 1_764_720_000];
    }

    private function one(array $event): RenewalEvent
    {
        $events = $this->gateway()->parseWebhook($event);
        $this->assertCount(1, $events);
        $this->assertInstanceOf(RenewalEvent::class, $events[0]);

        return $events[0];
    }

    public function test_charged_becomes_renewed_with_the_payment(): void
    {
        $r = $this->one($this->event('subscription.charged', ['id' => 'pay_1', 'amount' => 505000, 'currency' => 'INR', 'method' => 'card', 'card' => ['last4' => '1111'], 'order_id' => null]));

        $this->assertSame([RenewalEvent::RENEWED, 'sub_R1', 'pay_1', 505000, 'INR', 1_798_761_600, 'Card •••• 1111'],
            [$r->type, $r->gatewaySubscriptionId, $r->chargeKey, $r->amountMinor, $r->currency, $r->periodEnd, $r->paymentMethodLabel]);
    }

    public function test_upi_charge_label(): void
    {
        $this->assertSame('UPI', $this->one($this->event('subscription.charged', ['id' => 'pay_2', 'amount' => 1, 'currency' => 'INR', 'method' => 'upi']))->paymentMethodLabel);
    }

    public function test_authenticated_and_activated_become_activated(): void
    {
        $this->assertSame(RenewalEvent::ACTIVATED, $this->one($this->event('subscription.authenticated'))->type);
        $this->assertSame(RenewalEvent::ACTIVATED, $this->one($this->event('subscription.activated'))->type);
        $this->assertNull($this->one($this->event('subscription.activated'))->chargeKey);
    }

    public function test_pending_is_payment_failed(): void
    {
        $r = $this->one($this->event('subscription.pending'));
        $this->assertSame([RenewalEvent::PAYMENT_FAILED, 'Payment pending, Razorpay is retrying'], [$r->type, $r->reason]);
    }

    public function test_halted_is_payment_failed_not_cancelled(): void
    {
        $r = $this->one($this->event('subscription.halted'));
        $this->assertSame([RenewalEvent::PAYMENT_FAILED, 'Razorpay stopped retrying'], [$r->type, $r->reason]);
    }

    public function test_cancelled_and_completed_become_cancelled(): void
    {
        $this->assertSame(RenewalEvent::CANCELLED, $this->one($this->event('subscription.cancelled'))->type);
        $this->assertSame(RenewalEvent::CANCELLED, $this->one($this->event('subscription.completed'))->type);
    }

    public function test_fetch_maps_created_to_setting_up_with_short_url(): void
    {
        $snap = $this->gateway($this->api(['id' => 'sub_R1', 'status' => 'created', 'short_url' => 'https://rzp.io/i/abc', 'start_at' => 1_798_761_600]))->fetchSubscription('sub_R1');

        $this->assertSame(['setting_up', 'https://rzp.io/i/abc', 1_798_761_600], [$snap->status, $snap->actionUrl, $snap->currentPeriodEnd]);
        $this->assertSame(['razorpay_subscription', 'sub_R1', 'rzp_test_key', 'https://rzp.io/i/abc'],
            [$snap->approval?->type, $snap->approval?->clientConfig['subscription_id'], $snap->approval?->clientConfig['key'], $snap->approval?->url]);
    }

    public function test_fetch_maps_statuses_and_latest_paid_invoice(): void
    {
        $invoices = [
            ['id' => 'inv_old', 'status' => 'paid', 'payment_id' => 'pay_old', 'amount_paid' => 100, 'currency' => 'INR', 'billing_end' => 1_700_000_000, 'paid_at' => 1_690_000_000],
            ['id' => 'inv_new', 'status' => 'paid', 'payment_id' => 'pay_new', 'amount_paid' => 505000, 'currency' => 'INR', 'billing_end' => 1_798_761_600, 'paid_at' => 1_767_225_600],
            ['id' => 'inv_open', 'status' => 'issued', 'payment_id' => null, 'amount_paid' => 0, 'currency' => 'INR', 'billing_end' => 1_830_000_000, 'paid_at' => null],
        ];
        $snap = $this->gateway($this->api(['id' => 'sub_R1', 'status' => 'active', 'current_end' => 1_798_761_600, 'customer_id' => 'cust_1'], $invoices))->fetchSubscription('sub_R1');

        $this->assertSame(['active', 'pay_new', 505000, 'INR', 1_798_761_600, 'cust_1'],
            [$snap->status, $snap->latestChargeId, $snap->latestChargeAmountMinor, $snap->latestChargeCurrency, $snap->latestChargePeriodEnd, $snap->customerReference]);

        foreach (['authenticated' => 'active', 'pending' => 'past_due', 'halted' => 'past_due', 'cancelled' => 'cancelled', 'completed' => 'cancelled', 'expired' => 'cancelled'] as $rzp => $ours) {
            $this->assertSame($ours, $this->gateway($this->api(['id' => 'sub_R1', 'status' => $rzp]))->fetchSubscription('sub_R1')->status, $rzp);
        }
    }

    public function test_order_payments_still_parse_as_payment_events(): void
    {
        $events = $this->gateway()->parseWebhook(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_9', 'order_id' => 'order_1', 'amount' => 100, 'currency' => 'INR']]]]);
        $this->assertInstanceOf(\App\Plugins\Payment\Dto\PaymentEvent::class, $events[0]);
    }
}
