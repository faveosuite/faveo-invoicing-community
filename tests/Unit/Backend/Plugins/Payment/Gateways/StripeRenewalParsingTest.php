<?php

namespace Tests\Unit\Backend\Plugins\Payment\Gateways;

use App\Plugins\Payment\Dto\PaymentEvent;
use App\Plugins\Payment\Dto\RenewalEvent;
use App\Plugins\Payment\Gateways\StripeGateway;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\Util\ApiVersion;
use Tests\TestCase;

class StripeRenewalParsingTest extends TestCase
{
    /** @var array<string, array<mixed>> "GET /v1/invoices/in_123" => body */
    private array $api = [];

    /** @var list<array{method: string, url: string, params: array<mixed>, headers: array<mixed>}> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        ApiRequestor::setHttpClient(new class($test) implements ClientInterface
        {
            public function __construct(private StripeRenewalParsingTest $test)
            {
            }

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return $this->test->answer(strtoupper($method), (string) parse_url($absUrl, PHP_URL_PATH), (array) $params, (array) $headers);
            }
        });
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        parent::tearDown();
    }

    /** @return array{0: string, 1: int, 2: array<mixed>} */
    public function answer(string $method, string $path, array $params, array $headers): array
    {
        $this->requests[] = ['method' => $method, 'url' => $path, 'params' => $params, 'headers' => $headers];
        $body = $this->api["$method $path"] ?? null;

        return $body === null
            ? [json_encode(['error' => ['type' => 'invalid_request_error', 'message' => "No fake for $method $path"]]), 404, []]
            : [json_encode($body), 200, []];
    }

    private function stripe(): StripeGateway
    {
        return new StripeGateway('sk_test_x', 'pk_test_x');
    }

    /** @return array<mixed> */
    private function webhook(string $type, string $id, array $extra = []): array
    {
        return ['id' => 'evt_1', 'type' => $type, 'data' => ['object' => ['id' => $id] + $extra]];
    }

    /** @return array<mixed> */
    private function cycleInvoice(array $override = []): array
    {
        return $override + [
            'id' => 'in_123', 'object' => 'invoice', 'status' => 'paid', 'billing_reason' => 'subscription_cycle',
            'amount_paid' => 49900, 'currency' => 'usd', 'attempt_count' => 2, 'hosted_invoice_url' => 'https://invoice.stripe.com/i/abc',
            'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => 'sub_123']],
            'lines' => ['object' => 'list', 'data' => [['id' => 'il_1', 'period' => ['start' => 1_767_225_600, 'end' => 1_798_761_600]]]],
        ];
    }

    /** @return list<RenewalEvent> */
    private function renewals(array $events): array
    {
        return array_values(array_filter($events, fn ($e) => $e instanceof RenewalEvent));
    }

    public function test_cycle_invoice_becomes_renewed_with_period_end(): void
    {
        $this->api['GET /v1/invoices/in_123'] = $this->cycleInvoice();

        $r = $this->renewals($this->stripe()->parseWebhook($this->webhook('invoice.paid', 'in_123')))[0];

        $this->assertSame([RenewalEvent::RENEWED, 'sub_123', 'in_123', 49900, 'USD', 1_798_761_600],
            [$r->type, $r->gatewaySubscriptionId, $r->chargeKey, $r->amountMinor, $r->currency, $r->periodEnd]);
    }

    public function test_zero_amount_trial_invoice_is_ignored(): void
    {
        $this->api['GET /v1/invoices/in_123'] = $this->cycleInvoice(['amount_paid' => 0, 'billing_reason' => 'subscription_create']);

        $this->assertSame([], $this->stripe()->parseWebhook($this->webhook('invoice.paid', 'in_123')));
    }

    public function test_non_subscription_invoice_is_ignored(): void
    {
        $this->api['GET /v1/invoices/in_123'] = $this->cycleInvoice(['parent' => null]);

        $this->assertSame([], $this->stripe()->parseWebhook($this->webhook('invoice.payment_succeeded', 'in_123')));
    }

