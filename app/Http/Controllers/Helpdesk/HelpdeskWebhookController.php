<?php

declare(strict_types=1);

namespace App\Http\Controllers\Helpdesk;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpdesk\Concerns\HelpdeskResponses;
use App\Model\Webhook\WebhookDelivery;
use App\Model\Webhook\WebhookEndpoint;
use App\Services\Helpdesk\HelpdeskActor;
use App\Services\Helpdesk\HelpdeskFeatures;
use App\Services\Helpdesk\HelpdeskScopes;
use App\Services\Webhooks\WebhookDeliverer;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Webhooks\WebhookErrors;
use App\Services\Webhooks\WebhookEvents;
use App\Services\Webhooks\WebhookSigner;
use App\Services\Webhooks\WebhookUrlGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Outbound webhook endpoints (helpdesk/webhooks*): register, list, change, delete, send a test,
 * rotate the signing secret, read the delivery log and redeliver. Staff only; tokens need
 * webhooks.manage. The secret is returned once, when the endpoint is created or rotated.
 * A Helpdesk token may own one endpoint (one per connection); admins in the panel may add more.
 */
class HelpdeskWebhookController extends Controller
{
    use HelpdeskResponses;

    public function __construct(private readonly WebhookUrlGuard $guard)
    {
        $this->middleware('auth');
        $this->middleware('admin');
    }

    /**
     * GET helpdesk/webhooks
     */
    public function index(): JsonResponse
    {
        $endpoints = self::withDeliveryCounts(WebhookEndpoint::query())->latest('id')->get();

        return $this->ok(['endpoints' => $endpoints->map($this->present(...))->values()->all()]);
    }

    /**
     * GET helpdesk/webhooks/events
     */
    public function events(): JsonResponse
    {
        return $this->ok([
            'events' => collect(WebhookEvents::descriptions())->map(fn (string $description, string $event): array => ['event' => $event, 'description' => $description])->values()->all(),
            'signature' => ['header' => 'X-Faveo-Signature', 'scheme' => 'v1=hex(hmac_sha256(secret, timestamp + "." + body))', 'tolerance_seconds' => WebhookSigner::TOLERANCE_SECONDS],
            'api_version' => HelpdeskFeatures::API_VERSION,
        ]);
    }

    /**
     * POST helpdesk/webhooks {url, events[], description?}
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'distinct', Rule::in([...WebhookEvents::all(), '*'])],
            'description' => ['nullable', 'string', 'max:191'],
        ]);
        $data['url'] = trim((string) $data['url']);

        if ($refused = $this->refusedUrl((string) $data['url'])) {
            return $refused;
        }

        $tokenId = HelpdeskScopes::tokenId($request);
        if ($tokenId !== null && ($existing = WebhookEndpoint::where('token_id', $tokenId)->first())) {
            return $this->fail(__('helpdesk.webhook_exists_for_token'), 'endpoint_exists', 409, ['id' => $existing->id]);
        }
        if ($duplicate = $this->duplicateUrl((string) $data['url'])) {
            return $duplicate;
        }

        $secret = WebhookSigner::newSecret();
        $endpoint = WebhookEndpoint::create([
            'url' => (string) $data['url'],
            'secret' => $secret,
            'events' => array_values($data['events']),
            'active' => true,
            'description' => $data['description'] ?? null,
            'created_by' => $this->actor($request)?->id,
            'token_id' => $tokenId,
        ]);

        HelpdeskActor::audit($request, 'webhook_created', $endpoint, ['url' => $endpoint->url, 'events' => $endpoint->events]);

        return $this->ok($this->present($this->counted($endpoint)) + ['secret' => $secret], __('helpdesk.webhook_created'), 201);
    }

    /**
     * PATCH helpdesk/webhooks/{id} {url?, events?, description?, active?}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $endpoint = WebhookEndpoint::find($id);
        if (! $endpoint instanceof WebhookEndpoint) {
            return $this->fail(__('helpdesk.webhook_not_found'), 'not_found', 404);
        }

        $data = $request->validate([
            // Sent but empty is refused with the same message as on create.
            'url' => ['sometimes', 'required', 'string', 'max:2048'],
            'events' => ['sometimes', 'required', 'array', 'min:1'],
            'events.*' => ['string', 'distinct', Rule::in([...WebhookEvents::all(), '*'])],
            'description' => ['sometimes', 'nullable', 'string', 'max:191'],
            'active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['url'])) {
            $data['url'] = trim((string) $data['url']);
        }

        if (isset($data['url']) && ($refused = $this->refusedUrl((string) $data['url']))) {
            return $refused;
        }
        if (isset($data['url']) && ($duplicate = $this->duplicateUrl((string) $data['url'], $endpoint->id))) {
            return $duplicate;
        }

        if (array_key_exists('active', $data)) {
            $data['active'] = (bool) $data['active'];
            if ($data['active'] && ! $endpoint->active) {
                $data += ['failure_count' => 0, 'failing_since' => null, 'disabled_at' => null];
            }
        }
        if (isset($data['events'])) {
            $data['events'] = array_values($data['events']);
        }

        $endpoint->update($data);
        HelpdeskActor::audit($request, 'webhook_updated', $endpoint, ['changed' => array_keys($data)]);

        return $this->ok($this->present($this->counted($endpoint)), __('helpdesk.webhook_updated'));
    }

    /**
     * DELETE helpdesk/webhooks/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $endpoint = WebhookEndpoint::find($id);
        if (! $endpoint instanceof WebhookEndpoint) {
            return $this->fail(__('helpdesk.webhook_not_found'), 'not_found', 404);
        }

        HelpdeskActor::audit($request, 'webhook_deleted', null, ['webhook_id' => $endpoint->id, 'url' => $endpoint->url]);
        $endpoint->delete();

        return $this->ok(null, __('helpdesk.webhook_deleted'));
    }

    /**
     * POST helpdesk/webhooks/{id}/rotate-secret
     */
    public function rotateSecret(Request $request, int $id): JsonResponse
    {
        $endpoint = WebhookEndpoint::find($id);
        if (! $endpoint instanceof WebhookEndpoint) {
            return $this->fail(__('helpdesk.webhook_not_found'), 'not_found', 404);
        }

        $secret = WebhookSigner::newSecret();
        $endpoint->update(['secret' => $secret]);
        HelpdeskActor::audit($request, 'webhook_secret_rotated', $endpoint);

        return $this->ok($this->present($this->counted($endpoint)) + ['secret' => $secret], __('helpdesk.webhook_secret_rotated'));
    }

