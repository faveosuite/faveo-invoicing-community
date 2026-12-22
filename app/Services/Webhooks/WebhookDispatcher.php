<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Jobs\DeliverWebhook;
use App\Model\Webhook\WebhookDelivery;
use App\Model\Webhook\WebhookEndpoint;
use App\Services\Helpdesk\HelpdeskFeatures;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Logger;
use Throwable;

/**
 * Turns a domain event into one delivery row per subscribed, active endpoint and queues the
 * first attempt after the surrounding transaction commits. A rolled-back transaction leaves no
 * delivery behind, and nothing here ever throws into the business flow that raised the event.
 */
class WebhookDispatcher
{
    private ?bool $tableReady = null;

    /**
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $data  a closure is only built when someone listens
     * @return list<WebhookDelivery>
     */
    public function dispatch(string $event, array|Closure $data): array
    {
        try {
            if (! $this->ready()) {
                return [];
            }

            $endpoints = WebhookEndpoint::where('active', true)->get()
                ->filter(fn (WebhookEndpoint $endpoint): bool => $endpoint->listensTo($event));
            if ($endpoints->isEmpty()) {
                return [];
            }

            $envelope = [
                'id' => 'evt_'.strtolower((string) Str::ulid()),
                'type' => $event,
                'created_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'api_version' => HelpdeskFeatures::API_VERSION,
                'data' => $data instanceof Closure ? $data() : $data,
            ];

            $deliveries = [];
            foreach ($endpoints as $endpoint) {
                $deliveries[] = $this->queue($endpoint, $envelope);
            }

            return $deliveries;
        } catch (Throwable $throwable) {
            Logger::exception($throwable);

            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $envelope
     */
    public function queue(WebhookEndpoint $endpoint, array $envelope): WebhookDelivery
    {
        $delivery = WebhookDelivery::create([
            'endpoint_id' => $endpoint->id,
            'delivery_id' => (string) Str::uuid(),
            'event_id' => (string) $envelope['id'],
            'event' => (string) $envelope['type'],
            'payload' => $envelope,
            'status' => WebhookDelivery::PENDING,
            'next_attempt_at' => now(),
        ]);

        DB::afterCommit(fn () => DeliverWebhook::dispatch($delivery->id));

        return $delivery;
    }

    /**
     * True once per event key: the first caller claims the marker, later callers get false.
     * Used for events that must fire once (invoice.paid, subscription.expiring per threshold).
     */
    public function once(string $marker): bool
    {
        try {
            return DB::table('webhook_event_markers')->insertOrIgnore(['marker' => Str::limit($marker, 191, ''), 'created_at' => now()]) === 1;
        } catch (Throwable $throwable) {
            Logger::exception($throwable);

            return false;
        }
    }

    /**
     * Whether any active endpoint subscribes to $event (checked before claiming once-only markers,
     * so an event nobody listens to does not use up its marker).
     */
    public function hasListeners(string $event): bool
    {
        try {
            return $this->ready() && WebhookEndpoint::where('active', true)->get()
                ->contains(fn (WebhookEndpoint $endpoint): bool => $endpoint->listensTo($event));
        } catch (Throwable) {
            return false;
        }
    }

    private function ready(): bool
    {
        return $this->tableReady ??= Schema::hasTable('webhook_endpoints');
    }
}
