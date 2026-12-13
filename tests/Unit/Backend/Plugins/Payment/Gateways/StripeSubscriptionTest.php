<?php

namespace Tests\Unit\Backend\Plugins\Payment\Gateways;

use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\SubscriptionRequest;
use App\Plugins\Payment\Gateways\StripeGateway;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Tests\TestCase;

class StripeSubscriptionTest extends TestCase
{
    /** @var array<string, array<mixed>> "POST /v1/subscriptions" => body; a body with '__status' is answered with that status */
    private array $api = [];

    /** @var list<array{method: string, url: string, params: array<mixed>, headers: array<mixed>}> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        ApiRequestor::setHttpClient(new class($test) implements ClientInterface
        {
            public function __construct(private StripeSubscriptionTest $test)
            {
            }

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return $this->test->answer(strtoupper($method), (string) parse_url($absUrl, PHP_URL_PATH), (array) $params, (array) $headers);
            }
        });
        $this->api = [
            'POST /v1/customers' => ['id' => 'cus_new', 'object' => 'customer'],
            'GET /v1/prices' => ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/prices'],
            'POST /v1/products' => ['id' => 'prod_1', 'object' => 'product'],
            'POST /v1/prices' => ['id' => 'price_new', 'object' => 'price'],
            'POST /v1/subscriptions' => ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'trialing', 'trial_end' => 1_800_000_000, 'pending_setup_intent' => null,
                'default_payment_method' => ['id' => 'pm_x', 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']]],
        ];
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
        $body = $this->api["$method $path"] ?? ['__status' => 404, 'error' => ['type' => 'invalid_request_error', 'message' => "No fake for $method $path"]];
        $status = $body['__status'] ?? 200;
        unset($body['__status']);

        return [json_encode($body), $status, []];
    }

    private function stripe(): StripeGateway
    {
        return new StripeGateway('sk_test_x', 'pk_test_x');
    }

    private function request(?string $paymentMethod = null, ?Customer $customer = null, int $months = 12): SubscriptionRequest
    {
        return new SubscriptionRequest(118000, 'INR', $months, 'Helpdesk Pro', $paymentMethod, metadata: ['auto_renewal_id' => 7, 'order_id' => 9],
            firstChargeAt: 1_800_000_000, customer: $customer, priceKey: 'ar_9_inr_118000_'.$months.'m');
    }

    private function customer(): Customer
    {
        return new Customer('Asha Rao', 'asha@example.com', null, '1 MG Road', 'Bengaluru', 'KA', '560001', 'IN');
    }

    /** @return array<mixed> params of the one request to "METHOD path" */
    private function sent(string $key): array
    {
        $found = array_values(array_filter($this->requests, fn (array $r): bool => "{$r['method']} {$r['url']}" === $key));
        $this->assertCount(1, $found, "Expected one $key");

        return $found[0]['params'];
    }

    public function test_without_saved_card_returns_setup_intent_approval(): void
    {
        $this->api['POST /v1/subscriptions']['pending_setup_intent'] = ['id' => 'seti_1', 'object' => 'setup_intent', 'client_secret' => 'seti_1_secret', 'status' => 'requires_payment_method'];

        $r = $this->stripe()->createSubscription($this->request(customer: $this->customer()));

        $this->assertSame('stripe_setup_intent', $r->approval?->type);
        $this->assertSame('seti_1', $r->approval->reference);
        $this->assertSame(['client_secret' => 'seti_1_secret', 'publishable_key' => 'pk_test_x'], $r->approval->clientConfig);
        $this->assertSame(1_800_000_000, $r->currentPeriodEnd);
        $this->assertSame('cus_new', $r->customerReference);
        $this->assertSame('price_new', $r->priceReference);

        $customer = $this->sent('POST /v1/customers');
        $this->assertSame('Asha Rao', $customer['name']);
        $this->assertSame('IN', $customer['address']['country']);

        $sub = $this->sent('POST /v1/subscriptions');
        $this->assertSame(1_800_000_000, $sub['trial_end']);
        $this->assertSame('default_incomplete', $sub['payment_behavior']);
        $this->assertSame('none', $sub['proration_behavior']);
        $this->assertSame('on_subscription', $sub['payment_settings']['save_default_payment_method']);
        $this->assertSame(['card'], $sub['payment_settings']['payment_method_types']);
        $this->assertSame('cus_new', $sub['customer']);
        $this->assertArrayNotHasKey('default_payment_method', $sub);
        $this->assertSame('7', $sub['metadata']['auto_renewal_id']);
    }

