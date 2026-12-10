<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Model\Webhook\WebhookDelivery;
use App\Model\Webhook\WebhookEndpoint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Logger;
use Throwable;

/**
 * Sends one delivery attempt and records the outcome. Failed attempts are retried by
 * helpdesk:webhooks-deliver on the backoff in helpdesk.webhooks.backoff_minutes (7 attempts in
 * all); an endpoint that keeps failing is switched off after disable_after_failures in a row,
 * and only once it has been failing for disable_after_hours (a short outage never disables it).
 */
class WebhookDeliverer
{
    public const USER_AGENT = 'FaveoInvoicing-Webhooks/1.0';

    /** How long an attempt holds its claim on a delivery. */
    private const LEASE_MINUTES = 5;

    public function __construct(private readonly WebhookUrlGuard $guard)
    {
    }

    /**
     * Attempts the delivery if it is due and not being sent by another worker.
     */
    public function deliver(int $deliveryId): ?WebhookDelivery
    {
        $claimed = WebhookDelivery::whereKey($deliveryId)
            ->where('status', WebhookDelivery::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update(['next_attempt_at' => now()->addMinutes(self::LEASE_MINUTES)]);

        $delivery = WebhookDelivery::with('endpoint')->find($deliveryId);
        if ($claimed !== 1 || ! $delivery instanceof WebhookDelivery) {
            return $delivery;
        }

        $endpoint = $delivery->endpoint;
        if (! $endpoint instanceof WebhookEndpoint || ! $endpoint->active) {
            $delivery->update(['status' => WebhookDelivery::FAILED, 'error' => WebhookErrors::ENDPOINT_DISABLED, 'next_attempt_at' => null]);

            return $delivery;
        }

        $this->attempt($delivery, $endpoint);

        return $delivery->refresh();
    }

    /**
     * One synchronous attempt (also used by "Send test", which has no retries).
     *
     * @return array{ok: bool, status: ?int, error: ?string, body: ?string}
     */
    public function send(WebhookEndpoint $endpoint, string $deliveryId, string $event, string $body): array
    {
        $target = $this->guard->inspect($endpoint->url);
        if (! $target['ok']) {
            return ['ok' => false, 'status' => null, 'error' => 'blocked: '.($target['code'] ?? 'invalid_url'), 'body' => null];
        }

        $timestamp = time();
        $options = ['allow_redirects' => false];
        if (isset($target['ip'], $target['host'], $target['port']) && filter_var($target['host'], FILTER_VALIDATE_IP) === false) {
            // Pin the connection to the address the guard approved (no DNS rebinding).
            $options['curl'] = [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.$target['ip']]];
        }

        try {
            $response = Http::withOptions($options)
                ->timeout((int) config('helpdesk.webhooks.timeout', 10))
                ->withHeaders([
                    'User-Agent' => self::USER_AGENT,
                    'X-Faveo-Event' => $event,
                    'X-Faveo-Delivery' => $deliveryId,
                    'X-Faveo-Timestamp' => (string) $timestamp,
                    'X-Faveo-Signature' => WebhookSigner::sign($endpoint->secret, $timestamp, $body),
                ])
                ->withBody($body, 'application/json')
                ->post($endpoint->url);

            return [
                'ok' => $response->successful(),
                'status' => $response->status(),
                'error' => $response->successful() ? null : 'http_'.$response->status(),
                'body' => Str::limit((string) $response->body(), 2048, ''),
            ];
        } catch (Throwable $throwable) {
            // A short code, not the raw cURL text: staff see it in plain words (WebhookErrors::describe).
            return ['ok' => false, 'status' => null, 'error' => WebhookErrors::fromTransport($throwable->getMessage()), 'body' => null];
        }
    }

    /**
     * The receiver answered 2xx (an event or a test ping): the endpoint is healthy again.
     */
    public function recordSuccess(WebhookEndpoint $endpoint): void
    {
        $endpoint->forceFill(['failure_count' => 0, 'failing_since' => null, 'last_success_at' => now()])->save();
    }

    private function attempt(WebhookDelivery $delivery, WebhookEndpoint $endpoint): void
    {
        $body = $delivery->body();
        $result = $this->send($endpoint, $delivery->delivery_id, $delivery->event, $body);
        $attempt = $delivery->attempt + 1;

        if ($result['ok']) {
            $delivery->update([
                'attempt' => $attempt, 'status' => WebhookDelivery::SUCCESS, 'response_code' => $result['status'],
                'response_body' => $result['body'], 'error' => null, 'next_attempt_at' => null, 'delivered_at' => now(),
            ]);
            $this->recordSuccess($endpoint);

            return;
        }

        $backoff = array_values((array) config('helpdesk.webhooks.backoff_minutes', [1, 5, 30, 120, 360, 720]));
        $retryIn = $backoff[$attempt - 1] ?? null;

        $delivery->update([
            'attempt' => $attempt,
            'status' => $retryIn === null ? WebhookDelivery::FAILED : WebhookDelivery::PENDING,
            'response_code' => $result['status'],
            'response_body' => $result['body'],
            'error' => $result['error'],
            'next_attempt_at' => $retryIn === null ? null : now()->addMinutes((int) $retryIn),
        ]);

        $endpoint->increment('failure_count');
        $failingSince = $endpoint->failing_since;
        if ($failingSince === null) {
            $failingSince = now();
            $endpoint->forceFill(['failing_since' => $failingSince])->save();
        }

        $limit = (int) config('helpdesk.webhooks.disable_after_failures', 50);
        $failingLongEnough = $failingSince->lte(now()->subHours((int) config('helpdesk.webhooks.disable_after_hours', 24)));
        if ($endpoint->failure_count >= $limit && $failingLongEnough && $endpoint->active) {
            $endpoint->forceFill(['active' => false, 'disabled_at' => now()])->save();
            activity('helpdesk')->performedOn($endpoint)
                ->withProperties(['source' => 'webhooks', 'failure_count' => $endpoint->failure_count])
                ->log('Webhook endpoint disabled after repeated failures');
            Logger::exception(new \RuntimeException(sprintf('Webhook endpoint %d disabled after %d consecutive failed deliveries.', $endpoint->id, $endpoint->failure_count)));
        }
    }
}
