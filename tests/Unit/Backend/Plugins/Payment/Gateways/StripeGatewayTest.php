<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Plugins\Payment\Gateways;

use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\PaymentRequest;
use App\Plugins\Payment\Gateways\StripeGateway;
use PHPUnit\Framework\TestCase;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;

class StripeGatewayTest extends TestCase
{
    private function gateway(): StripeGateway
    {
        return new StripeGateway('sk_test_fake123');
    }

    /**
     * Fake Stripe that keeps its real idempotency rule: a key reused with the same params
     * replays the first object, with different params it is rejected.
     */
    private function fakeStripe(): ClientInterface
    {
        return new class implements ClientInterface
        {
            /** @var array<string, array{params: string, body: string}> */
            public array $seen = [];

            /** @var list<string> */
            public array $customers = [];

            /** @var list<array<mixed>> PaymentIntent create params, as sent */
            public array $intents = [];

            /** @var list<string> PaymentIntents Stripe has since cancelled (it does after 10 failed attempts) */
            public array $cancelled = [];

            private int $next = 0;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $key = '';
                foreach ($headers as $header) {
                    if (str_starts_with(strtolower($header), 'idempotency-key:')) {
                        $key = trim(substr($header, 16));
                    }
                }

                $sent = json_encode($params);
                if ($key !== '' && isset($this->seen[$key])) {
                    if ($this->seen[$key]['params'] !== $sent) {
                        return [json_encode(['error' => ['type' => 'idempotency_error',
                            'message' => 'Keys for idempotent requests can only be used with the same parameters they were first used with.']]), 400, []];
                    }

                    // As Stripe: the original response again, as it was then, marked as a replay
                    return [$this->seen[$key]['body'], 200, ['Idempotent-Replayed' => 'true']];
                }

                // Retrieving an intent gives its status now
                if ($method === 'get' && preg_match('#/payment_intents/(pi_\d+)#', $absUrl, $m)) {
                    return [json_encode(['id' => $m[1], 'object' => 'payment_intent', 'client_secret' => 'secret',
                        'status' => in_array($m[1], $this->cancelled, true) ? 'canceled' : 'requires_payment_method']), 200, []];
                }

                $this->next++;
                if (str_contains($absUrl, '/payment_intents')) {
                    $this->intents[] = $params;
                }
                $body = str_contains($absUrl, '/customers')
                    ? json_encode(['id' => 'cus_'.$this->next, 'object' => 'customer'])
                    : json_encode(['id' => 'pi_'.$this->next, 'object' => 'payment_intent', 'client_secret' => 'secret_'.$this->next, 'status' => 'requires_payment_method', 'customer' => $params['customer'] ?? null]);
                if (str_contains($absUrl, '/customers')) {
                    $this->customers[] = json_decode($body, associative: true)['id'];
                }

                if ($key !== '') {
                    $this->seen[$key] = ['params' => $sent, 'body' => $body];
                }

                return [$body, 200, []];
            }
        };
    }

    private function cardRequest(string $line1): PaymentRequest
    {
        return new PaymentRequest(
            amount: 46999.0,
            currency: 'EUR',
            reference: '35386220',
            customer: new Customer(name: 'Jane Doe', email: 'jane@example.com', line1: $line1, city: 'Chennai', postalCode: '600001', country: 'IN'),
            description: 'Payment for Invoice No - 35386220',
            metadata: ['invoice_id' => 1, 'user_id' => 2, 'credit_applied' => 0],
            saveForFutureUse: true,
        );
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        parent::tearDown();
    }

    public function test_dynamic_payment_methods_let_stripe_choose_the_methods(): void
    {
        $stripe = $this->fakeStripe();
        ApiRequestor::setHttpClient($stripe);

        (new StripeGateway('sk_test_x', 'pk_test_x', '', dynamicPaymentMethods: true))->createCardPayment($this->cardRequest('1 Main St'));

        $sent = $stripe->intents[0];
        $this->assertTrue(filter_var($sent['automatic_payment_methods']['enabled'], FILTER_VALIDATE_BOOLEAN));
        $this->assertArrayNotHasKey('payment_method_types', $sent);
        $this->assertSame('off_session', $sent['setup_future_usage']); // card still saved for auto-renewal
    }

    public function test_card_saved_at_checkout_asks_for_an_india_mandate_of_twice_the_payment(): void
    {
        $stripe = $this->fakeStripe();
        ApiRequestor::setHttpClient($stripe);

        $this->gateway()->createCardPayment($this->cardRequest('1 Main St'));

        $mandate = $stripe->intents[0]['payment_method_options']['card']['mandate_options'];
        $this->assertSame([2 * 4699900, 'maximum', 'sporadic', ['india']],
            [(int) $mandate['amount'], $mandate['amount_type'], $mandate['interval'], $mandate['supported_types']]);
        $this->assertArrayNotHasKey('currency', $mandate); // a PaymentIntent's mandate takes the payment's currency; Stripe rejects the param
    }

    public function test_without_dynamic_payment_methods_only_cards_are_offered(): void
    {
        $stripe = $this->fakeStripe();
        ApiRequestor::setHttpClient($stripe);

        $this->gateway()->createCardPayment($this->cardRequest('1 Main St'));

        $this->assertSame(['card'], $stripe->intents[0]['payment_method_types']);
        $this->assertArrayNotHasKey('automatic_payment_methods', $stripe->intents[0]);
    }

    public function test_paying_again_for_the_same_invoice_reuses_the_intent_and_customer(): void
    {
        $stripe = $this->fakeStripe();
        ApiRequestor::setHttpClient($stripe);

        $first = $this->gateway()->createCardPayment($this->cardRequest('1 Main St'));
        $second = $this->gateway()->createCardPayment($this->cardRequest('1 Main St'));

        $this->assertSame($first->id, $second->id);
        $this->assertCount(1, $stripe->customers, 'a repeat Pay click must not create another Stripe customer');
    }

    public function test_changed_customer_details_get_a_new_intent_instead_of_an_idempotency_error(): void
    {
        ApiRequestor::setHttpClient($this->fakeStripe());

        $first = $this->gateway()->createCardPayment($this->cardRequest('1 Main St'));
        $afterProfileEdit = $this->gateway()->createCardPayment($this->cardRequest('2 New Road'));

        $this->assertNotSame($first->id, $afterProfileEdit->id);
    }

    public function test_an_intent_stripe_cancelled_is_replaced_so_the_invoice_can_still_be_paid(): void
    {
        $stripe = $this->fakeStripe();
        ApiRequestor::setHttpClient($stripe);

        $first = $this->gateway()->createCardPayment($this->cardRequest('1 Main St'));
        $stripe->cancelled[] = $first->id; // ten declined cards later, Stripe cancels it

        $again = $this->gateway()->createCardPayment($this->cardRequest('1 Main St'));

        $this->assertNotSame($first->id, $again->id);
        $this->assertSame('requires_payment_method', $again->clientConfig['status']);
    }
}
