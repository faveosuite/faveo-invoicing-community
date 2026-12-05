<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Jobs\ProcessGatewayEvent;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\GatewayEvent;
use App\Plugins\Payment\Dto\PaymentEvent;
use App\Plugins\Payment\Dto\RenewalEvent;
use App\Services\Payment\AutoRenewal\RenewalProcessor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Every payment webhook lands here: verify, store once, answer the gateway,
 * and process in a queued job. A failed event keeps its payload and error so
 * it can be retried (job backoff, then payments:replay).
 */
class WebhookInbox
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly PaymentProcessor $processor,
        private readonly RenewalProcessor $renewals,
    ) {
    }

    /** False only when the signature is invalid; duplicates are accepted. */
    public function receive(string $gateway, string $rawPayload, string $signature, ?string $eventIdHeader): bool
    {
        if (! $this->payments->verifyWebhook($gateway, $rawPayload, $signature)) {
            return false;
        }

        $gateway = strtolower($gateway);
        $payload = json_decode($rawPayload, associative: true) ?: [];
        $eventId = $gateway === 'stripe' ? (string) ($payload['id'] ?? '') : (string) $eventIdHeader;
        if ($eventId === '') {
            $eventId = 'sha256:'.hash('sha256', $rawPayload);
        }

        try {
            $event = GatewayEvent::create([
                'gateway' => $gateway,
                'event_id' => $eventId,
                'payload' => $payload,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return true;
        }

        try {
            ProcessGatewayEvent::dispatch($event->id);
        } catch (Throwable $e) {
            // Sync queue: the job ran in this request and failed. The row keeps the
            // error and payments:replay retries it; the gateway still gets a 200.
            Log::error('Gateway event processing failed', ['id' => $event->id, 'error' => $e->getMessage()]);
        }

        return true;
    }

    public function process(GatewayEvent $event): void
    {
        // A queue retry and payments:replay can pick the same event: only one may run it.
        $lock = Cache::lock('gateway-event:'.$event->id, 600);
        if (! $lock->get()) {
            return;
        }

        try {
            $event->refresh();
            $this->processUnlocked($event);
        } finally {
            $lock->release();
        }
    }

    private function processUnlocked(GatewayEvent $event): void
    {
        if ($event->processed_at !== null) {
            return;
        }

        try {
            $payload = $event->payload ?? [];
            $events = $this->payments->parseWebhook(ucfirst($event->gateway), $payload);
            $paymentEvents = array_filter($events, fn ($e): bool => $e instanceof PaymentEvent);
            $renewalEvents = array_filter($events, fn ($e): bool => $e instanceof RenewalEvent);

            // The webhook can beat the save of a new subscription's id: try once more later (job backoff or payments:replay).
            if ($event->attempts === 0 && $this->unknownSubscription($event->gateway, $renewalEvents)) {
                throw new RuntimeException('Subscription not saved yet; will retry.');
            }

            foreach ($paymentEvents as $paymentEvent) {
                $this->processor->handle($event->gateway, $paymentEvent, 'webhook');
            }

            foreach ($renewalEvents as $renewalEvent) {
                $this->renewals->apply($event->gateway, $renewalEvent, 'webhook', $event->event_id);
            }
        } catch (Throwable $e) {
            $event->update(['attempts' => $event->attempts + 1, 'last_error' => mb_substr($e->getMessage(), 0, 2000)]);

            throw $e;
        }

        $event->update(['attempts' => $event->attempts + 1, 'processed_at' => now(), 'last_error' => null]);
    }

    /** @param  array<RenewalEvent>  $events */
    private function unknownSubscription(string $gateway, array $events): bool
    {
        foreach ($events as $e) {
            if (! AutoRenewal::where('gateway', $gateway)->where('gateway_subscription_id', $e->gatewaySubscriptionId)->exists()) {
                return true;
            }
        }

        return false;
    }
}