    public function test_action_required_carries_the_hosted_invoice_url(): void
    {
        $this->api['GET /v1/invoices/in_123'] = $this->cycleInvoice(['status' => 'open', 'amount_paid' => 0]);

        $r = $this->renewals($this->stripe()->parseWebhook($this->webhook('invoice.payment_action_required', 'in_123')))[0];

        $this->assertSame([RenewalEvent::ACTION_REQUIRED, 'sub_123', 'https://invoice.stripe.com/i/abc', null],
            [$r->type, $r->gatewaySubscriptionId, $r->actionUrl, $r->chargeKey]);
    }

    public function test_failed_invoice_becomes_payment_failed_with_the_attempt(): void
    {
        $this->api['GET /v1/invoices/in_123'] = $this->cycleInvoice(['status' => 'open', 'amount_paid' => 0]);

        $r = $this->renewals($this->stripe()->parseWebhook($this->webhook('invoice.payment_failed', 'in_123')))[0];

        $this->assertSame([RenewalEvent::PAYMENT_FAILED, 'Payment attempt 2 failed'], [$r->type, $r->reason]);
    }

    /** @return array<mixed> */
    private function subscription(array $override = []): array
    {
        return $override + [
            'id' => 'sub_1', 'object' => 'subscription', 'status' => 'trialing', 'customer' => 'cus_1',
            'default_payment_method' => ['id' => 'pm_1', 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']],
            'pending_setup_intent' => null, 'latest_invoice' => null,
            'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'current_period_end' => 1_798_761_600]]],
        ];
    }

    public function test_subscription_updated_to_past_due_becomes_payment_failed(): void
    {
        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription(['status' => 'past_due', 'latest_invoice' => $this->cycleInvoice(['id' => 'in_9', 'status' => 'open', 'amount_paid' => 0])]);
        $this->api['GET /v1/invoice_payments'] = ['object' => 'list', 'data' => [['id' => 'inpay_1', 'payment' => ['type' => 'payment_intent', 'payment_intent' => ['id' => 'pi_1', 'status' => 'requires_payment_method']]]]];

        $r = $this->renewals($this->stripe()->parseWebhook($this->webhook('customer.subscription.updated', 'sub_1')))[0];

        $this->assertSame([RenewalEvent::PAYMENT_FAILED, 'sub_1'], [$r->type, $r->gatewaySubscriptionId]);
    }

    public function test_past_due_waiting_on_the_customer_is_action_required(): void
    {
        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription(['status' => 'past_due', 'latest_invoice' => $this->cycleInvoice(['id' => 'in_9', 'status' => 'open', 'amount_paid' => 0])]);
        $this->api['GET /v1/invoice_payments'] = ['object' => 'list', 'data' => [['id' => 'inpay_1', 'payment' => ['type' => 'payment_intent', 'payment_intent' => ['id' => 'pi_1', 'status' => 'requires_action']]]]];

        $snap = $this->stripe()->fetchSubscription('sub_1');

        $this->assertSame(['action_required', 'https://invoice.stripe.com/i/abc'], [$snap->status, $snap->actionUrl]);
    }

    public function test_subscription_events_map_from_the_snapshot(): void
    {
        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription();
        $r = $this->renewals($this->stripe()->parseWebhook($this->webhook('customer.subscription.created', 'sub_1')))[0];
        $this->assertSame([RenewalEvent::ACTIVATED, 1_798_761_600, 'Visa •••• 4242'], [$r->type, $r->periodEnd, $r->paymentMethodLabel]);

        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription(['status' => 'canceled']);
        $this->assertSame(RenewalEvent::CANCELLED, $this->renewals($this->stripe()->parseWebhook($this->webhook('customer.subscription.deleted', 'sub_1')))[0]->type);

        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription(['default_payment_method' => null, 'pending_setup_intent' => ['id' => 'seti_1', 'status' => 'requires_payment_method', 'client_secret' => 'seti_1_secret']]);
        $this->assertSame([], $this->stripe()->parseWebhook($this->webhook('customer.subscription.updated', 'sub_1')));
    }

    public function test_old_api_version_payload_parses_the_same(): void
    {
        // A 2019-12-03 endpoint sends a top-level "subscription" and no "parent": the driver re-reads by id
        // and only ever looks at the pinned-version shape.
        $this->api['GET /v1/invoices/in_123'] = $this->cycleInvoice();
        $old = ['id' => 'evt_1', 'type' => 'invoice.payment_succeeded', 'api_version' => '2019-12-03',
            'data' => ['object' => ['id' => 'in_123', 'subscription' => 'sub_OLD', 'amount_paid' => 1, 'billing_reason' => 'manual']]];

        $r = $this->renewals($this->stripe()->parseWebhook($old))[0];

        $this->assertSame([RenewalEvent::RENEWED, 'sub_123', 49900], [$r->type, $r->gatewaySubscriptionId, $r->amountMinor]);
    }

    public function test_setup_intent_succeeded_produces_no_event(): void
    {
        $this->assertSame([], $this->stripe()->parseWebhook($this->webhook('setup_intent.succeeded', 'seti_1')));
        $this->assertSame([], $this->requests);
    }

    public function test_fetch_finishes_a_succeeded_setup_intent(): void
    {
        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription(['default_payment_method' => null,
            'pending_setup_intent' => ['id' => 'seti_1', 'status' => 'succeeded', 'payment_method' => 'pm_9', 'client_secret' => 'x']]);
        $this->api['POST /v1/subscriptions/sub_1'] = $this->subscription(['default_payment_method' => ['id' => 'pm_9', 'type' => 'card', 'card' => ['brand' => 'mastercard', 'last4' => '4444']]]);

        $snap = $this->stripe()->fetchSubscription('sub_1');

        $posts = array_values(array_filter($this->requests, fn ($r) => $r['method'] === 'POST'));
        $this->assertCount(1, $posts);
        $this->assertSame('pm_9', $posts[0]['params']['default_payment_method']);
        $this->assertSame(['active', 'pm_9', 'Mastercard •••• 4444', 'cus_1'], [$snap->status, $snap->paymentMethodId, $snap->paymentMethodLabel, $snap->customerReference]);
    }

    public function test_setting_up_snapshot_carries_the_approval(): void
    {
        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription(['default_payment_method' => null,
            'pending_setup_intent' => ['id' => 'seti_1', 'status' => 'requires_payment_method', 'client_secret' => 'seti_1_secret']]);

        $snap = $this->stripe()->fetchSubscription('sub_1');

        $this->assertSame('setting_up', $snap->status);
        $this->assertSame(['stripe_setup_intent', 'seti_1', 'seti_1_secret', 'pk_test_x'],
            [$snap->approval?->type, $snap->approval?->reference, $snap->approval?->clientConfig['client_secret'], $snap->approval?->clientConfig['publishable_key']]);
    }

    public function test_a_card_still_waiting_for_its_mandate_is_not_reported_on(): void
    {
        // An Indian card: the card is on the subscription, but its e-mandate (the setup intent) still needs the customer
        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription(['status' => 'trialing', 'default_payment_method' => 'pm_9',
            'pending_setup_intent' => ['id' => 'seti_1', 'status' => 'requires_action', 'payment_method' => 'pm_9', 'client_secret' => 'seti_1_secret']]);

        $snap = $this->stripe()->fetchSubscription('sub_1');

        $this->assertSame('setting_up', $snap->status);
        $this->assertSame(['stripe_setup_intent', 'seti_1_secret'], [$snap->approval?->type, $snap->approval?->clientConfig['client_secret']]);
    }

    public function test_latest_paid_cycle_invoice_is_reported_as_latest_charge(): void
    {
        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription(['status' => 'active', 'latest_invoice' => $this->cycleInvoice()]);

        $snap = $this->stripe()->fetchSubscription('sub_1');

        $this->assertSame(['in_123', 49900, 'USD', 1_798_761_600], [$snap->latestChargeId, $snap->latestChargeAmountMinor, $snap->latestChargeCurrency, $snap->latestChargePeriodEnd]);
    }

    public function test_client_pins_the_api_version(): void
    {
        $this->api['GET /v1/subscriptions/sub_1'] = $this->subscription();

        $this->stripe()->fetchSubscription('sub_1');

        $version = collect($this->requests[0]['headers'])->first(fn ($h) => str_starts_with(strtolower($h), 'stripe-version:'));
        $this->assertSame('Stripe-Version: '.ApiVersion::CURRENT, $version);
    }

    public function test_payment_events_still_parse(): void
    {
        $events = $this->stripe()->parseWebhook(['type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_1', 'amount_received' => 100, 'currency' => 'usd']]]);
        $this->assertInstanceOf(PaymentEvent::class, $events[0]);
    }
}
