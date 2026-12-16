<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Billing\Migration\LegacyChargeRecorder;
use App\Billing\Payments\OutcomeApplier;
use App\Billing\Payments\PaymentMethod;
use App\Billing\Payments\PaymentMethodService;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Dto\LegacySubscriptionCharge;
use App\Plugins\Payment\Dto\MethodEvent;
use App\Jobs\ProcessGatewayEvent;
use App\Model\Payment\GatewayEvent;
use App\Plugins\Payment\Dto\PaymentEvent;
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
    ) {
    }

    /** False only when the signature is invalid; duplicates are accepted. */
    public function receive(string $gateway, string $rawPayload, string $signature, ?string $eventIdHeader): bool
    {
        if (! $this->payments->verifyWebhook($gateway, $rawPayload, $signature)) {
            return false;
        }

        $payload = json_decode($rawPayload, associative: true) ?: [];
        $eventId = $this->payments->webhookEventId($gateway, $payload, $eventIdHeader);
        $gateway = strtolower($gateway);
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

            foreach ($paymentEvents as $paymentEvent) {
                $this->processor->handle($event->gateway, $paymentEvent, 'webhook');
            }

            // Billing engine: answers to charges on saved methods, and news about the methods themselves.
            foreach ($events as $item) {
                if ($item instanceof ChargeResult && isset($item->raw['attempt_key'])) {
                    resolve(OutcomeApplier::class)->applyByKey((string) $item->raw['attempt_key'], $item);
                } elseif ($item instanceof MethodEvent && $item->type === MethodEvent::INVALIDATED) {
                    resolve(PaymentMethodService::class)->invalidate($event->gateway, $item->methodRef, (string) $item->reason);
                } elseif ($item instanceof LegacySubscriptionCharge) {
                    resolve(LegacyChargeRecorder::class)->record($event->gateway, $item);
                } elseif ($item instanceof MethodEvent && $item->type === MethodEvent::CONFIRMED) {
                    PaymentMethod::where('gateway', $event->gateway)->where('gateway_method_ref', $item->methodRef)->update(['mandate_status' => 'active']);
                }
            }
        } catch (Throwable $e) {
            $event->update(['attempts' => $event->attempts + 1, 'last_error' => mb_substr($e->getMessage(), 0, 2000)]);

            throw $e;
        }

        $event->update(['attempts' => $event->attempts + 1, 'processed_at' => now(), 'last_error' => null]);
    }
}
