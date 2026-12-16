<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Plugins\Payment\Gateways;

use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeRequest;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\MethodEvent;
use App\Plugins\Payment\Dto\SetupOptions;
use App\Plugins\Payment\Gateways\RazorpayGateway;
use Razorpay\Api\Api;
use Tests\TestCase;

class RazorpayRecurringTest extends TestCase
{
    /** @var list<array{string, array<mixed>}> "order.create" => params, in call order */
    public array $calls = [];

    /** @var array<string, \Closure> "order.create" => fn(array ...$args) => array answer */
    public array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->answers = [
            'customer.create' => fn (array $p): array => ['id' => 'cust_1'] + $p,
            'order.create' => fn (array $p): array => ['id' => 'order_1', 'status' => 'created'] + array_diff_key($p, ['customer_id' => 1]), // as Razorpay: no customer_id echoed
            'payment.createRecurring' => fn (array $p): array => ['razorpay_payment_id' => 'pay_1', 'razorpay_order_id' => $p['order_id']],
        ];
    }

    /** An SDK entity: array access, property access and toArray(). */
    public static function entity(array $data): object
    {
        return new class($data) implements \ArrayAccess
        {
            public function __construct(private array $data)
            {
            }

            public function offsetExists(mixed $k): bool
            {
                return isset($this->data[$k]);
            }

            public function offsetGet(mixed $k): mixed
            {
                return $this->data[$k] ?? null;
            }

            public function offsetSet(mixed $k, mixed $v): void
            {
                $this->data[$k] = $v;
            }

            public function offsetUnset(mixed $k): void
            {
                unset($this->data[$k]);
            }

            public function __get(string $k): mixed
            {
                return is_array($this->data[$k] ?? null) ? RazorpayRecurringTest::entity($this->data[$k]) : ($this->data[$k] ?? null);
            }

            public function toArray(): array
            {
                return $this->data;
            }
        };
    }

    private function gateway(): RazorpayGateway
    {
        return new RazorpayGateway('rzp_test_key', 'secret', 'Billing', 'whsec', new RecordingApi($this));
    }

    private function request(int $amount = 118000, int $max = 500000, string $currency = 'INR'): ChargeRequest
    {
        return new ChargeRequest('att_key_1', 'cust_1', 'token_1', $amount, $currency, 'Renewal INV-9',
            ['attempt_key' => 'att_key_1', 'mandate_max_minor' => $max, 'email' => 'asha@example.com', 'contact' => '9876543210']);
    }

    /** @return list<array<mixed>> params of every call to $name */
    private function callsTo(string $name): array
    {
        return array_values(array_map(fn (array $c): array => $c[1], array_filter($this->calls, fn (array $c): bool => $c[0] === $name)));
    }

    private function purchase(bool $save, string $currency = 'INR', float $amount = 2399.0): \App\Plugins\Payment\Dto\PaymentRequest
    {
        return new \App\Plugins\Payment\Dto\PaymentRequest($amount, $currency, 'INV-1', new Customer('Asha Rao', 'asha@example.com', '9876543210'), 'Invoice INV-1', null, ['invoice_id' => 1], saveForFutureUse: $save);
    }

    public function test_purchase_with_auto_renewal_is_also_the_mandate_registration(): void
    {
        $session = $this->gateway()->createPayment($this->purchase(true));

        $order = $this->callsTo('order.create')[0];
        $this->assertSame([239900, 'cust_1'], [$order['amount'], $order['customer_id']]);
        $this->assertSame([1500000, 'as_presented'], [$order['token']['max_amount'], $order['token']['frequency']]); // ₹15,000 floor (3× = ₹7,197)
        $this->assertSame(['cust_1', '1'], [$session->clientConfig['customer_id'], $session->clientConfig['recurring']]);
    }

    public function test_large_purchase_mandate_is_three_times_capped_at_the_card_limit(): void
    {
        $this->gateway()->createPayment($this->purchase(true, amount: 500000.0));

        $this->assertSame(100000000, $this->callsTo('order.create')[0]['token']['max_amount']);
    }

    public function test_purchase_without_auto_renewal_or_not_in_rupees_is_a_plain_payment(): void
    {
        $plain = $this->gateway()->createPayment($this->purchase(false));
        $usd = $this->gateway()->createPayment($this->purchase(true, 'USD'));

        foreach ($this->callsTo('order.create') as $order) {
            $this->assertArrayNotHasKey('token', $order);
        }
        $this->assertArrayNotHasKey('recurring', $plain->clientConfig);
        $this->assertArrayNotHasKey('recurring', $usd->clientConfig);
        $this->assertSame([], $this->callsTo('customer.create'));
    }

    public function test_reopening_a_mandate_purchase_keeps_it_recurring(): void
    {
        $this->answers['order.toArray'] = fn (): array => ['id' => 'order_9', 'notes' => ['mandate_customer' => 'cust_9']]; // Razorpay returns no customer_id on orders

        $session = $this->gateway()->resumePayment('order_9', $this->purchase(true));

        $this->assertSame(['cust_9', '1'], [$session->clientConfig['customer_id'], $session->clientConfig['recurring']]);
    }

    public function test_setup_caps_the_mandate_maximum_at_razorpays_limit_for_the_method(): void
    {
        foreach (['card' => 100000000, 'upi' => 2500000, 'emandate' => 1000000000] as $method => $limit) {
            $this->gateway()->startMethodSetup(new Customer('Asha Rao', 'asha@example.com', '9876543210'), 'cust_1',
                new SetupOptions('INR', 1_000_000_000, null, 'https://billing.test/payment-methods', ['method' => $method]));
        }

        $this->assertSame([100000000, 2500000, 1000000000], array_map(fn (array $o): int => $o['token']['max_amount'], $this->callsTo('order.create')));
    }

    public function test_setup_creates_order_with_token_max_amount_and_as_presented(): void
    {
        $session = $this->gateway()->startMethodSetup(new Customer('Asha Rao', 'asha@example.com', '9876543210'), null,
            new SetupOptions('INR', 500000, 12, 'https://billing.test/payment-methods', ['method' => 'card']));

        $order = $this->callsTo('order.create')[0];
        $this->assertSame(500000, $order['token']['max_amount']);
        $this->assertSame('as_presented', $order['token']['frequency']);
        $this->assertSame('card', $order['method']);
        $this->assertSame('cust_1', $order['customer_id']);
        $this->assertSame('INR', $order['currency']);
        $this->assertSame('order_1', $session->reference);
        $this->assertSame('1', $session->clientData['recurring']);
        $this->assertSame('cust_1', $session->clientData['customer_ref']);
        $this->assertSame('rzp_test_key', $session->clientData['key']);
    }

    public function test_charge_creates_order_with_receipt_key_then_recurring_payment_and_is_pending(): void
    {
        $result = $this->gateway()->charge($this->request());

        $order = $this->callsTo('order.create')[0];
        $this->assertSame('att_key_1', $order['receipt']);
        $this->assertSame(118000, $order['amount']);
        $this->assertSame('att_key_1', $order['notes']['attempt_key']);
        $payment = $this->callsTo('payment.createRecurring')[0];
        $this->assertSame('token_1', $payment['token']);
        $this->assertSame('order_1', $payment['order_id']);
        $this->assertSame('cust_1', $payment['customer_id']);
        $this->assertSame('1', $payment['recurring']);
        $this->assertSame(ChargeOutcome::Pending, $result->outcome);
        $this->assertSame('order_1', $result->gatewayRef);
    }

    public function test_amount_above_mandate_max_requires_action(): void
    {
        $result = $this->gateway()->charge($this->request(amount: 600000, max: 500000));

        $this->assertSame(ChargeOutcome::RequiresAction, $result->outcome);
        $this->assertSame('above_mandate_max', $result->reason);
        $this->assertSame([], $this->calls);
    }

    public function test_non_inr_requires_action_without_api_call(): void
    {
        $result = $this->gateway()->charge($this->request(currency: 'USD'));

        $this->assertSame(ChargeOutcome::RequiresAction, $result->outcome);
        $this->assertSame('currency', $result->reason);
        $this->assertSame([], $this->calls);
    }

    public function test_order_create_failure_is_technical_error(): void
    {
        $this->answers['order.create'] = fn (): never => throw new \Razorpay\Api\Errors\ServerError('Gateway down', 'SERVER_ERROR', 502);

        $this->assertSame(ChargeOutcome::TechnicalError, $this->gateway()->charge($this->request())->outcome);
    }

    public function test_recurring_payment_bad_request_is_declined(): void
    {
        $this->answers['payment.createRecurring'] = fn (): never => throw new \Razorpay\Api\Errors\BadRequestError('Token is not active', 'BAD_REQUEST_ERROR', 400);

        $result = $this->gateway()->charge($this->request());

        $this->assertSame(ChargeOutcome::Declined, $result->outcome);
        $this->assertSame('order_1', $result->gatewayRef);
    }

    public function test_fetch_captured_is_succeeded(): void
    {
        $this->answers['order.payments'] = fn (): array => ['items' => [['id' => 'pay_1', 'status' => 'captured', 'amount' => 118000, 'currency' => 'INR']]];

        $result = $this->gateway()->fetchCharge('att_key_1', 'order_1');

        $this->assertSame(ChargeOutcome::Succeeded, $result->outcome);
        $this->assertSame(118000, $result->amountMinor);
    }

    public function test_fetch_failed_mandate_cancelled_is_hard_decline(): void
    {
        $this->answers['order.payments'] = fn (): array => ['items' => [['id' => 'pay_1', 'status' => 'failed', 'error_code' => 'BAD_REQUEST_ERROR',
            'error_reason' => 'mandate_cancelled', 'error_description' => 'The mandate was cancelled by the customer']]];

        $result = $this->gateway()->fetchCharge('att_key_1', 'order_1');

        $this->assertSame(ChargeOutcome::Declined, $result->outcome);
        $this->assertTrue($result->hardDecline);
    }

    public function test_fetch_created_payment_is_pending(): void
    {
        $this->answers['order.payments'] = fn (): array => ['items' => [['id' => 'pay_1', 'status' => 'created']]];

        $this->assertSame(ChargeOutcome::Pending, $this->gateway()->fetchCharge('att_key_1', 'order_1')->outcome);
    }

    public function test_fetch_no_payment_is_unknown(): void
    {
        $this->answers['order.payments'] = fn (): array => ['items' => []];

        $this->assertSame(ChargeOutcome::Unknown, $this->gateway()->fetchCharge('att_key_1', 'order_1')->outcome);
    }

    public function test_saved_token_carries_an_identity_for_the_same_card_or_upi_id(): void
    {
        $this->answers['payment.toArray'] = fn (): array => ['id' => 'pay_1', 'token_id' => 'token_1', 'customer_id' => 'cust_1', 'method' => 'card'];
        $token = fn (array $extra): array => ['id' => 'token_1', 'method' => 'card', 'recurring_details' => ['status' => 'confirmed'], ...$extra];

        $this->answers['customer.toArray'] = fn (): array => $token(['card' => ['network' => 'Visa', 'last4' => '1111', 'expiry_month' => 4, 'expiry_year' => 2030]]);
        $card = $this->gateway()->completeMethodSetup('pay_1')->fingerprint;
        $this->answers['customer.toArray'] = fn (): array => $token(['method' => 'upi', 'vpa' => ['username' => 'asha', 'handle' => 'okhdfc']]);
        $upi = $this->gateway()->completeMethodSetup('pay_1')->fingerprint;
        $this->answers['customer.toArray'] = fn (): array => $token(['method' => 'emandate', 'bank' => 'HDFC']);
        $unknown = $this->gateway()->completeMethodSetup('pay_1')->fingerprint;

        $this->assertSame(['card:visa:1111:4/2030', 'upi:asha@okhdfc', null], [$card, $upi, $unknown]);
    }

    public function test_token_cancelled_webhook_is_method_invalidated(): void
    {
        $events = $this->gateway()->parseWebhook(['event' => 'token.cancelled', 'payload' => ['token' => ['entity' => ['id' => 'token_1', 'status' => 'cancelled']]]]);

        $this->assertEquals([new MethodEvent(MethodEvent::INVALIDATED, 'token_1', 'token.cancelled')], $events);
    }

    public function test_recurring_payment_captured_webhook_is_charge_result_with_attempt_key(): void
    {
        $events = $this->gateway()->parseWebhook(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_1', 'order_id' => 'order_1', 'status' => 'captured', 'amount' => 118000, 'currency' => 'INR', 'notes' => ['attempt_key' => 'att_key_1']]]]]);

        $this->assertCount(1, $events);
        $this->assertInstanceOf(ChargeResult::class, $events[0]);
        $this->assertSame(ChargeOutcome::Succeeded, $events[0]->outcome);
        $this->assertSame('att_key_1', $events[0]->raw['attempt_key']);
        $this->assertSame('order_1', $events[0]->gatewayRef);
    }

    public function test_capabilities_are_inr_async_with_lead_time(): void
    {
        $caps = $this->gateway()->recurringCapabilities();

        $this->assertSame(['INR'], $caps->currencies);
        $this->assertTrue($caps->asyncCharges);
        $this->assertSame(48, $caps->chargeLeadHours);
        $this->assertSame(1500000, $caps->approvalLimitMinor);
        $this->assertSame(72, $caps->actionExpiryHours);
    }
}

/** Razorpay Api stand-in: `$api->order->create([...])` records "order.create" and answers from the test. */
class RecordingApi extends Api
{
    public object $customer;

    public object $order;

    public object $payment;

    public function __construct(RazorpayRecurringTest $test)
    {
        $this->customer = new RecordingResource($test, 'customer');
        $this->order = new RecordingResource($test, 'order');
        $this->payment = new RecordingResource($test, 'payment');
    }
}

class RecordingResource
{
    public function __construct(private RazorpayRecurringTest $test, private string $name)
    {
    }

    /** fetch() returns a resource of the same name so `order->fetch(id)->payments()` works. */
    public function __call(string $method, array $args): mixed
    {
        $key = "$this->name.$method";
        $this->test->calls[] = [$key, $args[0] ?? []];
        if ($method === 'fetch' || $method === 'tokens') {
            return $this;
        }
        $answer = $this->test->answers[$key] ?? fn (): array => [];
        if ($method === 'toArray') {
            return $answer(...$args); // the SDK's toArray() gives a plain array
        }

        return RazorpayRecurringTest::entity($answer(...$args));
    }
}
