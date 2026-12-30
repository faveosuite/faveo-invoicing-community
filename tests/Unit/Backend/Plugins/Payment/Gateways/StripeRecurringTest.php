<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Plugins\Payment\Gateways;

use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeRequest;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\SetupOptions;
use App\Plugins\Payment\Gateways\StripeGateway;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Tests\TestCase;

class StripeRecurringTest extends TestCase
{
    /** @var array<string, array<mixed>|\Throwable> "POST /v1/payment_intents" => body (or an exception to throw) */
    private array $api = [];

    /** @var list<array{method: string, url: string, params: array<mixed>, headers: array<mixed>}> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        ApiRequestor::setHttpClient(new class($test) implements ClientInterface
        {
            public function __construct(private StripeRecurringTest $test)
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
        $body = $this->api["$method $path"] ?? ['__status' => 404, 'error' => ['type' => 'invalid_request_error', 'message' => "No fake for $method $path"]];
        if ($body instanceof \Throwable) {
            throw $body;
        }
        $status = $body['__status'] ?? 200;
        unset($body['__status']);

        return [json_encode($body), $status, ['request-id' => 'req_test1']];
    }

    private function stripe(): StripeGateway
    {
        return new StripeGateway('sk_test_x', 'pk_test_x');
    }

    private function request(): ChargeRequest
    {
        return new ChargeRequest('att_key_1', 'cus_1', 'pm_1', 118000, 'USD', 'Renewal INV-9', ['attempt_key' => 'att_key_1']);
    }

    private function intent(string $status, array $extra = []): array
    {
        return ['id' => 'pi_1', 'object' => 'payment_intent', 'status' => $status, 'amount' => 118000, 'currency' => 'usd', 'client_secret' => 'pi_1_secret', ...$extra];
    }

    /** @return array{params: array<mixed>, headers: array<mixed>} */
    private function sent(string $key): array
    {
        $found = array_values(array_filter($this->requests, fn (array $r): bool => "{$r['method']} {$r['url']}" === $key));
        $this->assertNotEmpty($found, "Expected $key");

        return ['params' => $found[0]['params'], 'headers' => $found[0]['headers']];
    }

    private function decline(string $declineCode, ?string $advice = null): array
    {
        return ['__status' => 402, 'error' => array_filter(['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => $declineCode,
            'advice_code' => $advice, 'message' => 'Your card was declined.', 'payment_intent' => $this->intent('requires_payment_method')])];
    }

    public function test_charge_sends_off_session_confirm_and_idempotency_key(): void
    {
        $this->api['POST /v1/payment_intents'] = $this->intent('succeeded');

        $this->stripe()->charge($this->request());

        $sent = $this->sent('POST /v1/payment_intents');
        $this->assertSame('true', (string) $sent['params']['off_session']);
        $this->assertSame('true', (string) $sent['params']['confirm']);
        $this->assertSame('cus_1', $sent['params']['customer']);
        $this->assertSame('pm_1', $sent['params']['payment_method']);
        $this->assertSame('118000', (string) $sent['params']['amount']);
        $this->assertSame('att_key_1', $sent['params']['metadata']['attempt_key']);
        $this->assertContains('Idempotency-Key: att_key_1', $sent['headers']);
    }

    public function test_charge_maps_succeeded(): void
    {
        $this->api['POST /v1/payment_intents'] = $this->intent('succeeded');

        $result = $this->stripe()->charge($this->request());

        $this->assertSame(ChargeOutcome::Succeeded, $result->outcome);
        $this->assertSame('pi_1', $result->gatewayRef);
        $this->assertSame(118000, $result->amountMinor);
        $this->assertSame('USD', $result->currency);
    }

    public function test_authentication_required_maps_requires_action_with_client_secret(): void
    {
        $this->api['POST /v1/payment_intents'] = ['__status' => 402, 'error' => ['type' => 'card_error', 'code' => 'authentication_required',
            'decline_code' => 'authentication_required', 'message' => 'Authentication required.', 'payment_intent' => $this->intent('requires_payment_method')]];

        $result = $this->stripe()->charge($this->request());

        $this->assertSame(ChargeOutcome::RequiresAction, $result->outcome);
        $this->assertSame('pi_1', $result->gatewayRef);
        $this->assertSame('pi_1_secret', $result->raw['client_secret']);
    }

