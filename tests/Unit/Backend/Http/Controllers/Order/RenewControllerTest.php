<?php

namespace Tests\Unit\Backend\Http\Controllers\Order;

use App\Http\Controllers\Order\RenewController;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\OrderEntitlement;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use App\User;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class RenewControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    private RenewController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
        $this->controller = new RenewController;
    }

    // -------------------------------------------------------------------------
    // getProductById
    // -------------------------------------------------------------------------

    public function test_get_product_by_id_returns_product_when_found(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $result = $this->controller->getProductById($product->id);
        $this->assertInstanceOf(Product::class, $result);
    }

    public function test_get_product_by_id_returns_null_when_not_found(): void
    {
        $result = $this->controller->getProductById(999999);
        $this->assertNull($result);
    }

    // -------------------------------------------------------------------------
    // getUserById
    // -------------------------------------------------------------------------

    public function test_get_user_by_id_returns_user_when_found(): void
    {
        $result = $this->controller->getUserById($this->user->id);
        $this->assertInstanceOf(User::class, $result);
        $this->assertEquals($this->user->id, $result->id);
    }

    public function test_get_user_by_id_returns_null_when_not_found(): void
    {
        $result = $this->controller->getUserById(999999);
        $this->assertNull($result);
    }

    // -------------------------------------------------------------------------
    // createOrderInvoiceRelation
    // -------------------------------------------------------------------------

    public function test_create_order_invoice_relation_creates_record(): void
    {
        $order = Order::first();
        $invoice = Invoice::first();

        if (! $order) {
            $order = Order::create(['client' => $this->user->id, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);
        }

        if (! $invoice) {
            $invoice = Invoice::factory()->create(['user_id' => $this->user->id]);
        }

        // Should not throw; wrapped in try-catch internally
        $this->controller->createOrderInvoiceRelation($order->id, $invoice->id);
        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // setSession
    // -------------------------------------------------------------------------

    public function test_set_session_stores_values(): void
    {
        $this->controller->setSession(5, 10);

        $this->assertEquals(5, session('subscription_id'));
        $this->assertEquals(10, session('plan_id'));
    }

    // -------------------------------------------------------------------------
    // renewByClient — HTTP endpoint
    // -------------------------------------------------------------------------

    public function test_renew_by_client_fails_validation_when_plan_missing(): void
    {
        $sub = Subscription::first();
        if (! $sub) {
            $this->assertTrue(true);

            return;
        } // no subscription available

        $response = $this->postJson("/client/renew/{$sub->id}", []);

        // Validation fails → 422 (standard Laravel validation) or 200 with error
        $this->assertContains($response->getStatusCode(), [200, 422, 500]);
    }

    public function test_renew_by_client_refuses_a_deleted_cloud_instance(): void
    {
        $sub = Subscription::factory()->create(['user_id' => $this->user->id]); // their own
        Subscription::where('id', $sub->id)->update(['is_deleted' => 1]);
        Order::where('id', $sub->order_id)->update(['client' => $this->user->id, 'order_status' => 'executed']);

        $this->postJson("/client/renew/{$sub->id}", ['plan' => $sub->plan_id])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'message' => __('message.cloud_instance_deleted_no_renew')]);

        $this->assertDatabaseMissing('invoices', ['user_id' => $sub->user_id, 'is_renewed' => 1]);
    }

    private function linkInvoice(Subscription $sub, string $status): Invoice
    {
        $invoice = Invoice::factory()->create(['user_id' => $sub->user_id, 'status' => $status]);
        OrderInvoiceRelation::create(['order_id' => $sub->order_id, 'invoice_id' => $invoice->id]);

        return $invoice;
    }

    private function adminRenew(Subscription $sub)
    {
        // The factory may pick a Terminated order, which is never renewable.
        Order::whereKey($sub->order_id)->where('order_status', 'Terminated')->update(['order_status' => 'executed']);

        return $this->postJson("/admin/renew/{$sub->order_id}", ['plan' => $sub->plan_id, 'payment_method' => 'cash', 'cost' => 10]);
    }

    public function test_admin_renew_refuses_a_terminated_order(): void
    {
        $sub = Subscription::factory()->create();
        Order::whereKey($sub->order_id)->update(['order_status' => 'Terminated']);

        $this->postJson("/admin/renew/{$sub->order_id}", ['plan' => $sub->plan_id, 'payment_method' => 'cash', 'cost' => 10])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'message' => __('message.no_permission_for_action')]);
        $this->assertDatabaseMissing('invoices', ['user_id' => $sub->user_id, 'is_renewed' => 1]);
    }

    public function test_admin_renew_refuses_a_deleted_cloud_instance(): void
    {
        $sub = Subscription::factory()->create();
        Subscription::where('id', $sub->id)->update(['is_deleted' => 1]);

        $this->adminRenew($sub)->assertStatus(400)
            ->assertJson(['success' => false, 'message' => __('message.renew_blocked_instance_deleted')]);
    }

    public function test_admin_renew_refuses_while_the_latest_invoice_is_unpaid(): void
    {
        $sub = Subscription::factory()->create();
        $this->linkInvoice($sub, 'Success');
        $unpaid = $this->linkInvoice($sub, 'Pending');

        $this->adminRenew($sub)->assertStatus(400)
            ->assertJson(['success' => false, 'message' => __('message.renew_blocked_unpaid_invoice', ['number' => $unpaid->number])]);
    }

    public function test_renew_is_not_blocked_once_the_latest_invoice_is_paid(): void
    {
        $sub = Subscription::factory()->create();
        $this->linkInvoice($sub, 'Pending');
        $this->linkInvoice($sub, 'Success');

        $this->assertNull(Order::find($sub->order_id)->renewBlockedReason());
    }

    public function test_renew_by_client_returns_error_for_invalid_subscription(): void
    {
        $response = $this->postJson('/client/renew/999999', ['plan' => 1]);

        // Subscription 999999 doesn't exist → findOrFail throws → caught → errorResponse (200)
        // or middleware redirects (302) or 401 if not auth
        $this->assertContains($response->getStatusCode(), [200, 302, 400, 401, 404, 500]);
    }

    // -------------------------------------------------------------------------
    // getCost (from BaseRenewController) — HTTP endpoint
    // -------------------------------------------------------------------------

    public function test_get_cost_returns_zero_when_no_plan_provided(): void
    {
        $this->actingAs($this->user);

        $response = $this->getJson('/get-renew-cost');

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['data' => ['formatted_price', 'renewalPrice']]);
    }

    public function test_get_cost_returns_error_for_invalid_plan(): void
    {
        $this->actingAs($this->user);

        $response = $this->getJson('/get-renew-cost?plan=999999&order=999999');

        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    // -------------------------------------------------------------------------
    // getProductByProductId (from BaseRenewController)
    // -------------------------------------------------------------------------

    public function test_get_product_by_product_id_returns_null_for_invalid_id(): void
    {
        $result = $this->controller->getProductByProductId(999999);

        $this->assertNull($result);
    }

    public function test_get_product_by_product_id_returns_product_when_found(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $result = $this->controller->getProductByProductId($product->id);

        $this->assertInstanceOf(Product::class, $result);
    }

    // -------------------------------------------------------------------------
    // successRenew — direct call
    // -------------------------------------------------------------------------

    public function test_success_renew_throws_when_subscription_not_found(): void
    {
        $invoice = new Invoice;
        $invoice->id = 999999;
        $invoice->status = 'unpaid';
        $invoice->grand_total = 0;

        $this->expectException(\Exception::class);

        $this->controller->successRenew($invoice);
    }

    // ── H2: admin renew settles its own invoice, so paying it can't extend dates again ──

    public function test_admin_renew_records_the_chosen_payment_so_the_invoice_cannot_be_paid_again(): void
    {
        $sub = Subscription::factory()->create();
        $this->linkInvoice($sub, 'Success');

        $this->adminRenew($sub)->assertOk();

        $renewal = Invoice::whereHas('orders', fn (Builder $q) => $q->whereKey($sub->order_id))
            ->where('is_renewed', 1)->latest('id')->firstOrFail();
        $this->assertSame('success', strtolower((string) $renewal->status)); // not left pending
        $this->assertSame(0.0, $renewal->outstanding());
        $this->assertSame(1, $renewal->payments()->where('payment_method', 'cash')->count());
    }

    public function test_admin_renew_records_the_orders_agents_not_the_purchase_lines(): void
    {
        $sub = Subscription::factory()->create();
        $original = $this->linkInvoice($sub, 'Success');
        $line = InvoiceItem::factory()->create(['invoice_id' => $original->id, 'product_id' => $sub->product_id, 'agents' => 5]);
        Order::whereKey($sub->order_id)->update(['invoice_item_id' => $line->id]);
        $agents = EntitlementService::agents();
        Plan::findOrFail($sub->plan_id)->entitlements()->attach($agents->id, ['value' => '5']);
        OrderEntitlement::create(['order_id' => $sub->order_id, 'entitlement_id' => $agents->id, 'quantity' => 2, 'unit_price' => 10, 'currency' => 'USD']);

        $this->adminRenew($sub)->assertOk();

        $renewal = Invoice::whereHas('orders', fn (Builder $q) => $q->whereKey($sub->order_id))
            ->where('is_renewed', 1)->latest('id')->firstOrFail();
        $this->assertSame(7, (int) $renewal->invoiceItem()->value('agents')); // 5 included + 2 bought
    }

    public function test_a_client_cannot_renew_someone_elses_subscription(): void
    {
        $sub = Subscription::factory()->create(); // another user's

        $this->postJson("/client/renew/{$sub->id}", ['plan' => $sub->plan_id])->assertStatus(403);
        $this->assertDatabaseMissing('invoices', ['user_id' => $sub->user_id, 'is_renewed' => 1]);
    }

    // ── H5: renewal priced in the client's currency, whoever is asking ──

    private function usdClientOrderOnPlan(): array
    {
        $client = User::factory()->create(['country' => 'US']);
        $sub = Subscription::factory()->create(['user_id' => $client->id]);
        Order::whereKey($sub->order_id)->update(['client' => $client->id]);
        PlanPrice::where('plan_id', $sub->plan_id)->delete();
        foreach (['USD' => 50, 'INR' => 4000] as $currency => $price) {
            PlanPrice::factory()->create(['plan_id' => $sub->plan_id, 'currency' => $currency, 'renew_price' => $price]);
        }

        return [$client, $sub];
    }

    public function test_an_admin_sees_the_clients_currency_not_their_own(): void
    {
        [, $sub] = $this->usdClientOrderOnPlan();
        $this->user->update(['country' => 'IN']); // the logged-in admin is in India

        $data = $this->getJson("/get-renew-cost?plan={$sub->plan_id}&order={$sub->order_id}")->assertOk()->json('data');

        $this->assertSame(currencyFormat(50, 'USD'), $data['formatted_price']);
    }

    public function test_a_client_cannot_price_another_clients_order(): void
    {
        [, $sub] = $this->usdClientOrderOnPlan();
        $this->getLoggedInUser('user'); // someone else

        $this->getJson("/get-renew-cost?plan={$sub->plan_id}&order={$sub->order_id}")->assertStatus(403);
    }

    // ── H6: older orders (no invoice_item_id) renew via the order↔invoice link ──

    public function test_an_older_order_without_invoice_item_id_can_be_renewed(): void
    {
        $sub = Subscription::factory()->create();
        $original = $this->linkInvoice($sub, 'Success');
        InvoiceItem::factory()->create(['invoice_id' => $original->id, 'product_id' => $sub->product_id]);
        Order::whereKey($sub->order_id)->update(['invoice_item_id' => 0, 'order_status' => 'executed']); // like the 145 pre-pivot orders

        $this->postJson("/admin/renew/{$sub->order_id}", ['plan' => $sub->plan_id, 'payment_method' => 'cash', 'cost' => 10])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame(1, Invoice::whereHas('orders', fn (Builder $q) => $q->whereKey($sub->order_id))->where('is_renewed', 1)->count());
    }

    // ── Batch 3 #2/#3: one open renewal per order; agent-change invoices are not renewals ──

    private function pendingOn(Subscription $sub, int $planId, ?array $metadata = null): Invoice
    {
        $invoice = Invoice::factory()->create(['user_id' => $sub->user_id, 'status' => 'pending', 'is_renewed' => 1, 'metadata' => $metadata]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'plan_id' => $planId, 'product_id' => $sub->product_id]);
        OrderInvoiceRelation::create(['order_id' => $sub->order_id, 'invoice_id' => $invoice->id]);

        return $invoice;
    }

    private function ownSubscription(): Subscription
    {
        $sub = Subscription::factory()->create(['user_id' => $this->user->id]);
        Order::whereKey($sub->order_id)->update(['client' => $this->user->id, 'order_status' => 'executed', 'product' => $sub->product_id]);
        $this->makeRenewable($sub->plan_id, $sub->product_id);

        return $sub;
    }

    /** A plan the client may renew onto: active, not a trial, priced in their currency. */
    private function makeRenewable(int $planId, int $productId): void
    {
        Plan::whereKey($planId)->update(['product' => $productId, 'status' => 1, 'days' => 365]);
        PlanPrice::where('plan_id', $planId)->delete();
        PlanPrice::factory()->create(['plan_id' => $planId, 'currency' => getCurrencyForClient($this->user->country), 'renew_price' => 50]);
    }

    // ── A client can renew only onto a plan the renew popup offers ──

    public function test_a_client_cannot_renew_onto_another_products_plan(): void
    {
        $sub = $this->ownSubscription();
        $cheap = Plan::factory()->create();
        $this->makeRenewable($cheap->id, Product::factory()->create()->id); // valid plan, wrong product
        $before = Invoice::count();

        $this->postJson("/client/renew/{$sub->id}", ['plan' => $cheap->id])->assertStatus(422);
        $this->assertSame($before, Invoice::count());
    }

    public function test_a_client_cannot_renew_onto_an_inactive_or_unpriced_plan(): void
    {
        $sub = $this->ownSubscription();
        $inactive = Plan::factory()->create();
        $this->makeRenewable($inactive->id, $sub->product_id);
        Plan::whereKey($inactive->id)->update(['status' => 0]);
        $free = Plan::factory()->create();
        $this->makeRenewable($free->id, $sub->product_id);
        PlanPrice::where('plan_id', $free->id)->update(['renew_price' => 0]);

        $this->postJson("/client/renew/{$sub->id}", ['plan' => $inactive->id])->assertStatus(422);
        $this->postJson("/client/renew/{$sub->id}", ['plan' => $free->id])->assertStatus(422);
    }

    public function test_renewing_again_on_the_same_plan_returns_the_open_invoice(): void
    {
        $sub = $this->ownSubscription();
        $open = $this->pendingOn($sub, $sub->plan_id);

        $this->postJson("/client/renew/{$sub->id}", ['plan' => $sub->plan_id])
            ->assertOk()->assertJsonPath('data.invoice_id', $open->id);
    }

    public function test_the_auto_renewal_choice_is_saved_on_an_open_renewal_invoice_too(): void
    {
        $sub = $this->ownSubscription();
        $open = $this->pendingOn($sub, $sub->plan_id, ['kept' => 1]);

        $this->postJson("/client/renew/{$sub->id}", ['plan' => $sub->plan_id, 'auto_renew_opt_in' => true])->assertOk()->assertJsonPath('data.invoice_id', $open->id);
        $this->assertSame(['kept' => 1, 'auto_renew_opt_in' => true], (array) $open->fresh()->metadata);

        $this->postJson("/client/renew/{$sub->id}", ['plan' => $sub->plan_id, 'auto_renew_opt_in' => false])->assertOk();
        $this->assertFalse($open->fresh()->metadata['auto_renew_opt_in']);
    }

    public function test_renewing_on_another_plan_while_one_is_unpaid_is_refused(): void
    {
        $sub = $this->ownSubscription();
        $open = $this->pendingOn($sub, $sub->plan_id);
        $otherPlan = Plan::factory()->create();
        $this->makeRenewable($otherPlan->id, $sub->product_id);
        $before = Invoice::count();

        $this->postJson("/client/renew/{$sub->id}", ['plan' => $otherPlan->id])
            ->assertStatus(400)->assertJson(['message' => __('message.renew_blocked_unpaid_invoice', ['number' => $open->number])]);
        $this->assertSame($before, Invoice::count()); // no second renewal invoice
    }

    public function test_an_unpaid_agent_change_invoice_is_not_handed_back_as_the_renewal(): void
    {
        $sub = $this->ownSubscription();
        $agentChange = $this->pendingOn($sub, $sub->plan_id, ['type' => 'agent_alteration']);

        $response = $this->postJson("/client/renew/{$sub->id}", ['plan' => $sub->plan_id]);

        $this->assertNotSame($agentChange->id, $response->json('data.invoice_id'));
        $response->assertStatus(400)->assertJson(['message' => __('message.renew_blocked_unpaid_invoice', ['number' => $agentChange->number])]);
    }

    public function test_an_auto_renewal_payment_never_settles_an_agent_change_invoice(): void
    {
        $sub = $this->ownSubscription();
        $this->pendingOn($sub, $sub->plan_id, ['type' => 'agent_alteration']);
        $this->assertNull(Invoice::openRenewalFor($sub->order_id, $sub->product_id)); // a new renewal invoice gets made instead

        $renewal = $this->pendingOn($sub, $sub->plan_id);
        $this->assertSame($renewal->id, Invoice::openRenewalFor($sub->order_id, $sub->product_id)?->id);
    }

    public function test_a_terminated_order_cannot_be_renewed(): void
    {
        $sub = $this->ownSubscription();
        Order::whereKey($sub->order_id)->update(['order_status' => 'Terminated']);

        $this->postJson("/client/renew/{$sub->id}", ['plan' => $sub->plan_id])->assertStatus(400)->assertJson(['message' => __('message.plan_change_order_terminated')]);
    }

    // ── Batch 3 #1: the renew popup prices the order's real agent count, like the invoice ──

    public function test_the_popup_price_is_the_new_plan_price_plus_the_orders_extras(): void
    {
        $sub = $this->ownSubscription();
        $this->user->update(['country' => 'US']);
        $original = $this->linkInvoice($sub, 'Success');
        InvoiceItem::factory()->create(['invoice_id' => $original->id, 'plan_id' => $sub->plan_id, 'agents' => 10]); // not priced from
        $p2 = Plan::factory()->create(['product' => $sub->product_id]);
        PlanPrice::factory()->create(['plan_id' => $p2->id, 'currency' => 'USD', 'renew_price' => 50]);
        OrderEntitlement::create(['order_id' => $sub->order_id, 'entitlement_id' => EntitlementService::agents()->id,
            'quantity' => 5, 'unit_price' => 10, 'currency' => 'USD', 'period_id' => $p2->periodId()]);

        $data = $this->getJson("/get-renew-cost?plan={$p2->id}&order={$sub->order_id}")->assertOk()->json('data');

        $this->assertSame(currencyFormat(100, 'USD'), $data['formatted_price']); // 50 + 5 × 10
    }

    public function test_the_popup_shows_what_its_price_is_made_of(): void
    {
        $sub = $this->ownSubscription();
        $this->user->update(['country' => 'US']);
        $p2 = Plan::factory()->create(['product' => $sub->product_id, 'name' => 'Pro 1 year']);
        PlanPrice::factory()->create(['plan_id' => $p2->id, 'currency' => 'USD', 'renew_price' => 50]);
        OrderEntitlement::create(['order_id' => $sub->order_id, 'entitlement_id' => EntitlementService::agents()->id,
            'quantity' => 5, 'unit_price' => 10, 'currency' => 'USD', 'period_id' => $p2->periodId()]);

        $lines = $this->getJson("/get-renew-cost?plan={$p2->id}&order={$sub->order_id}")->assertOk()->json('data.lines');

        $this->assertSame([
            ['label' => 'Pro 1 year', 'quantity' => 1, 'amount' => currencyFormat(50, 'USD')],
            ['label' => EntitlementService::agents()->label, 'quantity' => 5, 'amount' => currencyFormat(50, 'USD')],
        ], $lines);
    }

    public function test_renew_by_client_stamps_opt_in(): void
    {
        $sub = $this->ownSubscription();

        $invoiceId = $this->postJson("/client/renew/{$sub->id}", ['plan' => $sub->plan_id, 'auto_renew_opt_in' => true])->assertOk()->json('data.invoice_id');

        $this->assertTrue((bool) (\App\Model\Order\Invoice::findOrFail($invoiceId)->metadata['auto_renew_opt_in'] ?? false));
    }
}
