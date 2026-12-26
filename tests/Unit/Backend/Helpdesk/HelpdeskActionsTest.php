<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use App\Comment;
use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Model\Helpdesk\IdempotencyKey;
use App\Model\Helpdesk\InvoicePaymentLink;
use App\Model\License\LicensePermission;
use App\Model\License\LicenseType;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Organization\Organization;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\Helpdesk\HelpdeskScopes;
use App\Services\Payment\AutoRenewalActivationService;
use App\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

class HelpdeskActionsTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private User $admin;

    private User $client;

    private string $actionToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerV3Routes();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->client = User::factory()->create(['role' => 'user', 'email' => 'jane.doe@acme-actions.test', 'country' => 'US']);
        $this->actionToken = $this->issueToken($this->admin, [HelpdeskScopes::READ, HelpdeskScopes::INVOICES, HelpdeskScopes::SUBSCRIPTIONS], HelpdeskScopes::TOKEN_PREFIX.'Actions');
        Setting::where('id', 1)->update(['sending_status' => 1]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function action(string $uri, array $body = [], ?string $key = null, ?string $token = null): TestResponse
    {
        $headers = $this->bearer($token ?? $this->actionToken) + [
            'Idempotency-Key' => $key ?? (string) Str::uuid(),
            'X-Faveo-Agent' => json_encode(['id' => 12, 'name' => 'Agent Smith', 'email' => 'agent@helpdesk.example.test']),
        ];

        return $this->withHeaders($headers)->postJson($uri, $body);
    }

    private function pendingInvoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->create($attributes + ['user_id' => $this->client->id, 'grand_total' => '1180.00', 'currency' => 'USD', 'status' => 'pending']);
    }

    private function sentTo(SendEmail $job): string
    {
        return (string) (fn () => $this->to)->call($job);
    }

    // ── Idempotency ────────────────────────────────────────────────────────────

    public function test_a_post_without_an_idempotency_key_is_refused(): void
    {
        $invoice = $this->pendingInvoice();

        $this->withHeaders($this->bearer($this->actionToken))->postJson("/v3/helpdesk/invoices/{$invoice->id}/send")
            ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
    }

    public function test_the_same_key_replays_the_first_response_and_sends_once(): void
    {
        Bus::fake([SendEmail::class]);
        $invoice = $this->pendingInvoice();

        $first = $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", [], 'key-send-1')->assertOk();
        $second = $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", [], 'key-send-1')->assertOk();

        $second->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json(), $second->json());
        Bus::assertDispatchedTimes(SendEmail::class, 1);
    }

    public function test_the_same_key_with_another_body_or_while_running_is_a_conflict(): void
    {
        Bus::fake([SendEmail::class]);
        $invoice = $this->pendingInvoice();

        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", [], 'key-send-2')->assertOk();
        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", ['note' => 'different'], 'key-send-2')
            ->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');

        $tokenId = DB::table('oauth_access_tokens')->where('user_id', $this->admin->id)->value('id');
        IdempotencyKey::create(['owner' => 'token:'.$tokenId, 'idempotency_key' => 'key-running', 'request_hash' => str_repeat('0', 64)]);
        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", [], 'key-running')->assertStatus(409);
    }

    public function test_keys_belong_to_the_token_that_sent_them(): void
    {
        Bus::fake([SendEmail::class]);
        $invoice = $this->pendingInvoice();
        $other = $this->issueToken(User::factory()->create(['role' => 'admin']), [HelpdeskScopes::INVOICES], HelpdeskScopes::TOKEN_PREFIX.'Other');

        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", [], 'shared-key')->assertOk();
        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", [], 'shared-key', $other)->assertOk()->assertHeaderMissing('Idempotent-Replayed');

        Bus::assertDispatchedTimes(SendEmail::class, 2);
    }

    // ── Scopes ─────────────────────────────────────────────────────────────────

    public function test_actions_need_their_scope(): void
    {
        $readOnly = $this->issueToken($this->admin, [HelpdeskScopes::READ], HelpdeskScopes::TOKEN_PREFIX.'Read');
        $invoice = $this->pendingInvoice();
        $order = Order::factory()->create(['client' => $this->client->id]);

        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", [], null, $readOnly)->assertStatus(403)->assertJsonPath('code', 'token_scope_insufficient');
        $this->action("/v3/helpdesk/orders/{$order->id}/extend", ['days' => 5], null, $readOnly)->assertStatus(403);
    }

    public function test_a_client_token_cannot_use_actions(): void
    {
        $clientToken = $this->issueToken($this->client);
        $invoice = $this->pendingInvoice();

        $response = $this->action("/v3/helpdesk/invoices/{$invoice->id}/payment-link", [], null, $clientToken);

        $this->assertNotSame(200, $response->status());
        $this->assertSame(0, InvoicePaymentLink::where('invoice_id', $invoice->id)->count());
    }

    // ── Resend invoice ─────────────────────────────────────────────────────────

    public function test_resend_invoice_mails_the_client_and_is_audited(): void
    {
        Bus::fake([SendEmail::class]);
        $invoice = $this->pendingInvoice();

        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", ['note' => 'Customer asked again'])
            ->assertOk()
            ->assertJsonPath('data.invoice_id', $invoice->id)
            ->assertJsonPath('data.sent_to', 'jane.doe@acme-actions.test');

        Bus::assertDispatched(SendEmail::class, fn (SendEmail $job): bool => $this->sentTo($job) === 'jane.doe@acme-actions.test');
        $activity = Activity::where('log_name', 'helpdesk')->latest('id')->firstOrFail();
        $this->assertSame($this->admin->id, (int) $activity->causer_id);
        $this->assertSame('invoice_sent', $activity->properties['action']);
        $this->assertSame('Agent Smith', $activity->properties['agent']['name']);
    }

    public function test_resend_to_an_organisation_member_only(): void
    {
        Bus::fake([SendEmail::class]);
        $invoice = $this->pendingInvoice();
        $colleague = User::factory()->create(['role' => 'user', 'email' => 'billing@acme-actions.test']);
        $org = Organization::factory()->create();
        $org->members()->attach([$this->client->id => ['role' => 'member'], $colleague->id => ['role' => 'billing_contact']]);

        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", ['to' => 'BILLING@acme-actions.test'])
            ->assertOk()->assertJsonPath('data.sent_to', 'billing@acme-actions.test');
        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send", ['to' => 'stranger@elsewhere.test'])
            ->assertStatus(422)->assertJsonPath('code', 'recipient_not_allowed');
    }

    public function test_resend_reports_mail_off_and_throttles(): void
    {
        Bus::fake([SendEmail::class]);
        $invoice = $this->pendingInvoice();
        RateLimiter::clear('helpdesk-invoice-send:'.$invoice->id);

        Setting::where('id', 1)->update(['sending_status' => 0]);
        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send")->assertStatus(422)->assertJsonPath('code', 'mail_not_configured');

        Setting::where('id', 1)->update(['sending_status' => 1]);
        for ($i = 0; $i < 3; $i++) {
            $this->action("/v3/helpdesk/invoices/{$invoice->id}/send")->assertOk();
        }
        $this->action("/v3/helpdesk/invoices/{$invoice->id}/send")
            ->assertStatus(429)->assertJsonPath('code', 'too_many_sends')->assertHeader('Retry-After');
        RateLimiter::clear('helpdesk-invoice-send:'.$invoice->id);
    }

    public function test_resend_unknown_invoice_is_404(): void
    {
        $this->action('/v3/helpdesk/invoices/987654321/send')->assertStatus(404)->assertJsonPath('code', 'not_found');
    }

    // ── Payment links ──────────────────────────────────────────────────────────

    public function test_payment_link_is_signed_stored_hashed_and_listable(): void
    {
        $invoice = $this->pendingInvoice();

        $response = $this->action("/v3/helpdesk/invoices/{$invoice->id}/payment-link", ['expires_in_hours' => 48])->assertOk();

        $url = (string) $response->json('data.url');
        $this->assertStringContainsString('/pay/invoice/'.$invoice->id.'?', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringNotContainsString('/v3/', $url);
        $response->assertJsonPath('data.amount_due', '1180.00')->assertJsonPath('data.currency', 'USD');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $link = InvoicePaymentLink::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(hash('sha256', (string) $query['link']), $link->nonce_hash);
        $this->assertEqualsWithDelta(now()->addHours(48)->timestamp, $link->expires_at->timestamp, 5);

        $this->withHeaders($this->bearer($this->actionToken))->getJson("/v3/helpdesk/invoices/{$invoice->id}/payment-links")
            ->assertOk()->assertJsonPath('data.payment_links.0.status', 'active')
            ->assertJsonMissingPath('data.payment_links.0.nonce_hash');
    }

    public function test_payment_link_for_a_paid_invoice_is_refused(): void
    {
        $invoice = $this->pendingInvoice(['status' => 'success', 'grand_total' => '0.00']);

        $this->action("/v3/helpdesk/invoices/{$invoice->id}/payment-link")
            ->assertStatus(422)->assertJsonPath('code', 'invoice_already_paid');
    }

    public function test_payment_link_can_be_emailed_and_revoked(): void
    {
        Bus::fake([SendEmail::class]);
        $invoice = $this->pendingInvoice();

        $url = (string) $this->action("/v3/helpdesk/invoices/{$invoice->id}/payment-link", ['send_email' => true])
            ->assertOk()->assertJsonPath('data.sent_to', 'jane.doe@acme-actions.test')->json('data.url');
        Bus::assertDispatched(SendEmail::class, fn (SendEmail $job): bool => ((fn () => $this->replace)->call($job)['invoiceurl'] ?? null) === $url);

        $link = InvoicePaymentLink::where('invoice_id', $invoice->id)->firstOrFail();
        $this->withHeaders($this->bearer($this->actionToken))->deleteJson("/v3/helpdesk/payment-links/{$link->id}")
            ->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->assertNotNull($link->fresh()?->revoked_at);
    }

    // ── Renewal invoice ────────────────────────────────────────────────────────

    /**
     * @return array{0: Order, 1: Subscription}
     */
    private function renewableOrder(): array
    {
        $sub = Subscription::factory()->create(['user_id' => $this->client->id, 'is_deleted' => 0]);
        Order::whereKey($sub->order_id)->update(['client' => $this->client->id, 'order_status' => 'executed']);
        PlanPrice::where('plan_id', $sub->plan_id)->delete();
        PlanPrice::factory()->create(['plan_id' => $sub->plan_id, 'currency' => 'USD', 'renew_price' => 50, 'no_of_agents' => 0]);

        return [Order::findOrFail($sub->order_id), $sub];
    }

    public function test_renewal_invoice_is_created_pending_without_extending_dates(): void
    {
        [$order, $sub] = $this->renewableOrder();
        $endsBefore = (string) $sub->fresh()?->ends_at;

        $response = $this->action("/v3/helpdesk/orders/{$order->id}/renewal-invoice", ['payment_link' => true, 'reference' => 'Ticket #4411'])
            ->assertOk()
            ->assertJsonPath('data.existing', false)
            ->assertJsonPath('data.invoice.status', 'pending')
            ->assertJsonPath('data.invoice.currency', 'USD');

        $invoiceId = (int) $response->json('data.invoice.id');
        $this->assertSame((int) $order->id, (int) DB::table('order_invoice_relations')->where('invoice_id', $invoiceId)->value('order_id'));
        $this->assertStringContainsString('/pay/invoice/'.$invoiceId.'?', (string) $response->json('data.payment_link.url'));
        $this->assertSame($endsBefore, (string) $sub->fresh()?->ends_at);

        $note = Comment::where('user_id', $this->client->id)->latest('id')->firstOrFail();
        $this->assertSame('helpdesk', $note->meta['source']);
        $this->assertSame('Ticket #4411', $note->meta['reference']);

        // A second request (new key) hands back the open invoice instead of a duplicate.
        $this->action("/v3/helpdesk/orders/{$order->id}/renewal-invoice")
            ->assertOk()->assertJsonPath('data.existing', true)->assertJsonPath('data.invoice.id', $invoiceId);
    }

    public function test_renewal_invoice_is_blocked_for_a_terminated_order(): void
    {
        [$order] = $this->renewableOrder();
        $order->update(['order_status' => 'Terminated']);

        $this->action("/v3/helpdesk/orders/{$order->id}/renewal-invoice")
            ->assertStatus(422)->assertJsonPath('code', 'renewal_blocked');
    }

    // ── Cancel subscription ────────────────────────────────────────────────────

    public function test_cancel_at_end_of_term_stops_renewal_at_the_gateway(): void
    {
        [$order, $sub] = $this->renewableOrder();
        Subscription::whereKey($sub->id)->update(['is_subscribed' => 1, 'autoRenew_status' => 3, 'subscribe_id' => 'sub_test_1']);

        $autoRenewal = Mockery::mock(AutoRenewalActivationService::class);
        $autoRenewal->shouldReceive('deactivate')->once()->withArgs(fn (Subscription $s, bool $cancelAtGateway): bool => $s->id === $sub->id && $cancelAtGateway)
            ->andReturnUsing(function (Subscription $s): void {
                Subscription::whereKey($s->id)->update(['is_subscribed' => 0, 'autoRenew_status' => 0]);
            });
        $this->app->instance(AutoRenewalActivationService::class, $autoRenewal);

        $this->action("/v3/helpdesk/orders/{$order->id}/cancel-subscription", ['when' => 'end_of_term', 'reason' => 'moved_to_cloud'])
            ->assertOk()
            ->assertJsonPath('data.auto_renew_state', 'inactive')
            ->assertJsonPath('data.access_until', \Illuminate\Support\Carbon::parse($sub->ends_at)->toJSON());

        $this->assertStringContainsString('moved_to_cloud', (string) Comment::where('user_id', $this->client->id)->latest('id')->value('description'));
        $this->action("/v3/helpdesk/orders/{$order->id}/cancel-subscription", ['when' => 'end_of_term'])
            ->assertStatus(422)->assertJsonPath('code', 'already_cancelled');
    }

    public function test_immediate_cancel_is_off_by_default(): void
    {
        [$order] = $this->renewableOrder();

        $this->action("/v3/helpdesk/orders/{$order->id}/cancel-subscription", ['when' => 'now'])
            ->assertStatus(422)->assertJsonPath('code', 'immediate_cancel_disabled');

        config(['helpdesk.allow_immediate_cancel' => true]);
        $this->action("/v3/helpdesk/orders/{$order->id}/cancel-subscription", ['when' => 'now'])->assertOk();
        $this->assertTrue(\Illuminate\Support\Carbon::parse(Subscription::where('order_id', $order->id)->value('ends_at'))->lte(now()));
    }

    public function test_cancel_validates_when(): void
    {
        [$order] = $this->renewableOrder();

        $this->action("/v3/helpdesk/orders/{$order->id}/cancel-subscription", ['when' => 'tomorrow'])->assertStatus(412);
    }

    // ── Extend ─────────────────────────────────────────────────────────────────

    /**
     * @param  list<string>  $permissions
     */
    private function licensedOrder(array $permissions): array
    {
        $type = LicenseType::factory()->create();
        foreach ($permissions as $name) {
            $type->permissions()->attach(LicensePermission::firstOrCreate(['permissions' => $name])->id);
        }
        $product = Product::factory()->create(['type' => $type->id]);
        $order = Order::factory()->create(['product' => $product->id, 'client' => $this->client->id, 'order_status' => 'executed']);
        $sub = Subscription::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'user_id' => $this->client->id, 'is_deleted' => 0]);

        return [$order, $sub];
    }

    public function test_extend_pushes_permitted_dates_out(): void
    {
        [$order, $sub] = $this->licensedOrder(['Generate License Expiry Date', 'Generate Updates Expiry Date']);
        $ends = \Illuminate\Support\Carbon::parse($sub->ends_at);

        $this->action("/v3/helpdesk/orders/{$order->id}/extend", ['days' => 14, 'fields' => ['ends_at', 'update_ends_at']])
            ->assertOk()->assertJsonPath('data.days', 14);

        $this->assertSame($ends->copy()->addDays(14)->toDateString(), \Illuminate\Support\Carbon::parse($sub->fresh()?->ends_at)->toDateString());
    }

    public function test_empty_optional_action_fields_count_as_not_sent(): void
    {
        [$order] = $this->licensedOrder(['Generate License Expiry Date', 'Generate Updates Expiry Date']);

        // "fields": "" is the same as leaving fields out (every date), never a server error.
        $omitted = $this->action("/v3/helpdesk/orders/{$order->id}/extend", ['days' => 3]);
        $empty = $this->action("/v3/helpdesk/orders/{$order->id}/extend", ['days' => 3, 'fields' => '', 'reason' => '']);
        $this->assertNotSame(500, $empty->status());
        $this->assertSame($omitted->status(), $empty->status());
        $this->assertSame($omitted->json('code'), $empty->json('code'));
    }

    public function test_extend_refuses_dates_the_licence_type_does_not_allow_and_large_values(): void
    {
        [$order, $sub] = $this->licensedOrder(['Generate License Expiry Date']);
        $ends = (string) $sub->fresh()?->ends_at;

        $this->action("/v3/helpdesk/orders/{$order->id}/extend", ['days' => 14, 'fields' => ['ends_at', 'support_ends_at']])
            ->assertStatus(422)->assertJsonPath('code', 'field_not_permitted')->assertJsonPath('data.fields', ['support_ends_at']);
        $this->assertSame($ends, (string) $sub->fresh()?->ends_at);

        $this->action("/v3/helpdesk/orders/{$order->id}/extend", ['days' => 91])->assertStatus(412);
    }

    // ── Reissue ────────────────────────────────────────────────────────────────

    public function test_reissue_frees_the_licence_binding(): void
    {
        [$order] = $this->licensedOrder([]);
        $order->update(['domain' => 'helpdesk.acme-actions.test']);

        $this->action("/v3/helpdesk/orders/{$order->id}/reissue-licence", ['reason' => 'Server moved'])->assertOk();

        $this->assertSame('', (string) $order->fresh()?->domain);
        $activity = Activity::where('log_name', 'helpdesk')->latest('id')->firstOrFail();
        $this->assertSame('licence_reissued', $activity->properties['action']);
    }

    public function test_actions_refuse_a_reference_url_that_is_not_http_and_keep_a_valid_one_on_the_note(): void
    {
        [$order, $sub] = $this->licensedOrder(['Generate License Expiry Date', 'Generate Updates Expiry Date']);
        $ends = (string) $sub->fresh()?->ends_at;

        foreach ([
            "/v3/helpdesk/orders/{$order->id}/extend" => ['days' => 3],
            "/v3/helpdesk/orders/{$order->id}/reissue-licence" => [],
            "/v3/helpdesk/orders/{$order->id}/cancel-subscription" => ['when' => 'end_of_term'],
            "/v3/helpdesk/orders/{$order->id}/renewal-invoice" => [],
        ] as $uri => $body) {
            $this->action($uri, [...$body, 'reference_url' => 'javascript:alert(1)'])
                ->assertStatus(412)->assertJsonStructure(['message' => ['reference_url']]);
        }
        // Refused before anything was done.
        $this->assertSame($ends, (string) $sub->fresh()?->ends_at);
        $this->assertSame(0, Comment::where('user_id', $this->client->id)->count());

        $this->action("/v3/helpdesk/orders/{$order->id}/extend", ['days' => 3, 'fields' => ['ends_at'], 'reference' => 'Ticket #77', 'reference_url' => 'https://desk.example.test/tickets/77'])->assertOk();
        $this->assertSame(
            ['source' => 'helpdesk', 'reference' => 'Ticket #77', 'reference_url' => 'https://desk.example.test/tickets/77'],
            Comment::where('user_id', $this->client->id)->latest('id')->firstOrFail()->meta,
        );
    }

    public function test_actions_on_unknown_orders_are_404(): void
    {
        $this->action('/v3/helpdesk/orders/987654321/extend', ['days' => 3])->assertStatus(404)->assertJsonPath('code', 'not_found');
    }
}