    public function test_expired_card_is_hard_decline(): void
    {
        $this->api['POST /v1/payment_intents'] = $this->decline('expired_card');

        $result = $this->stripe()->charge($this->request());

        $this->assertSame(ChargeOutcome::Declined, $result->outcome);
        $this->assertTrue($result->hardDecline);
        $this->assertSame('expired_card', $result->declineCode);
    }

    public function test_the_reason_leaves_out_stripes_request_id(): void
    {
        $this->api['POST /v1/payment_intents'] = ['__status' => 402, 'error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.']];
        $this->assertSame('Your card was declined.', $this->stripe()->charge($this->request())->reason);
        $this->assertContains('Stripe-Version: '.StripeGateway::API_VERSION, $this->requests[0]['headers']);
    }

    public function test_do_not_try_again_advice_is_hard_decline(): void
    {
        $this->api['POST /v1/payment_intents'] = $this->decline('generic_decline', 'do_not_try_again');

        $this->assertTrue($this->stripe()->charge($this->request())->hardDecline);
    }

    public function test_insufficient_funds_is_soft_decline(): void
    {
        $this->api['POST /v1/payment_intents'] = $this->decline('insufficient_funds');

        $result = $this->stripe()->charge($this->request());

        $this->assertSame(ChargeOutcome::Declined, $result->outcome);
        $this->assertFalse($result->hardDecline);
    }

    public function test_connection_error_is_technical_error(): void
    {
        $this->api['POST /v1/payment_intents'] = ApiConnectionException::factory('Could not connect to Stripe (Network error [errno 7]: Failed to connect)');

        $this->assertSame(ChargeOutcome::TechnicalError, $this->stripe()->charge($this->request())->outcome);
    }

    public function test_timeout_is_unknown(): void
    {
        $this->api['POST /v1/payment_intents'] = ApiConnectionException::factory('Could not connect to Stripe (Network error [errno 28]: Operation timed out)');

        $this->assertSame(ChargeOutcome::Unknown, $this->stripe()->charge($this->request())->outcome);
    }

    public function test_processing_is_pending(): void
    {
        $this->api['POST /v1/payment_intents'] = $this->intent('processing');

        $this->assertSame(ChargeOutcome::Pending, $this->stripe()->charge($this->request())->outcome);
    }

    public function test_setup_creates_customer_and_off_session_setup_intent(): void
    {
        $this->api['POST /v1/customers'] = ['id' => 'cus_new', 'object' => 'customer'];
        $this->api['POST /v1/setup_intents'] = ['id' => 'seti_1', 'object' => 'setup_intent', 'client_secret' => 'seti_1_secret', 'status' => 'requires_payment_method'];

        $session = $this->stripe()->startMethodSetup(new Customer('Asha Rao', 'asha@example.com', null, '1 MG Road', 'Bengaluru', 'KA', '560001', 'IN'),
            null, new SetupOptions('USD', null, 12, 'https://billing.test/payment-methods'));

        $this->assertSame('seti_1', $session->reference);
        $this->assertSame('seti_1_secret', $session->clientData['client_secret']);
        $this->assertSame('cus_new', $session->clientData['customer_ref']);
        $this->assertSame('off_session', $this->sent('POST /v1/setup_intents')['params']['usage']);
    }

    public function test_indian_card_not_off_session_capable(): void
    {
        $this->api['GET /v1/setup_intents/seti_1'] = ['id' => 'seti_1', 'object' => 'setup_intent', 'status' => 'succeeded', 'customer' => 'cus_1',
            'payment_method' => ['id' => 'pm_in', 'object' => 'payment_method', 'type' => 'card',
                'card' => ['brand' => 'visa', 'last4' => '1111', 'exp_month' => 4, 'exp_year' => 2030, 'country' => 'IN']]];

        $method = $this->stripe()->completeMethodSetup('seti_1');

        $this->assertSame('pm_in', $method->methodRef);
        $this->assertSame('cus_1', $method->customerRef);
        $this->assertSame('1111', $method->last4);
        $this->assertSame(2030, $method->expYear);
        $this->assertFalse($method->offSessionCapable);
    }

    public function test_international_card_is_off_session_capable(): void
    {
        $this->api['GET /v1/setup_intents/seti_1'] = ['id' => 'seti_1', 'object' => 'setup_intent', 'status' => 'succeeded', 'customer' => 'cus_1',
            'payment_method' => ['id' => 'pm_us', 'object' => 'payment_method', 'type' => 'card',
                'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 4, 'exp_year' => 2030, 'country' => 'US', 'fingerprint' => 'fp_4242']]];

        $method = $this->stripe()->completeMethodSetup('seti_1');

        $this->assertTrue($method->offSessionCapable);
        $this->assertSame('fp_4242', $method->fingerprint);
    }

    public function test_fetch_charge_without_reference_finds_the_charge_by_its_attempt_key(): void
    {
        $this->api['GET /v1/payment_intents'] = ['object' => 'list', 'has_more' => false, 'data' => [
            $this->intent('requires_payment_method', ['id' => 'pi_other', 'metadata' => ['attempt_key' => 'att_other']]),
            $this->intent('succeeded', ['metadata' => ['attempt_key' => 'att_key_1']]),
        ]];

        $result = $this->stripe()->fetchCharge('att_key_1', null);

        $this->assertSame([ChargeOutcome::Succeeded, 'pi_1'], [$result->outcome, $result->gatewayRef]);
    }

    public function test_fetch_charge_without_reference_not_found_stays_unknown(): void
    {
        $this->api['GET /v1/payment_intents'] = ['object' => 'list', 'has_more' => false, 'data' => []];

        $this->assertSame(ChargeOutcome::Unknown, $this->stripe()->fetchCharge('att_key_1', null)->outcome);
    }

    public function test_fetch_charge_maps_intent_status(): void
    {
        $this->api['GET /v1/payment_intents/pi_1'] = $this->intent('succeeded');

        $this->assertSame(ChargeOutcome::Succeeded, $this->stripe()->fetchCharge('att_key_1', 'pi_1')->outcome);
    }

    public function test_billing_charge_webhook_is_a_charge_result_with_attempt_key(): void
    {
        $events = $this->stripe()->parseWebhook(['type' => 'payment_intent.succeeded', 'data' => ['object' => $this->intent('succeeded', ['metadata' => ['attempt_key' => 'att_key_1']])]]);

        $this->assertCount(1, $events);
        $this->assertInstanceOf(\App\Plugins\Payment\Dto\ChargeResult::class, $events[0]);
        $this->assertSame(ChargeOutcome::Succeeded, $events[0]->outcome);
        $this->assertSame('att_key_1', $events[0]->raw['attempt_key']);
    }

    public function test_billing_charge_failure_webhook_is_declined(): void
    {
        $events = $this->stripe()->parseWebhook(['type' => 'payment_intent.payment_failed', 'data' => ['object' => $this->intent('requires_payment_method',
            ['metadata' => ['attempt_key' => 'att_key_1'], 'last_payment_error' => ['decline_code' => 'expired_card']])]]);

        $this->assertSame(ChargeOutcome::Declined, $events[0]->outcome);
        $this->assertTrue($events[0]->hardDecline);
    }

    public function test_checkout_payment_webhook_is_still_a_payment_event(): void
    {
        $events = $this->stripe()->parseWebhook(['type' => 'payment_intent.succeeded', 'data' => ['object' => $this->intent('succeeded')]]);

        $this->assertInstanceOf(\App\Plugins\Payment\Dto\PaymentEvent::class, $events[0]);
    }

    public function test_card_saved_at_checkout_is_read_from_the_payment_intent(): void
    {
        $this->api['GET /v1/payment_intents/pi_9'] = ['id' => 'pi_9', 'object' => 'payment_intent', 'status' => 'succeeded', 'customer' => 'cus_9',
            'setup_future_usage' => 'off_session', 'payment_method' => ['id' => 'pm_9', 'object' => 'payment_method', 'type' => 'card',
                'card' => ['brand' => 'mastercard', 'last4' => '5555', 'exp_month' => 1, 'exp_year' => 2031, 'country' => 'GB']]];

        $method = $this->stripe()->completeMethodSetup('pi_9');

        $this->assertSame(['cus_9', 'pm_9', '5555', true], [$method->customerRef, $method->methodRef, $method->last4, $method->offSessionCapable]);
    }

    public function test_checkout_payment_not_saved_for_later_is_refused(): void
    {
        $this->api['GET /v1/payment_intents/pi_9'] = ['id' => 'pi_9', 'object' => 'payment_intent', 'status' => 'succeeded', 'customer' => null,
            'payment_method' => ['id' => 'pm_9', 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '1']]];

        $this->expectException(\App\Plugins\Payment\Exceptions\PaymentException::class);
        $this->stripe()->completeMethodSetup('pi_9');
    }

    // Review 9: a request Stripe rejected moved no money: never "unknown".
    public function test_invalid_request_is_a_hard_decline_not_unknown(): void
    {
        $this->api['POST /v1/payment_intents'] = ['__status' => 400, 'error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'param' => 'payment_method', 'message' => 'No such PaymentMethod']];

        $result = $this->stripe()->charge($this->request());

        $this->assertSame(ChargeOutcome::Declined, $result->outcome);
        $this->assertTrue($result->hardDecline);
    }

    public function test_a_request_that_is_our_mistake_does_not_condemn_the_card(): void
    {
        $this->api['POST /v1/payment_intents'] = ['__status' => 400, 'error' => ['type' => 'invalid_request_error', 'code' => 'amount_too_small', 'param' => 'amount', 'message' => 'Amount must be at least 50 cents']];

        $result = $this->stripe()->charge($this->request());

        $this->assertSame([ChargeOutcome::TechnicalError, \App\Plugins\Payment\Dto\ChargeResult::BAD_REQUEST, false], [$result->outcome, $result->declineCode, $result->hardDecline]);
    }

    public function test_rate_limit_is_a_technical_error(): void
    {
        $this->api['POST /v1/payment_intents'] = ['__status' => 429, 'error' => ['type' => 'invalid_request_error', 'code' => 'rate_limit', 'message' => 'Too many requests']];

        $this->assertSame(ChargeOutcome::TechnicalError, $this->stripe()->charge($this->request())->outcome);
    }

    // Review 10: an off-session charge that needs authentication stays "needs approval", even from its failed webhook.
    public function test_payment_failed_webhook_for_authentication_required_is_requires_action(): void
    {
        $events = $this->stripe()->parseWebhook(['type' => 'payment_intent.payment_failed', 'data' => ['object' => $this->intent('requires_payment_method',
            ['metadata' => ['attempt_key' => 'att_key_1'], 'last_payment_error' => ['code' => 'authentication_required', 'decline_code' => 'authentication_required']])]]);

        $this->assertSame(ChargeOutcome::RequiresAction, $events[0]->outcome);
    }

    public function test_setup_asks_for_an_india_mandate_up_to_the_maximum(): void
    {
        $this->api['POST /v1/setup_intents'] = ['id' => 'seti_1', 'object' => 'setup_intent', 'client_secret' => 's', 'status' => 'requires_payment_method'];

        $this->stripe()->startMethodSetup(new Customer('Asha Rao', 'asha@example.com'), 'cus_1', new SetupOptions('INR', 4500000, 12, 'https://billing.test/x'));

        $mandate = $this->sent('POST /v1/setup_intents')['params']['payment_method_options']['card']['mandate_options'];
        $this->assertSame([4500000, 'maximum', 'inr', 'sporadic', ['india']],
            [(int) $mandate['amount'], $mandate['amount_type'], $mandate['currency'], $mandate['interval'], $mandate['supported_types']]);
        $this->assertNotEmpty($mandate['reference']);
        $this->assertGreaterThan(0, (int) $mandate['start_date']);
    }

    public function test_setup_without_a_maximum_asks_for_no_mandate(): void
    {
        $this->api['POST /v1/setup_intents'] = ['id' => 'seti_1', 'object' => 'setup_intent', 'client_secret' => 's', 'status' => 'requires_payment_method'];

        $this->stripe()->startMethodSetup(new Customer('Asha Rao', 'asha@example.com'), 'cus_1', new SetupOptions('USD', null, 12, 'https://billing.test/x'));

        $this->assertArrayNotHasKey('payment_method_options', $this->sent('POST /v1/setup_intents')['params']);
    }

    public function test_indian_card_with_a_mandate_can_be_charged_once_the_mandate_is_active(): void
    {
        $this->api['GET /v1/setup_intents/seti_1'] = ['id' => 'seti_1', 'object' => 'setup_intent', 'status' => 'succeeded', 'customer' => 'cus_1', 'mandate' => 'mandate_1',
            'payment_method_options' => ['card' => ['mandate_options' => ['amount' => 4500000, 'currency' => 'inr', 'amount_type' => 'maximum']]],
            'payment_method' => ['id' => 'pm_in', 'object' => 'payment_method', 'type' => 'card',
                'card' => ['brand' => 'visa', 'last4' => '1111', 'exp_month' => 4, 'exp_year' => 2030, 'country' => 'IN']]];
        $this->api['GET /v1/mandates/mandate_1'] = ['id' => 'mandate_1', 'object' => 'mandate', 'status' => 'pending',
            'payment_method_details' => ['type' => 'card', 'card' => ['india' => ['inactive_reason' => null]]]];

        $method = $this->stripe()->completeMethodSetup('seti_1');

        $this->assertTrue($method->offSessionCapable);
        $this->assertSame(['mandate_1', 'pending', 4500000, 'INR'], [$method->mandateRef, $method->mandateStatus, $method->mandateMaxMinor, $method->mandateCurrency]);
    }

    public function test_card_saved_at_checkout_reads_its_india_mandate_from_the_charge(): void
    {
        $this->api['GET /v1/payment_intents/pi_9'] = ['id' => 'pi_9', 'object' => 'payment_intent', 'status' => 'succeeded', 'customer' => 'cus_9',
            'setup_future_usage' => 'off_session',
            'latest_charge' => ['id' => 'ch_9', 'object' => 'charge', 'payment_method_details' => ['type' => 'card', 'card' => ['mandate' => 'mandate_9']]],
            'payment_method' => ['id' => 'pm_9', 'object' => 'payment_method', 'type' => 'card',
                'card' => ['brand' => 'visa', 'last4' => '0123', 'exp_month' => 1, 'exp_year' => 2031, 'country' => 'IN']]];
        $this->api['GET /v1/mandates/mandate_9'] = ['id' => 'mandate_9', 'object' => 'mandate', 'status' => 'active',
            'payment_method_details' => ['type' => 'card', 'card' => ['india' => ['inactive_reason' => null]]]];

        $method = $this->stripe()->completeMethodSetup('pi_9');

        $this->assertSame([true, 'mandate_9', 'active'], [$method->offSessionCapable, $method->mandateRef, $method->mandateStatus]);
    }

    public function test_charge_sends_the_mandate_only_when_there_is_one(): void
    {
        $this->api['POST /v1/payment_intents'] = $this->intent('processing');

        $this->stripe()->charge(new ChargeRequest('att_key_1', 'cus_1', 'pm_1', 118000, 'INR', 'Renewal', [], mandateRef: 'mandate_1'));
        $this->stripe()->charge(new ChargeRequest('att_key_2', 'cus_1', 'pm_1', 118000, 'USD', 'Renewal'));

        $this->assertSame('mandate_1', $this->requests[0]['params']['mandate']);
        $this->assertArrayNotHasKey('mandate', $this->requests[1]['params']);
    }

    public function test_mandate_webhook_confirms_when_active_and_invalidates_when_inactive(): void
    {
        $event = fn (string $status): array => ['type' => 'mandate.updated', 'data' => ['object' => ['id' => 'mandate_1', 'object' => 'mandate', 'status' => $status, 'payment_method' => 'pm_in']]];

        $active = $this->stripe()->parseWebhook($event('active'))[0];
        $inactive = $this->stripe()->parseWebhook($event('inactive'))[0];

        $this->assertInstanceOf(\App\Plugins\Payment\Dto\MethodEvent::class, $active);
        $this->assertSame([\App\Plugins\Payment\Dto\MethodEvent::CONFIRMED, 'pm_in'], [$active->type, $active->methodRef]);
        $this->assertSame(\App\Plugins\Payment\Dto\MethodEvent::INVALIDATED, $inactive->type);
        $this->assertSame([], $this->stripe()->parseWebhook($event('pending')));
    }
}