    /**
     * POST helpdesk/webhooks/{id}/test: sends "ping" now and reports the receiver's answer.
     */
    public function test(Request $request, int $id, WebhookDeliverer $deliverer): JsonResponse
    {
        $endpoint = WebhookEndpoint::find($id);
        if (! $endpoint instanceof WebhookEndpoint) {
            return $this->fail(__('helpdesk.webhook_not_found'), 'not_found', 404);
        }

        $envelope = [
            'id' => 'evt_'.strtolower((string) Str::ulid()),
            'type' => WebhookEvents::PING,
            'created_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'api_version' => HelpdeskFeatures::API_VERSION,
            'data' => ['webhook_id' => $endpoint->id, 'message' => 'Test delivery from Faveo Invoicing'],
        ];
        $deliveryId = (string) Str::uuid();
        $result = $deliverer->send($endpoint, $deliveryId, WebhookEvents::PING, (string) json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $delivery = WebhookDelivery::create([
            'endpoint_id' => $endpoint->id, 'delivery_id' => $deliveryId, 'event_id' => $envelope['id'], 'event' => WebhookEvents::PING,
            'payload' => $envelope, 'attempt' => 1, 'status' => $result['ok'] ? WebhookDelivery::SUCCESS : WebhookDelivery::FAILED,
            'response_code' => $result['status'], 'response_body' => $result['body'], 'error' => $result['error'],
            'delivered_at' => $result['ok'] ? now() : null,
        ]);

        // A test that gets through shows the receiver works again: clear Failing and record it as
        // the last successful delivery. A failed test leaves the health as it was (it is manual,
        // not an event that was lost).
        if ($result['ok']) {
            $deliverer->recordSuccess($endpoint);
        }

        return $this->ok([
            'delivered' => $result['ok'],
            'response_code' => $result['status'],
            'error' => $result['error'],
            'error_message' => WebhookErrors::describe($result['error']),
            'delivery' => $this->presentDelivery($delivery),
            'endpoint' => $this->present($this->counted($endpoint)),
        ], $result['ok'] ? __('helpdesk.webhook_test_ok') : __('helpdesk.webhook_test_failed_because', [
            // Why it failed, in the words the delivery log uses.
            'reason' => WebhookErrors::describe($result['error']) ?? __('helpdesk.webhook_error_connection_failed'),
        ]));
    }

    /**
     * GET helpdesk/webhooks/{id}/deliveries?status=&event=&limit=&page=
     */
    public function deliveries(Request $request, int $id): JsonResponse
    {
        if (! WebhookEndpoint::whereKey($id)->exists()) {
            return $this->fail(__('helpdesk.webhook_not_found'), 'not_found', 404);
        }

        $request->validate([
            'status' => ['nullable', Rule::in([WebhookDelivery::PENDING, WebhookDelivery::SUCCESS, WebhookDelivery::FAILED])],
            'event' => ['nullable', 'string', 'max:64'],
        ]);

        $page = WebhookDelivery::where('endpoint_id', $id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('event'), fn ($q) => $q->where('event', $request->input('event')))
            ->latest('id')
            ->paginate($this->limit($request, 20));

        $body = $page->toArray();
        $body['data'] = array_map($this->presentDelivery(...), $page->items());

        return $this->ok($body);
    }

    /**
     * POST helpdesk/webhooks/deliveries/{id}/redeliver: sends the same event again as a new delivery.
     */
    public function redeliver(Request $request, int $id, WebhookDispatcher $dispatcher): JsonResponse
    {
        $original = WebhookDelivery::with('endpoint')->find($id);
        if (! $original instanceof WebhookDelivery || ! $original->endpoint instanceof WebhookEndpoint) {
            return $this->fail(__('helpdesk.webhook_delivery_not_found'), 'not_found', 404);
        }
        if (! $original->endpoint->active) {
            return $this->fail(__('helpdesk.webhook_disabled'), 'endpoint_disabled');
        }
        // The event is still on its way (the original or an earlier redelivery is pending): another
        // copy would reach the receiver twice.
        $pending = WebhookDelivery::where('endpoint_id', $original->endpoint_id)
            ->where('event_id', $original->event_id)
            ->where('status', WebhookDelivery::PENDING)
            ->value('delivery_id');
        if ($pending !== null) {
            return $this->fail(__('helpdesk.webhook_delivery_pending'), 'delivery_pending', 409, ['delivery_id' => $pending]);
        }

        $delivery = $dispatcher->queue($original->endpoint, $original->envelope());
        HelpdeskActor::audit($request, 'webhook_redelivered', $original->endpoint, ['delivery_id' => $original->delivery_id, 'new_delivery_id' => $delivery->delivery_id]);

        return $this->ok($this->presentDelivery($delivery), __('helpdesk.webhook_redelivery_queued'));
    }

    /**
     * Adds pending_count and failed_count, which every endpoint payload carries.
     *
     * @param  Builder<WebhookEndpoint>  $query
     * @return Builder<WebhookEndpoint>
     */
    private static function withDeliveryCounts(Builder $query): Builder
    {
        return $query->withCount([
            'deliveries as pending_count' => fn ($q) => $q->where('status', WebhookDelivery::PENDING),
            'deliveries as failed_count' => fn ($q) => $q->where('status', WebhookDelivery::FAILED),
        ]);
    }

    /**
     * The endpoint as stored now, with the same delivery counts the list shows: a payload without
     * them would report 0 pending and 0 failed whatever the log holds.
     */
    private function counted(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        return self::withDeliveryCounts(WebhookEndpoint::query())->findOrFail($endpoint->id);
    }

    /**
     * Two endpoints with the same URL would sign and deliver every event twice to one receiver.
     */
    private function duplicateUrl(string $url, ?int $exceptId = null): ?JsonResponse
    {
        $wanted = self::comparableUrl($url);
        $existing = WebhookEndpoint::query()
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->get(['id', 'url'])
            ->first(fn (WebhookEndpoint $endpoint): bool => self::comparableUrl((string) $endpoint->url) === $wanted);

        return $existing instanceof WebhookEndpoint
            ? $this->fail(__('helpdesk.webhook_url_exists'), 'url_exists', 409, ['id' => $existing->id])
            : null;
    }

    /**
     * Scheme and host are case-insensitive, a default port and a trailing slash change nothing.
     */
    private static function comparableUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return strtolower($url);
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }

        return $scheme.'://'.strtolower($parts['host']).($port !== null ? ':'.$port : '')
            .rtrim($parts['path'] ?? '', '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function refusedUrl(string $url): ?JsonResponse
    {
        $check = $this->guard->inspect($url);
        if ($check['ok']) {
            return null;
        }

        $reason = $check['code'] ?? 'invalid_url';

        return $this->fail(__('helpdesk.webhook_url_refused_'.$reason), 'url_not_allowed', 422, ['reason' => $reason]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(WebhookEndpoint $endpoint): array
    {
        return [
            'id' => $endpoint->id,
            'url' => $endpoint->url,
            'events' => $endpoint->events,
            'description' => $endpoint->description,
            'active' => $endpoint->active,
            'failure_count' => $endpoint->failure_count,
            'failing_since' => $endpoint->failing_since?->toJSON(),
            'disabled_at' => $endpoint->disabled_at?->toJSON(),
            'last_success_at' => $endpoint->last_success_at?->toJSON(),
            'connection' => $endpoint->token_id !== null,
            'pending_count' => (int) ($endpoint->getAttribute('pending_count') ?? 0),
            'failed_count' => (int) ($endpoint->getAttribute('failed_count') ?? 0),
            'created_at' => $endpoint->created_at?->toJSON(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDelivery(WebhookDelivery $delivery): array
    {
        return [
            'id' => $delivery->id,
            'delivery_id' => $delivery->delivery_id,
            'event_id' => $delivery->event_id,
            'event' => $delivery->event,
            'status' => $delivery->status,
            'attempt' => $delivery->attempt,
            'response_code' => $delivery->response_code,
            'response_body' => $delivery->response_body,
            'error' => $delivery->error,
            'error_message' => WebhookErrors::describe($delivery->error),
            'next_attempt_at' => $delivery->next_attempt_at?->toJSON(),
            'delivered_at' => $delivery->delivered_at?->toJSON(),
            'created_at' => $delivery->created_at?->toJSON(),
            'payload' => $delivery->envelope(),
        ];
    }
}