    public function test_saved_card_from_purchase_needs_no_approval(): void
    {
        $this->api['GET /v1/payment_intents/pi_1'] = ['id' => 'pi_1', 'object' => 'payment_intent', 'customer' => 'cus_9', 'payment_method' => 'pm_x'];

        $r = $this->stripe()->createSubscription($this->request('pi_1'));

        $this->assertNull($r->approval);
        $this->assertSame('cus_9', $r->customerReference);
        $sub = $this->sent('POST /v1/subscriptions');
        $this->assertSame('cus_9', $sub['customer']);
        $this->assertSame('pm_x', $sub['default_payment_method']);
        $this->assertTrue((bool) $sub['off_session']);
        $this->assertSame(['pending_setup_intent', 'default_payment_method'], $sub['expand']);
        $this->assertSame('Visa •••• 4242', $r->paymentMethodLabel); // shown on the order page straight away
        // The purchase already set the card up for later charges: no second setup step for the customer to approve
        // (default_incomplete would open a pending SetupIntent even so)
        $this->assertSame('allow_incomplete', $sub['payment_behavior']);
        $this->assertNotContains('POST /v1/customers', array_map(fn ($r) => "{$r['method']} {$r['url']}", $this->requests));
    }

    public function test_a_returning_customers_card_is_billed_on_the_customer_it_was_saved_to(): void
    {
        // An earlier auto-renewal left cus_old; this purchase saved its card to cus_9. Stripe refuses a card on a customer it isn't attached to.
        $this->api['GET /v1/payment_intents/pi_1'] = ['id' => 'pi_1', 'object' => 'payment_intent', 'customer' => 'cus_9', 'payment_method' => 'pm_x'];
        $request = new SubscriptionRequest(118000, 'INR', 12, 'Helpdesk Pro', 'pi_1', metadata: ['auto_renewal_id' => 7, 'order_id' => 9],
            firstChargeAt: 1_800_000_000, customerReference: 'cus_old', priceKey: 'ar_9_inr_118000_12m');

        $r = $this->stripe()->createSubscription($request);

        $this->assertSame('cus_9', $r->customerReference);
        $sub = $this->sent('POST /v1/subscriptions');
        $this->assertSame('cus_9', $sub['customer']);
        $this->assertSame('pm_x', $sub['default_payment_method']);
    }

    public function test_price_is_reused_by_lookup_key(): void
    {
        $this->api['GET /v1/prices']['data'] = [['id' => 'price_9', 'object' => 'price', 'lookup_key' => 'ar_9_inr_118000_12m']];

        $r = $this->stripe()->createSubscription($this->request(customer: $this->customer()));

        $this->assertSame('price_9', $r->priceReference);
        $this->assertSame(['ar_9_inr_118000_12m'], $this->sent('GET /v1/prices')['lookup_keys']);
        $this->assertNotContains('POST /v1/prices', array_map(fn ($r) => "{$r['method']} {$r['url']}", $this->requests));
        $this->assertSame('price_9', $this->sent('POST /v1/subscriptions')['items'][0]['price']);
    }

    public function test_two_and_three_year_and_quarterly_intervals(): void
    {
        foreach ([24 => ['year', 2], 36 => ['year', 3], 3 => ['month', 3]] as $months => [$interval, $count]) {
            $this->requests = [];
            $this->stripe()->createSubscription($this->request(customer: $this->customer(), months: $months));

            $price = $this->sent('POST /v1/prices');
            $this->assertSame($interval, $price['recurring']['interval'], "$months months");
            $this->assertSame($count, (int) $price['recurring']['interval_count'], "$months months");
            $this->assertSame('ar_9_inr_118000_'.$months.'m', $price['lookup_key']);
            $this->assertSame(118000, (int) $price['unit_amount']);
        }
    }

    public function test_cancel_twice_succeeds(): void
    {
        $this->api['DELETE /v1/subscriptions/sub_1'] = ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'canceled'];
        $this->assertSame('canceled', $this->stripe()->cancelSubscription('sub_1')->status);

