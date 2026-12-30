<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Events\OrderPlacedEvent;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Product\Subscription;
use App\Model\Webhook\WebhookDelivery;
use App\Model\Webhook\WebhookEndpoint;
use App\Services\Helpdesk\HelpdeskScopes;
use App\Services\Organization\OrganizationService;
use App\Services\Payment\PostPaymentService;
use App\Plugins\Payment\Dto\PaymentEvent;
use App\Services\Payment\PaymentProcessor;
use App\Services\SubscriptionRenewalService;
use App\Services\Webhooks\HelpdeskWebhooks;
use App\Services\Webhooks\WebhookErrors;
use App\Services\Webhooks\WebhookEvents;
use App\Services\Webhooks\WebhookSigner;
use App\Services\Webhooks\WebhookUrlGuard;
use App\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

class WebhooksTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private const RECEIVER = 'https://hooks.example.test/faveo-invoicing/inbound';

    private User $admin;

    private string $hookToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerV3Routes();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->hookToken = $this->issueToken($this->admin, [HelpdeskScopes::WEBHOOKS], HelpdeskScopes::TOKEN_PREFIX.'Hooks');
        Http::preventStrayRequests();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function hookPost(string $uri, array $body = [], ?string $token = null): TestResponse
    {
        return $this->withHeaders($this->bearer($token ?? $this->hookToken) + ['Idempotency-Key' => (string) Str::uuid()])->postJson($uri, $body);
    }

    /**
     * @param  list<string>  $events
     * @return array{0: WebhookEndpoint, 1: string}
     */
    private function endpoint(array $events = ['*']): array
    {
        $secret = WebhookSigner::newSecret();
        $endpoint = WebhookEndpoint::create(['url' => self::RECEIVER, 'secret' => $secret, 'events' => $events, 'active' => true]);

        return [$endpoint, $secret];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sentPayloads(string $event): array
    {
        return Http::recorded()
            ->filter(fn (array $pair): bool => $pair[0]->header('X-Faveo-Event')[0] === $event)
            ->map(fn (array $pair): array => json_decode($pair[0]->body(), true))
            ->values()->all();
    }

    // ── Registration and SSRF guard ────────────────────────────────────────────

    public function test_register_shows_the_secret_once_and_stores_it_encrypted(): void
    {
        config(['helpdesk.webhooks.allow_private' => false]);
        $guard = new WebhookUrlGuard(fn (string $host): array => ['93.184.216.34']);
        $this->app->instance(WebhookUrlGuard::class, $guard);

        $response = $this->hookPost('/v3/helpdesk/webhooks', ['url' => self::RECEIVER, 'events' => ['invoice.paid', 'payment.failed'], 'description' => 'Helpdesk'])
            ->assertStatus(201)->assertJsonPath('data.events', ['invoice.paid', 'payment.failed'])->assertJsonPath('data.connection', true)->assertJsonPath('data.failure_count', 0);

        $secret = (string) $response->json('data.secret');
        $this->assertStringStartsWith('whsec_', $secret);
        $id = (int) $response->json('data.id');
        $this->assertNotSame($secret, DB::table('webhook_endpoints')->where('id', $id)->value('secret'));

        $list = $this->withHeaders($this->bearer($this->hookToken))->getJson('/v3/helpdesk/webhooks')->assertOk();
        $this->assertStringNotContainsString($secret, (string) $list->getContent());

        // One endpoint per Helpdesk connection.
        $this->hookPost('/v3/helpdesk/webhooks', ['url' => self::RECEIVER, 'events' => ['*']])
            ->assertStatus(409)->assertJsonPath('code', 'endpoint_exists')->assertJsonPath('data.id', $id);
    }

    public function test_a_url_that_another_endpoint_already_has_is_refused(): void
    {
        config(['helpdesk.webhooks.allow_private' => false]);
        $this->app->instance(WebhookUrlGuard::class, new WebhookUrlGuard(fn (string $host): array => ['93.184.216.34']));
        $this->actingAs($this->admin);
        $post = fn (string $url): TestResponse => $this->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/helpdesk/webhooks', ['url' => $url, 'events' => ['*']]);

        $first = (int) $post(self::RECEIVER)->assertStatus(201)->json('data.id');

        // The admin panel (no connection token) may add several endpoints, but not the same receiver twice,
        // also when only the host case, a default port or a trailing slash differs.
        foreach ([self::RECEIVER, ' '.self::RECEIVER.'/ ', 'HTTPS://Hooks.Example.TEST:443/faveo-invoicing/inbound'] as $same) {
            $post($same)->assertStatus(409)->assertJsonPath('code', 'url_exists')->assertJsonPath('data.id', $first);
        }
        $this->assertSame(1, WebhookEndpoint::count());

        // A connection token cannot register a receiver the panel already has either.
        $this->hookPost('/v3/helpdesk/webhooks', ['url' => self::RECEIVER, 'events' => ['*']])
            ->assertStatus(409)->assertJsonPath('code', 'url_exists');

        $second = (int) $post('https://hooks.example.test/faveo-invoicing/other')->assertStatus(201)->json('data.id');
        $this->patchJson("/helpdesk/webhooks/{$second}", ['url' => self::RECEIVER.'/'])
            ->assertStatus(409)->assertJsonPath('code', 'url_exists')->assertJsonPath('data.id', $first);
        $this->patchJson("/helpdesk/webhooks/{$first}", ['url' => self::RECEIVER, 'description' => 'Same URL, own endpoint'])->assertOk();
    }

    public function test_an_update_with_empty_values_is_refused_and_changes_nothing(): void
    {
        [$endpoint] = $this->endpoint(['invoice.paid']);
        $patch = fn (array $body): TestResponse => $this->withHeaders($this->bearer($this->hookToken))->patchJson("/v3/helpdesk/webhooks/{$endpoint->id}", $body);

        // Same message as on create, never a server error.
        $patch(['events' => ''])->assertStatus(412)->assertJsonPath('message.events', 'The events field is required.');
        $patch(['events' => 'invoice.paid'])->assertStatus(412)->assertJsonStructure(['message' => ['events']]);
        $patch(['url' => ''])->assertStatus(412)->assertJsonStructure(['message' => ['url']]);
        // "" is not "off": switching an endpoint off takes an explicit false.
        $patch(['active' => ''])->assertStatus(412)->assertJsonStructure(['message' => ['active']]);

        $endpoint->refresh();
        $this->assertTrue((bool) $endpoint->active);
        $this->assertSame(['invoice.paid'], $endpoint->events);
        $this->assertSame(self::RECEIVER, $endpoint->url);

        // An empty description clears it; false switches the endpoint off.
        $endpoint->update(['description' => 'Old']);
        $patch(['description' => '', 'active' => false])->assertOk()->assertJsonPath('data.active', false);
        $this->assertNull($endpoint->fresh()?->description);
    }

    public function test_private_loopback_metadata_and_plain_http_targets_are_refused(): void
    {
        config(['helpdesk.webhooks.allow_private' => false]);
        $this->app->instance(WebhookUrlGuard::class, new WebhookUrlGuard(fn (string $host): array => $host === 'internal.example.test' ? ['10.0.0.8'] : []));

        foreach ([
            'http://hooks.example.test/in' => 'https_required',
            'https://127.0.0.1/in' => 'private_address',
            'https://10.1.2.3/in' => 'private_address',
            'https://172.16.5.4/in' => 'private_address',
            'https://169.254.169.254/latest/meta-data' => 'private_address',
            'https://[::1]/in' => 'private_address',
            'https://100.64.0.1/in' => 'private_address',
            'https://internal.example.test/in' => 'private_address',
            'https://nowhere.example.test/in' => 'unresolvable_host',
            'https://user:pass@hooks.example.test/in' => 'invalid_url',
            'ftp://hooks.example.test/in' => 'invalid_url',
        ] as $url => $reason) {
            $this->hookPost('/v3/helpdesk/webhooks', ['url' => $url, 'events' => ['*']])
                ->assertStatus(422)->assertJsonPath('code', 'url_not_allowed')->assertJsonPath('data.reason', $reason);
        }
        $this->assertSame(0, WebhookEndpoint::count());
    }

    public function test_allow_private_still_refuses_link_local_metadata_addresses(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        $this->app->instance(WebhookUrlGuard::class, new WebhookUrlGuard(fn (string $host): array => match ($host) {
            'metadata.example.test' => ['169.254.169.254'],
            'lan.example.test' => ['10.20.30.40'],
            default => [],
        }));

        foreach (['http://169.254.169.254/latest/meta-data', 'http://[fe80::1]/in', 'http://[::ffff:169.254.169.254]/in', 'http://metadata.example.test/in'] as $url) {
            $this->hookPost('/v3/helpdesk/webhooks', ['url' => $url, 'events' => ['*']])
                ->assertStatus(422)->assertJsonPath('data.reason', 'private_address');
        }

        // LAN and loopback receivers stay allowed for local development.
        $guard = $this->app->make(WebhookUrlGuard::class);
        $this->assertTrue($guard->inspect('http://lan.example.test/in')['ok']);
        $this->assertTrue($guard->inspect('http://127.0.0.1:8080/in')['ok']);
        $this->assertSame(0, WebhookEndpoint::count());
    }

    public function test_webhook_routes_need_the_webhooks_scope_and_staff(): void
    {
        $read = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Read');
        $this->withHeaders($this->bearer($read))->getJson('/v3/helpdesk/webhooks')->assertStatus(403);

        $client = $this->issueToken(User::factory()->create(['role' => 'user']));
        $this->assertNotSame(200, $this->withHeaders($this->bearer($client))->getJson('/v3/helpdesk/webhooks')->status());
        $this->assertNotSame(201, $this->hookPost('/v3/helpdesk/webhooks', ['url' => self::RECEIVER, 'events' => ['*']], $client)->status());
    }

    // ── Signing and dispatch ───────────────────────────────────────────────────

    public function test_an_event_is_delivered_signed_and_verifiable(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint, $secret] = $this->endpoint();
        Http::fake([self::RECEIVER => Http::response(['ok' => true])]);

        $client = User::factory()->create(['role' => 'user', 'email' => 'jane.doe@acme-hooks.test']);
        $invoice = Invoice::factory()->create(['user_id' => $client->id, 'status' => 'pending', 'grand_total' => '1180.00', 'currency' => 'USD']);

        Http::assertSent(function (HttpRequest $request) use ($secret, $invoice): bool {
            if ($request->header('X-Faveo-Event')[0] !== 'invoice.created') {
                return false;
            }
            $payload = json_decode($request->body(), true);

            return WebhookSigner::verify($secret, $request->header('X-Faveo-Timestamp')[0], $request->body(), $request->header('X-Faveo-Signature')[0])
                && $request->header('User-Agent')[0] === 'FaveoInvoicing-Webhooks/1.0'
                && Str::isUuid($request->header('X-Faveo-Delivery')[0])
                && $payload['type'] === 'invoice.created'
                && str_starts_with($payload['id'], 'evt_')
                && $payload['data']['invoice']['id'] === $invoice->id
                && $payload['data']['invoice']['balance'] === '1180.00'
                && $payload['data']['client']['email'] === 'jane.doe@acme-hooks.test';
        });

        $delivery = WebhookDelivery::where('endpoint_id', $endpoint->id)->where('event', 'invoice.created')->firstOrFail();
        $this->assertSame(WebhookDelivery::SUCCESS, $delivery->status);
        $this->assertSame(200, $delivery->response_code);
        $this->assertFalse(WebhookSigner::verify($secret, (string) (time() - 600), '{}', WebhookSigner::sign($secret, time() - 600, '{}')));
    }

    public function test_nothing_is_sent_when_the_transaction_rolls_back_or_nobody_listens(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        Http::fake();
        $client = User::factory()->create(['role' => 'user']);

        Invoice::factory()->create(['user_id' => $client->id, 'status' => 'pending']); // no endpoint yet
        $this->endpoint(['invoice.paid']);
        Invoice::factory()->create(['user_id' => $client->id, 'status' => 'pending']); // not subscribed

        $this->endpoint(['invoice.created']);
        try {
            DB::transaction(function () use ($client): void {
                Invoice::factory()->create(['user_id' => $client->id, 'status' => 'pending']);

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }

        Http::assertNothingSent();
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_domain_events_produce_deliveries(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        $this->endpoint();
        Http::fake([self::RECEIVER => Http::response('', 204)]);

        $client = User::factory()->create(['role' => 'user', 'email' => 'events@acme-hooks.test', 'company' => 'Acme Ltd']);
        $client->update(['company' => 'Acme Holdings']);
        User::factory()->create(['role' => 'admin']); // staff: no client event

        // invoice.paid once, even when the payment is reported twice.
        $invoice = Invoice::factory()->create(['user_id' => $client->id, 'status' => 'pending', 'grand_total' => '50.00', 'currency' => 'USD']);
        resolve(PostPaymentService::class)->recordPayment($invoice, 'Cash');
        resolve(HelpdeskWebhooks::class)->invoiceStatusChanged($invoice->fresh());

        $partial = Invoice::factory()->create(['user_id' => $client->id, 'status' => 'pending']);
        $partial->update(['status' => 'partially paid']);

        // order.created from the existing OrderPlacedEvent.
        $order = Order::factory()->create(['client' => $client->id, 'order_status' => 'executed', 'serial_key' => 'SECRETLICENCE00000001']);
        OrderInvoiceRelation::create(['order_id' => $order->id, 'invoice_id' => $invoice->id]);
        event(new OrderPlacedEvent($invoice));

        // subscription.renewed from the shared date-extension path.
        $sub = Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $client->id]);
        resolve(SubscriptionRenewalService::class)->extendDates($sub, 30);

        // organization.* from the organisation module.
        $org = resolve(OrganizationService::class)->create(['name' => 'Acme Hooks Ltd', 'domains' => ['acme-hooks.test']], $this->admin);

        // payment.failed from a gateway failure webhook.
        $unpaid = Invoice::factory()->create(['user_id' => $client->id, 'status' => 'pending']);
        resolve(PaymentProcessor::class)->handle('stripe', new PaymentEvent(PaymentEvent::FAILED, 'pi_hooks_1', chargeId: null, amountMinor: 1000, currency: 'USD',
            metadata: ['invoice_id' => (string) $unpaid->id], reason: 'Your card was declined.'), 'webhook');

        $this->assertCount(1, collect($this->sentPayloads('client.created'))->where('data.client.email', 'events@acme-hooks.test'));
        $this->assertSame(['company'], $this->sentPayloads('client.updated')[0]['data']['changed']);
        $this->assertCount(1, $this->sentPayloads('invoice.paid'));
        $this->assertSame('Cash', $this->sentPayloads('invoice.paid')[0]['data']['payment']['method']);
        $this->assertCount(1, $this->sentPayloads('invoice.partially_paid'));
        $this->assertSame((string) $order->number, $this->sentPayloads('order.created')[0]['data']['order']['number']);
        $this->assertSame($sub->order_id, $this->sentPayloads('subscription.renewed')[0]['data']['order']['id']);
        $this->assertSame(['acme-hooks.test'], $this->sentPayloads('organization.created')[0]['data']['organization']['domains']);
        $this->assertSame($org->id, $this->sentPayloads('organization.created')[0]['data']['organization']['id']);
        $failed = $this->sentPayloads('payment.failed')[0]['data'];
        $this->assertSame('stripe', $failed['gateway']);
        $this->assertSame('Your card was declined.', $failed['reason']);

        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString('SECRETLICENCE00000001', $request->body());
        }
    }

    public function test_expiry_events_fire_once_per_threshold(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        $this->endpoint(['subscription.expiring', 'subscription.expired']);
        Http::fake([self::RECEIVER => Http::response('', 200)]);

        $soon = Subscription::factory()->create(['ends_at' => now()->addDays(5)]);
        Order::whereKey($soon->order_id)->update(['order_status' => 'executed']);
        $ended = Subscription::factory()->create(['ends_at' => now()->subDay()]);
        Order::whereKey($ended->order_id)->update(['order_status' => 'executed']);
        $far = Subscription::factory()->create(['ends_at' => now()->addDays(90)]);
        Order::whereKey($far->order_id)->update(['order_status' => 'executed']);

        $this->artisan('helpdesk:subscription-expiry-events')->assertSuccessful();
        $this->artisan('helpdesk:subscription-expiry-events')->assertSuccessful();

        $expiring = collect($this->sentPayloads('subscription.expiring'))->filter(fn (array $p): bool => in_array($p['data']['order']['id'], [$soon->order_id, $far->order_id], true))->values();
        $this->assertCount(1, $expiring);
        $this->assertSame(7, $expiring[0]['data']['threshold']);
        $this->assertSame($soon->order_id, $expiring[0]['data']['order']['id']);
        $this->assertCount(1, collect($this->sentPayloads('subscription.expired'))->where('data.order.id', $ended->order_id));
    }

    // ── Retries, auto-disable, redelivery, test ────────────────────────────────

    public function test_failed_deliveries_retry_with_backoff_then_give_up(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        Http::fake([self::RECEIVER => Http::response('down', 503)]);

        User::factory()->create(['role' => 'user']);
        $delivery = WebhookDelivery::where('endpoint_id', $endpoint->id)->firstOrFail();
        $this->assertSame(WebhookDelivery::PENDING, $delivery->status);
        $this->assertSame(1, $delivery->attempt);
        $this->assertSame(503, $delivery->response_code);
        $this->assertEqualsWithDelta(now()->addMinute()->timestamp, $delivery->next_attempt_at?->timestamp, 5);

        // Not due yet: nothing happens.
        $this->artisan('helpdesk:webhooks-deliver')->assertSuccessful();
        $this->assertSame(1, $delivery->fresh()?->attempt);

        foreach ([5, 30, 120, 360, 720] as $expectedWait) {
            $this->travelTo($delivery->fresh()?->next_attempt_at?->copy()->addSecond());
            $this->artisan('helpdesk:webhooks-deliver')->assertSuccessful();
            $this->assertEqualsWithDelta(now()->addMinutes($expectedWait)->timestamp, $delivery->fresh()?->next_attempt_at?->timestamp, 5);
        }

        $this->travelTo($delivery->fresh()?->next_attempt_at?->copy()->addSecond());
        $this->artisan('helpdesk:webhooks-deliver')->assertSuccessful();
        $final = $delivery->fresh();
        $this->assertSame(7, $final?->attempt);
        $this->assertSame(WebhookDelivery::FAILED, $final?->status);
        $this->assertNull($final?->next_attempt_at);
        $this->assertSame(7, $endpoint->fresh()?->failure_count);
    }

    public function test_a_retry_that_succeeds_resets_the_failure_count(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        Http::fakeSequence(self::RECEIVER)->push('down', 500)->push('ok', 200);

        User::factory()->create(['role' => 'user']);
        $delivery = WebhookDelivery::where('endpoint_id', $endpoint->id)->firstOrFail();
        $this->travel(2)->minutes();
        $this->artisan('helpdesk:webhooks-deliver')->assertSuccessful();

        $this->assertSame(WebhookDelivery::SUCCESS, $delivery->fresh()?->status);
        $this->assertSame(0, $endpoint->fresh()?->failure_count);
        $this->assertNotNull($endpoint->fresh()?->last_success_at);
    }

    public function test_an_endpoint_that_keeps_failing_is_switched_off(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        // 49 failures in a row, failing for more than disable_after_hours (24).
        $endpoint->forceFill(['failure_count' => 49, 'failing_since' => now()->subHours(25)])->save();
        Http::fake([self::RECEIVER => Http::response('down', 500)]);

        User::factory()->create(['role' => 'user']);

        $endpoint->refresh();
        $this->assertFalse($endpoint->active);
        $this->assertNotNull($endpoint->disabled_at);

        // Re-enabling clears the counter.
        $this->withHeaders($this->bearer($this->hookToken))->patchJson("/v3/helpdesk/webhooks/{$endpoint->id}", ['active' => true])
            ->assertOk()->assertJsonPath('data.active', true)->assertJsonPath('data.failure_count', 0)->assertJsonPath('data.failing_since', null);
    }

    public function test_many_failures_within_a_short_outage_do_not_switch_the_endpoint_off(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        $endpoint->forceFill(['failure_count' => 60, 'failing_since' => now()->subHour()])->save();
        Http::fake([self::RECEIVER => Http::response('down', 500)]);

        User::factory()->create(['role' => 'user']);

        $endpoint->refresh();
        $this->assertTrue($endpoint->active);
        $this->assertSame(61, $endpoint->failure_count);
    }

    public function test_a_backlog_against_a_dead_receiver_costs_one_attempt_per_run(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        foreach (range(1, 60) as $i) {
            WebhookDelivery::create([
                'endpoint_id' => $endpoint->id, 'delivery_id' => (string) Str::uuid(), 'event_id' => 'evt_backlog_'.$i,
                'event' => WebhookEvents::CLIENT_CREATED, 'payload' => ['n' => $i], 'attempt' => 0,
                'status' => WebhookDelivery::PENDING, 'next_attempt_at' => now()->subMinute(),
            ]);
        }
        $receiverUp = false;
        Http::fake([self::RECEIVER => function () use (&$receiverUp) {
            return $receiverUp ? Http::response('ok', 200) : Http::response('down', 503);
        }]);

        $this->artisan('helpdesk:webhooks-deliver')->assertSuccessful();

        Http::assertSentCount(1);
        $endpoint->refresh();
        $this->assertTrue($endpoint->active);
        $this->assertSame(1, $endpoint->failure_count);
        $this->assertNotNull($endpoint->failing_since);
        $this->assertSame(59, WebhookDelivery::where('endpoint_id', $endpoint->id)->where('attempt', 0)->where('status', WebhookDelivery::PENDING)->count());

        // The receiver is back: the next run drains the backlog and clears the failure streak.
        $receiverUp = true;
        $this->artisan('helpdesk:webhooks-deliver')->assertSuccessful();

        $this->assertSame(59, WebhookDelivery::where('endpoint_id', $endpoint->id)->where('status', WebhookDelivery::SUCCESS)->count());
        $this->assertSame(0, $endpoint->fresh()?->failure_count);
        $this->assertNull($endpoint->fresh()?->failing_since);
    }

    public function test_a_dead_endpoints_backlog_does_not_hold_back_other_endpoints(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$dead] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        $live = WebhookEndpoint::create(['url' => 'https://other.example.test/inbound', 'secret' => WebhookSigner::newSecret(), 'events' => ['*'], 'active' => true]);
        // The dead endpoint's backlog is older than the live endpoint's delivery and larger than --limit.
        foreach (range(1, 30) as $i) {
            WebhookDelivery::create([
                'endpoint_id' => $dead->id, 'delivery_id' => (string) Str::uuid(), 'event_id' => 'evt_dead_'.$i,
                'event' => WebhookEvents::CLIENT_CREATED, 'payload' => ['n' => $i], 'attempt' => 0,
                'status' => WebhookDelivery::PENDING, 'next_attempt_at' => now()->subHour(),
            ]);
        }
        $waiting = WebhookDelivery::create([
            'endpoint_id' => $live->id, 'delivery_id' => (string) Str::uuid(), 'event_id' => 'evt_live',
            'event' => WebhookEvents::ORGANIZATION_UPDATED, 'payload' => ['n' => 'live'], 'attempt' => 0,
            'status' => WebhookDelivery::PENDING, 'next_attempt_at' => now()->subMinute(),
        ]);
        Http::fake([
            self::RECEIVER => Http::response('down', 503),
            'https://other.example.test/*' => Http::response('ok', 200),
        ]);

        $this->artisan('helpdesk:webhooks-deliver', ['--limit' => 20])
            ->expectsOutput('2 due deliveries attempted, 1 delivered, 29 deferred.')
            ->assertSuccessful();

        $this->assertSame(WebhookDelivery::SUCCESS, $waiting->fresh()?->status);
        $this->assertSame(1, $dead->fresh()?->failure_count);
        Http::assertSentCount(2);
    }

    public function test_empty_external_refs_go_out_as_a_json_object(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        $this->endpoint([WebhookEvents::ORGANIZATION_UPDATED]);
        Http::fake([self::RECEIVER => Http::response('ok', 200)]);
        $organization = app(OrganizationService::class)->create(['name' => 'Acme Ltd'], $this->admin);

        app(OrganizationService::class)->update($organization, ['notes' => 'Reseller'], $this->admin);

        $bodies = Http::recorded()->map(fn (array $pair): string => $pair[0]->body())
            ->filter(fn (string $body): bool => str_contains($body, '"organization.updated"'))->values();
        $this->assertNotEmpty($bodies);
        $this->assertStringContainsString('"external_refs":{}', $bodies[0]);

        // A redelivery keeps the object too.
        $delivery = WebhookDelivery::where('event', WebhookEvents::ORGANIZATION_UPDATED)->firstOrFail();
        $this->assertStringContainsString('"external_refs":{}', $delivery->body());
        $this->assertSame('{}', json_encode($delivery->envelope()['data']->organization->external_refs));
    }

    public function test_redeliver_and_test_ping(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint, $secret] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        Http::fake([self::RECEIVER => Http::response('', 200)]);
        User::factory()->create(['role' => 'user']);
        $original = WebhookDelivery::where('endpoint_id', $endpoint->id)->firstOrFail();

        $this->hookPost("/v3/helpdesk/webhooks/deliveries/{$original->id}/redeliver")->assertOk();
        $copies = WebhookDelivery::where('event_id', $original->event_id)->get();
        $this->assertCount(2, $copies);
        $this->assertCount(2, $copies->pluck('delivery_id')->unique());

        $this->hookPost("/v3/helpdesk/webhooks/{$endpoint->id}/test")
            ->assertOk()->assertJsonPath('data.delivered', true)->assertJsonPath('data.delivery.event', 'ping');
        Http::assertSent(fn (HttpRequest $r): bool => $r->header('X-Faveo-Event')[0] === 'ping'
            && WebhookSigner::verify($secret, $r->header('X-Faveo-Timestamp')[0], $r->body(), $r->header('X-Faveo-Signature')[0]));

        $this->withHeaders($this->bearer($this->hookToken))->getJson("/v3/helpdesk/webhooks/{$endpoint->id}/deliveries?status=success")
            ->assertOk()->assertJsonPath('data.total', 3);
        // The page size is 1..100: outside that is a 412, as the other list limits are, never silently capped.
        $this->withHeaders($this->bearer($this->hookToken))->getJson("/v3/helpdesk/webhooks/{$endpoint->id}/deliveries?limit=100")
            ->assertOk()->assertJsonPath('data.per_page', 100);
        foreach (['101', '0', 'abc'] as $limit) {
            $this->withHeaders($this->bearer($this->hookToken))->getJson("/v3/helpdesk/webhooks/{$endpoint->id}/deliveries?limit={$limit}")
                ->assertStatus(412)->assertJsonStructure(['message' => ['limit']]);
        }
        $this->withHeaders($this->bearer($this->hookToken))->getJson("/v3/helpdesk/webhooks/{$endpoint->id}/deliveries?limit=")
            ->assertOk()->assertJsonPath('data.per_page', 20);

        $rotated = (string) $this->hookPost("/v3/helpdesk/webhooks/{$endpoint->id}/rotate-secret")->assertOk()->json('data.secret');
        $this->assertNotSame($secret, $rotated);
        $this->assertSame($rotated, $endpoint->fresh()?->secret);
    }

    public function test_a_failed_test_ping_says_why(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        Http::fake([self::RECEIVER => Http::response('down', 500)]);

        $this->hookPost("/v3/helpdesk/webhooks/{$endpoint->id}/test")
            ->assertOk()->assertJsonPath('data.delivered', false)->assertJsonPath('data.response_code', 500)
            ->assertJsonPath('data.error', 'http_500')
            ->assertJsonPath('message', 'The test delivery failed. The endpoint answered with HTTP 500.');

        Http::fake([self::RECEIVER => fn () => throw new ConnectionException('cURL error 7: Failed to connect to hooks.example.test port 443: Connection refused')]);
        $this->hookPost("/v3/helpdesk/webhooks/{$endpoint->id}/test")
            ->assertOk()->assertJsonPath('data.delivered', false)->assertJsonPath('data.response_code', null)
            ->assertJsonPath('data.error', 'connection_refused')
            ->assertJsonPath('message', 'The test delivery failed. The endpoint refused the connection.');
    }

    public function test_transport_errors_are_shown_in_plain_words_never_raw(): void
    {
        config(['helpdesk.webhooks.allow_private' => true, 'helpdesk.webhooks.timeout' => 10]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        $raw = 'cURL error 28: Connection timed out after 10002 milliseconds (see https://curl.se/libcurl/c/libcurl-errors.html) for '.self::RECEIVER;
        Http::fake([self::RECEIVER => fn () => throw new ConnectionException($raw)]);

        $test = $this->hookPost("/v3/helpdesk/webhooks/{$endpoint->id}/test")->assertOk()
            ->assertJsonPath('data.error', 'timeout')
            ->assertJsonPath('data.error_message', 'The endpoint did not answer within 10 seconds.')
            ->assertJsonPath('message', 'The test delivery failed. The endpoint did not answer within 10 seconds.');
        $this->assertStringNotContainsString('cURL', (string) $test->getContent());
        $this->assertSame('timeout', WebhookDelivery::where('endpoint_id', $endpoint->id)->latest('id')->value('error'));

        // Rows written before codes were stored still read plainly in the log.
        WebhookDelivery::where('endpoint_id', $endpoint->id)->update(['error' => $raw]);
        $log = $this->withHeaders($this->bearer($this->hookToken))->getJson("/v3/helpdesk/webhooks/{$endpoint->id}/deliveries")->assertOk()
            ->assertJsonPath('data.data.0.error_message', 'The endpoint did not answer within 10 seconds.');
        $this->assertSame($raw, $log->json('data.data.0.error'));

        $this->assertSame([
            'unresolvable_host', 'tls_error', 'empty_reply', 'connection_failed',
        ], array_map(WebhookErrors::fromTransport(...), [
            'cURL error 6: Could not resolve host: hooks.example.test',
            'cURL error 60: SSL certificate problem: unable to get local issuer certificate',
            'cURL error 52: Empty reply from server',
            'cURL error 56: Recv failure: Connection reset by peer',
        ]));
        $this->assertSame('The endpoint points to a private, loopback or reserved address, which is not allowed.', WebhookErrors::describe('blocked: private_address'));
        $this->assertSame('Not sent: the endpoint was turned off.', WebhookErrors::describe('endpoint_disabled'));
        $this->assertNull(WebhookErrors::describe(null));
    }

    public function test_a_delivered_test_clears_failing_and_records_the_success(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        $endpoint->forceFill(['failure_count' => 33, 'failing_since' => now()->subHours(3), 'last_success_at' => null])->save();

        // A failed test is manual: it neither adds a failure nor clears the old ones.
        Http::fakeSequence(self::RECEIVER)->push('down', 503)->push('', 200);
        $this->hookPost("/v3/helpdesk/webhooks/{$endpoint->id}/test")->assertOk()->assertJsonPath('data.delivered', false);
        $endpoint->refresh();
        $this->assertSame(33, $endpoint->failure_count);
        $this->assertNotNull($endpoint->failing_since);
        $this->assertNull($endpoint->last_success_at);

        // Once the receiver is fixed, a delivered test shows it as healthy.
        $this->hookPost("/v3/helpdesk/webhooks/{$endpoint->id}/test")->assertOk()
            ->assertJsonPath('data.delivered', true)
            ->assertJsonPath('data.endpoint.failure_count', 0)
            ->assertJsonPath('data.endpoint.failing_since', null);
        $endpoint->refresh();
        $this->assertSame(0, $endpoint->failure_count);
        $this->assertNull($endpoint->failing_since);
        $this->assertNotNull($endpoint->last_success_at);
        $this->assertNotNull(collect($this->withHeaders($this->bearer($this->hookToken))->getJson('/v3/helpdesk/webhooks')->assertOk()->json('data.endpoints'))->firstWhere('id', $endpoint->id)['last_success_at']);
    }

    public function test_a_pending_delivery_is_not_redelivered(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        Http::fake([self::RECEIVER => Http::response('', 200)]);
        User::factory()->create(['role' => 'user']);
        $original = WebhookDelivery::where('endpoint_id', $endpoint->id)->firstOrFail();
        $original->update(['status' => WebhookDelivery::PENDING, 'delivered_at' => null]);

        // Still on its way: a second copy would reach the receiver twice.
        $this->hookPost("/v3/helpdesk/webhooks/deliveries/{$original->id}/redeliver")
            ->assertStatus(409)->assertJsonPath('code', 'delivery_pending')->assertJsonPath('data.delivery_id', $original->delivery_id);
        $this->assertSame(1, WebhookDelivery::where('event_id', $original->event_id)->count());

        // Once it failed it can be sent again, but only once while that copy is pending.
        $original->update(['status' => WebhookDelivery::FAILED]);
        $copy = WebhookDelivery::where('event_id', $original->event_id)->count();
        $this->hookPost("/v3/helpdesk/webhooks/deliveries/{$original->id}/redeliver")->assertOk();
        WebhookDelivery::where('event_id', $original->event_id)->where('id', '!=', $original->id)->update(['status' => WebhookDelivery::PENDING]);
        $this->hookPost("/v3/helpdesk/webhooks/deliveries/{$original->id}/redeliver")->assertStatus(409);
        $this->assertSame($copy + 1, WebhookDelivery::where('event_id', $original->event_id)->count());
    }

    public function test_every_endpoint_payload_carries_the_real_delivery_counts(): void
    {
        [$endpoint] = $this->endpoint();
        $make = fn (string $status) => WebhookDelivery::create([
            'endpoint_id' => $endpoint->id, 'delivery_id' => (string) Str::uuid(), 'event_id' => 'evt_'.Str::lower((string) Str::ulid()),
            'event' => WebhookEvents::CLIENT_CREATED, 'payload' => [], 'attempt' => 1, 'status' => $status,
            'next_attempt_at' => $status === WebhookDelivery::PENDING ? now()->addHour() : null,
        ]);
        foreach ([WebhookDelivery::PENDING, WebhookDelivery::PENDING, WebhookDelivery::PENDING, WebhookDelivery::FAILED, WebhookDelivery::FAILED, WebhookDelivery::SUCCESS] as $status) {
            $make($status);
        }

        $this->withHeaders($this->bearer($this->hookToken))->getJson('/v3/helpdesk/webhooks')
            ->assertOk()->assertJsonPath('data.endpoints.0.pending_count', 3)->assertJsonPath('data.endpoints.0.failed_count', 2);
        $this->withHeaders($this->bearer($this->hookToken))->patchJson("/v3/helpdesk/webhooks/{$endpoint->id}", ['description' => 'Acme helpdesk'])
            ->assertOk()->assertJsonPath('data.description', 'Acme helpdesk')
            ->assertJsonPath('data.pending_count', 3)->assertJsonPath('data.failed_count', 2);
        $this->hookPost("/v3/helpdesk/webhooks/{$endpoint->id}/rotate-secret")
            ->assertOk()->assertJsonPath('data.pending_count', 3)->assertJsonPath('data.failed_count', 2);
    }

    public function test_switching_an_endpoint_off_closes_its_queued_deliveries(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint([WebhookEvents::CLIENT_CREATED]);
        $other = WebhookEndpoint::create(['url' => 'https://other.example.test/hook', 'secret' => WebhookSigner::newSecret(), 'events' => ['*'], 'active' => true]);
        $endpoint->forceFill(['failure_count' => 49, 'failing_since' => now()->subHours(25)])->save();
        Http::fake([self::RECEIVER => Http::response('down', 500), 'https://other.example.test/*' => Http::response('down', 500)]);

        // One delivery is queued but not tried yet; the next event's failed attempt switches the endpoint off.
        $queued = WebhookDelivery::create([
            'endpoint_id' => $endpoint->id, 'delivery_id' => (string) Str::uuid(), 'event_id' => 'evt_queued',
            'event' => WebhookEvents::CLIENT_CREATED, 'payload' => [], 'attempt' => 0, 'status' => WebhookDelivery::PENDING,
            'next_attempt_at' => now()->addMinute(),
        ]);
        User::factory()->create(['role' => 'user']);

        $this->assertFalse($endpoint->refresh()->active);
        // Nothing will be sent while it is off, so nothing stays "pending" with a next attempt that never comes.
        $this->assertSame(0, WebhookDelivery::where('endpoint_id', $endpoint->id)->where('status', WebhookDelivery::PENDING)->count());
        $this->assertTrue(WebhookDelivery::where('endpoint_id', $endpoint->id)->get()
            ->every(fn (WebhookDelivery $d): bool => $d->status === WebhookDelivery::FAILED && $d->next_attempt_at === null));
        // The one never tried says why it was not sent; the one tried keeps the reason it failed.
        $this->assertSame(WebhookErrors::ENDPOINT_DISABLED, $queued->refresh()->error);
        $this->assertSame('http_500', WebhookDelivery::where('endpoint_id', $endpoint->id)->whereKeyNot($queued->id)->value('error'));
        // Another endpoint's queue is left alone.
        $this->assertGreaterThan(0, WebhookDelivery::where('endpoint_id', $other->id)->where('status', WebhookDelivery::PENDING)->count());

        // Turned off by a person: the same.
        $other->update(['active' => false]);
        $this->assertSame(0, WebhookDelivery::where('endpoint_id', $other->id)->where('status', WebhookDelivery::PENDING)->count());
        $this->withHeaders($this->bearer($this->hookToken))->getJson("/v3/helpdesk/webhooks/{$other->id}/deliveries?status=pending")
            ->assertOk()->assertJsonCount(0, 'data.data');
    }

    public function test_a_disabled_endpoint_receives_nothing(): void
    {
        config(['helpdesk.webhooks.allow_private' => true]);
        [$endpoint] = $this->endpoint();
        $endpoint->update(['active' => false]);
        Http::fake();

        User::factory()->create(['role' => 'user']);

        Http::assertNothingSent();
        $this->assertSame(0, WebhookDelivery::count());
    }
}
