<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Services\Payment;

use App\Jobs\ProcessGatewayEvent;
use App\Model\Payment\GatewayEvent;
use App\Plugins\Payment\Dto\PaymentEvent;
use App\Services\Payment\PaymentProcessor;
use App\Services\Payment\PaymentService;
use App\Services\Payment\WebhookInbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class WebhookInboxTest extends TestCase
{
    use DatabaseTransactions;

    /** $parse stands in for the gateway's webhook parser: make it throw to simulate a failing event. */
    private function inbox(bool $signatureValid = true, ?callable $parse = null, array $paymentEvents = [], ?PaymentProcessor $processor = null): WebhookInbox
    {
        $payments = Mockery::mock(PaymentService::class)->makePartial(); // real webhookEventId()
        $payments->shouldReceive('verifyWebhook')->andReturn($signatureValid);
        $payments->shouldReceive('parseWebhook')->andReturnUsing(fn () => $parse !== null ? ($parse() ?? []) : $paymentEvents);

        return new WebhookInbox($payments, $processor ?? Mockery::mock(PaymentProcessor::class));
    }

    public function test_payment_events_go_to_the_processor(): void
    {
        $event = GatewayEvent::create(['gateway' => 'razorpay', 'event_id' => 'evt_'.uniqid(), 'payload' => ['event' => 'payment.captured'], 'received_at' => now()]);
        $paymentEvent = new PaymentEvent('succeeded', 'order_1', 'pay_1', 100, 'INR', [], null);
        $processor = Mockery::mock(PaymentProcessor::class);
        $processor->shouldReceive('handle')->once()->with('razorpay', $paymentEvent, 'webhook');

        $this->inbox(paymentEvents: [$paymentEvent], processor: $processor)->process($event);

        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_billing_charge_results_go_to_the_outcome_applier_by_attempt_key(): void
    {
        $event = GatewayEvent::create(['gateway' => 'razorpay', 'event_id' => 'evt_'.uniqid(), 'payload' => ['event' => 'payment.captured'], 'received_at' => now()]);
        $result = new \App\Plugins\Payment\Dto\ChargeResult(\App\Plugins\Payment\Dto\ChargeOutcome::Succeeded, 'order_1', raw: ['attempt_key' => 'key-1']);
        $applier = Mockery::mock(\App\Billing\Payments\OutcomeApplier::class);
        $applier->shouldReceive('applyByKey')->once()->with('key-1', $result);
        $this->app->instance(\App\Billing\Payments\OutcomeApplier::class, $applier);

        $this->inbox(paymentEvents: [$result])->process($event);
    }

    public function test_invalidated_method_events_go_to_the_payment_methods(): void
    {
        $event = GatewayEvent::create(['gateway' => 'razorpay', 'event_id' => 'evt_'.uniqid(), 'payload' => ['event' => 'token.cancelled'], 'received_at' => now()]);
        $methods = Mockery::mock(\App\Billing\Payments\PaymentMethodService::class);
        $methods->shouldReceive('invalidate')->once()->with('razorpay', 'token_1', 'token.cancelled');
        $this->app->instance(\App\Billing\Payments\PaymentMethodService::class, $methods);

        $this->inbox(paymentEvents: [new \App\Plugins\Payment\Dto\MethodEvent('invalidated', 'token_1', 'token.cancelled')])->process($event);
    }

    public function test_a_confirmed_mandate_makes_the_method_usable(): void
    {
        $event = GatewayEvent::create(['gateway' => 'razorpay', 'event_id' => 'evt_'.uniqid(), 'payload' => ['event' => 'token.confirmed'], 'received_at' => now()]);
        $method = \App\Billing\Payments\PaymentMethod::create(['user_id' => \App\User::factory()->create()->id, 'gateway' => 'razorpay', 'type' => 'upi', 'gateway_customer_ref' => 'cust_1',
            'gateway_method_ref' => 'token_ok', 'mandate_status' => 'pending', 'status' => 'active', 'off_session_capable' => true]);

        $this->inbox(paymentEvents: [new \App\Plugins\Payment\Dto\MethodEvent('confirmed', 'token_ok')])->process($event);

        $this->assertSame('active', $method->fresh()->mandate_status);
    }

    public function test_charges_from_old_gateway_subscriptions_go_to_the_legacy_recorder(): void
    {
        $event = GatewayEvent::create(['gateway' => 'razorpay', 'event_id' => 'evt_'.uniqid(), 'payload' => ['event' => 'subscription.charged'], 'received_at' => now()]);
        $charge = new \App\Plugins\Payment\Dto\LegacySubscriptionCharge('sub_R1', 'pay_1', 100, 'INR');
        $recorder = Mockery::mock(\App\Billing\Migration\LegacyChargeRecorder::class);
        $recorder->shouldReceive('record')->once()->with('razorpay', $charge)->andReturn(true);
        $this->app->instance(\App\Billing\Migration\LegacyChargeRecorder::class, $recorder);

        $this->inbox(paymentEvents: [$charge])->process($event);

        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_receive_stores_event_and_queues_job(): void
    {
        Queue::fake();
        $id = 'evt_'.uniqid();

        $this->assertTrue($this->inbox()->receive('Stripe', json_encode(['id' => $id, 'type' => 'x']), 'sig', null));

        $this->assertDatabaseHas('gateway_events', ['gateway' => 'stripe', 'event_id' => $id, 'processed_at' => null]);
        $this->assertNotNull(GatewayEvent::where('event_id', $id)->value('received_at'));
        Queue::assertPushed(ProcessGatewayEvent::class, 1);
    }

    public function test_duplicate_event_is_accepted_but_not_queued_twice(): void
    {
        Queue::fake();
        $payload = json_encode(['id' => 'evt_'.uniqid(), 'type' => 'x']);

        $this->assertTrue($this->inbox()->receive('Stripe', $payload, 'sig', null));
        $this->assertTrue($this->inbox()->receive('Stripe', $payload, 'sig', null));

        Queue::assertPushed(ProcessGatewayEvent::class, 1);
    }

    public function test_razorpay_uses_event_id_header(): void
    {
        Queue::fake();
        $header = 'rzp_evt_'.uniqid();

        $this->inbox()->receive('Razorpay', json_encode(['event' => 'payment.captured']), 'sig', $header);

        $this->assertDatabaseHas('gateway_events', ['gateway' => 'razorpay', 'event_id' => $header]);
    }

    public function test_missing_razorpay_header_falls_back_to_payload_hash(): void
    {
        Queue::fake();
        $payload = json_encode(['event' => 'payment.captured', 'n' => uniqid()]);

        $this->inbox()->receive('Razorpay', $payload, 'sig', null);

        $this->assertDatabaseHas('gateway_events', ['gateway' => 'razorpay', 'event_id' => 'sha256:'.hash('sha256', $payload)]);
    }

    public function test_bad_signature_returns_false_and_stores_nothing(): void
    {
        Queue::fake();
        $id = 'evt_'.uniqid();

        $this->assertFalse($this->inbox(signatureValid: false)->receive('Stripe', json_encode(['id' => $id]), 'bad', null));

        $this->assertDatabaseMissing('gateway_events', ['event_id' => $id]);
        Queue::assertNothingPushed();
    }

    public function test_process_failure_records_attempt_and_error_then_a_retry_finishes(): void
    {
        $event = GatewayEvent::create(['gateway' => 'stripe', 'event_id' => 'evt_'.uniqid(), 'payload' => ['type' => 'x'], 'received_at' => now()]);
        $calls = 0;
        $inbox = $this->inbox(parse: function () use (&$calls): void {
            if (++$calls === 1) {
                throw new RuntimeException('boom');
            }
        });

        try {
            $inbox->process($event);
            $this->fail('Expected the first attempt to throw.');
        } catch (RuntimeException) {
        }

        $event->refresh();
        $this->assertSame(1, $event->attempts);
        $this->assertStringContainsString('boom', (string) $event->last_error);
        $this->assertNull($event->processed_at);

        $inbox->process($event);

        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame(2, $calls);
    }

    public function test_event_being_processed_elsewhere_is_not_processed_twice(): void
    {
        $event = GatewayEvent::create(['gateway' => 'stripe', 'event_id' => 'evt_'.uniqid(), 'payload' => ['type' => 'x'], 'received_at' => now()]);
        $held = \Illuminate\Support\Facades\Cache::lock('gateway-event:'.$event->id, 60);
        $held->get();

        try {
            $this->inbox(parse: fn () => $this->fail('Another worker holds this event.'))->process($event);
        } finally {
            $held->release();
        }

        $this->assertNull($event->fresh()->processed_at);
    }

    public function test_processed_event_is_not_processed_again(): void
    {
        $event = GatewayEvent::create(['gateway' => 'stripe', 'event_id' => 'evt_'.uniqid(), 'payload' => ['type' => 'x'], 'received_at' => now(), 'processed_at' => now()]);
        $inbox = $this->inbox(parse: fn () => $this->fail('A processed event must not be parsed again.'));

        $inbox->process($event);

        $this->assertTrue(true);
    }

    public function test_a_failing_sync_queue_still_answers_the_gateway_with_success(): void
    {
        // With the sync queue driver the job runs inside the request: its failure must not
        // turn into an error response (the gateway would retry, and Razorpay can disable the URL).
        $id = 'evt_'.uniqid();
        $inbox = $this->inbox(parse: fn () => throw new RuntimeException('handler bug'));
        $this->app->instance(WebhookInbox::class, $inbox);
        config(['queue.default' => 'sync']);

        $this->assertTrue($inbox->receive('Stripe', json_encode(['id' => $id, 'type' => 'x']), 'sig', null));

        $this->assertSame(1, GatewayEvent::where('event_id', $id)->value('attempts'));
    }

    public function test_replay_failed_processes_stuck_events(): void
    {
        $event = GatewayEvent::create(['gateway' => 'stripe', 'event_id' => 'evt_'.uniqid(), 'payload' => ['type' => 'unknown.event'], 'received_at' => now()->subHour()]);

        $this->artisan('payments:replay', ['--failed' => true])->assertExitCode(0);

        $this->assertNotNull($event->fresh()->processed_at);
    }
}