        $this->api['DELETE /v1/subscriptions/sub_1'] = ['__status' => 404, 'error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such subscription']];
        $this->assertSame('canceled', $this->stripe()->cancelSubscription('sub_1')->status);
    }

    public function test_cancelling_an_already_cancelled_subscription_succeeds(): void
    {
        $this->api['DELETE /v1/subscriptions/sub_1'] = ['__status' => 400, 'error' => ['type' => 'invalid_request_error', 'message' => 'This subscription is already canceled']];
        $this->api['GET /v1/subscriptions/sub_1'] = ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'canceled'];

        $this->assertSame('canceled', $this->stripe()->cancelSubscription('sub_1')->status);
    }

    public function test_start_creates_a_setup_intent_for_the_customer(): void
    {
        $this->api['POST /v1/setup_intents'] = ['id' => 'seti_2', 'object' => 'setup_intent', 'client_secret' => 'seti_2_secret', 'status' => 'requires_payment_method'];

        $approval = $this->stripe()->startPaymentMethodChange('cus_9', null, ['auto_renewal_id' => 7]);

        $this->assertSame('stripe_setup_intent', $approval->type);
        $this->assertSame('seti_2', $approval->reference);
        $this->assertSame('cus_9', $approval->clientConfig['customer_reference']);
        $params = $this->sent('POST /v1/setup_intents');
        $this->assertSame('off_session', $params['usage']);
        $this->assertSame('cus_9', $params['customer']);
        $this->assertSame(['card'], $params['payment_method_types']);
    }

    public function test_complete_sets_default_and_pays_open_invoice_when_past_due(): void
    {
        $this->api['GET /v1/setup_intents/seti_2'] = ['id' => 'seti_2', 'object' => 'setup_intent', 'status' => 'succeeded', 'customer' => 'cus_9',
            'payment_method' => ['id' => 'pm_new', 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']]];
        $this->api['POST /v1/subscriptions/sub_1'] = ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'past_due',
            'latest_invoice' => ['id' => 'in_1', 'object' => 'invoice', 'status' => 'open']];
        $this->api['POST /v1/invoices/in_1/pay'] = ['id' => 'in_1', 'object' => 'invoice', 'status' => 'paid'];

        $info = $this->stripe()->completePaymentMethodChange('seti_2', 'sub_1');

        $this->assertSame('pm_new', $info->id);
        $this->assertSame('Visa •••• 4242', $info->label);
        $this->assertSame('cus_9', $info->customerReference);
        $this->assertSame('pm_new', $this->sent('POST /v1/subscriptions/sub_1')['default_payment_method']);
        $this->sent('POST /v1/invoices/in_1/pay');
    }

    public function test_complete_on_a_healthy_subscription_pays_nothing(): void
    {
        $this->api['GET /v1/setup_intents/seti_2'] = ['id' => 'seti_2', 'object' => 'setup_intent', 'status' => 'succeeded', 'customer' => 'cus_9',
            'payment_method' => ['id' => 'pm_new', 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']]];
        $this->api['POST /v1/subscriptions/sub_1'] = ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'trialing', 'latest_invoice' => null];

        $this->stripe()->completePaymentMethodChange('seti_2', 'sub_1');

        $this->assertNotContains('POST /v1/invoices/in_1/pay', array_map(fn ($r) => "{$r['method']} {$r['url']}", $this->requests));
    }

    public function test_complete_refuses_unfinished_setup(): void
    {
        $this->api['GET /v1/setup_intents/seti_2'] = ['id' => 'seti_2', 'object' => 'setup_intent', 'status' => 'requires_action', 'customer' => 'cus_9', 'payment_method' => null];

        $this->expectException(\App\Plugins\Payment\Exceptions\PaymentException::class);
        $this->expectExceptionMessage('card setup is not finished');
        $this->stripe()->completePaymentMethodChange('seti_2', 'sub_1');
    }

    /** @return array<mixed> */
    private function trialingSubscription(int $unitAmount): array
    {
        return ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'trialing',
            'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => 'price_old', 'object' => 'price', 'unit_amount' => $unitAmount]]]]];
    }

    public function test_reprice_during_trial_updates_item_without_cancel(): void
    {
        $this->api['GET /v1/subscriptions/sub_1'] = $this->trialingSubscription(100000);
        $this->api['POST /v1/subscriptions/sub_1'] = ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'trialing'];

        $r = $this->stripe()->updateSubscriptionPrice('sub_1', $this->request());

        $this->assertSame('trialing', $r->status);
        $update = $this->sent('POST /v1/subscriptions/sub_1');
        $this->assertSame([['id' => 'si_1', 'price' => 'price_new']], $update['items']);
        $this->assertSame('none', $update['proration_behavior']);
        $this->assertNotContains('DELETE /v1/subscriptions/sub_1', array_map(fn ($r) => "{$r['method']} {$r['url']}", $this->requests));
    }

    public function test_reprice_with_same_price_does_nothing(): void
    {
        $this->api['GET /v1/subscriptions/sub_1'] = $this->trialingSubscription(118000);

        $r = $this->stripe()->updateSubscriptionPrice('sub_1', $this->request());

        $this->assertSame(['GET /v1/subscriptions/sub_1'], array_map(fn ($r) => "{$r['method']} {$r['url']}", $this->requests));
        // Already at that price is done, not "can't change yet" (which would ask the customer to approve a new subscription).
        $this->assertNotNull($r->priceReference);
    }
}
