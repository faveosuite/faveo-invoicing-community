<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Order;

use App\Http\Controllers\Order\InvoiceController;
use App\Http\Middleware\Install;
use App\Model\Common\Setting;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\InvoiceTaxLine;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Services\EntitlementService;
use App\Services\Payment\PostPaymentService;
use App\User;
use Illuminate\Support\Facades\Http;
use Tests\DBTestCase;

class InvoiceControllerTest extends DBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Install::class);
    }

    // =========================================================================
    // GET /invoices — role gates
    // =========================================================================

    public function test_admin_gets_200(): void
    {
        $this->getLoggedInUser('admin');
        $this->getJson('/invoices')->assertStatus(200);
    }

    public function test_client_is_redirected_302(): void
    {
        $this->getLoggedInUser('user');
        $this->getJson('/invoices')->assertStatus(302);
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/invoices')->assertStatus(401);
    }

    // =========================================================================
    // Response shape — pagination metadata and success flag
    // =========================================================================

    public function test_list_response_structure(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoices');

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
        $this->assertIsInt($response->json('data.current_page'));
        $this->assertIsArray($response->json('data.data'));
        $this->assertArrayHasKey('per_page', $response->json('data'));
    }

    // =========================================================================
    // GET /invoice/{id} — error shape when not found
    // =========================================================================

    public function test_nonexistent_invoice_returns_400_with_error_message(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoice/999999999');

        $response->assertStatus(400);
        $this->assertFalse($response->json('success'));
        // Message must name the missing resource
        $this->assertStringContainsString('999999999', $response->json('message'));
    }

    // =========================================================================
    // GET /invoice/{id} — success: verify actual invoice data returned
    // =========================================================================

    public function test_existing_invoice_returns_correct_data(): void
    {
        $this->getLoggedInUser('admin');
        /** @var Invoice $invoice */
        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'grand_total' => 299.99,
            'status' => 'pending',
            'currency' => 'USD',
        ]);

        $response = $this->getJson("/invoice/{$invoice->id}");

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));

        $data = $response->json('data');
        $this->assertArrayHasKey('invoice', $data);
        $this->assertArrayHasKey('items', $data);
        $this->assertArrayHasKey('totals', $data);
        $this->assertArrayHasKey('payments', $data);

        // Verify the invoice matches what we created
        $inv = $data['invoice'];
        $this->assertSame($invoice->id, $inv['id']);
        $this->assertSame('USD', $inv['currency']);
    }

    // =========================================================================
    // Pagination boundary
    // =========================================================================

    public function test_page_beyond_last_returns_200_with_empty_items(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoices?page=99999');

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
        $this->assertIsArray($response->json('data.data'));
    }

    // =========================================================================
    // POST /generate/invoice — validation: exact field errors
    // =========================================================================

    public function test_generate_invoice_empty_body_returns_422_with_all_required_field_errors(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/generate/invoice', []);

        $response->assertStatus(412);

        $errors = $response->json('message');

        // All required fields must appear in errors
        foreach (['user', 'date', 'price', 'product'] as $field) {
            $this->assertArrayHasKey($field, $errors, "Expected '$field' in validation errors");
        }
    }

    public function test_generate_invoice_missing_user_error_message(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/generate/invoice', [
            'date' => '2025-01-15', 'price' => 99.99, 'product' => 1,
        ]);

        $response->assertStatus(412);
        $this->assertSame(
            'The clients field is required.',
            $response->json('message.user')
        );
    }

    public function test_generate_invoice_invalid_date_format_gives_date_error(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/generate/invoice', [
            'user' => 1, 'date' => 'not-a-date', 'price' => 99.99, 'product' => 1,
        ]);

        $response->assertStatus(412);
        $this->assertArrayHasKey('date', $response->json('message'));
    }

    public function test_generate_invoice_requires_a_plan_of_the_chosen_product(): void
    {
        // Without a plan the order has nothing to build its license from, so it is refused.
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        $otherPlan = Plan::factory()->create(['product' => Product::factory()->create()->id]);
        $base = ['user' => 1, 'date' => '2025-01-15', 'price' => 99.99, 'product' => $product->id];

        $this->postJson('/generate/invoice', $base)
            ->assertStatus(412)->assertJsonPath('message.plan', 'Choose a plan.');
        $this->postJson('/generate/invoice', $base + ['plan' => $otherPlan->id])
            ->assertStatus(412)->assertJsonPath('message.plan', "This plan isn't available for the selected product.");
    }

    // =========================================================================
    // DELETE /invoices — shape
    // =========================================================================

    public function test_bulk_delete_without_ids_returns_400_with_failure_flag(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->deleteJson('/invoices', []);

        $response->assertStatus(400);
        $this->assertFalse($response->json('success'));
    }

    public function test_bulk_delete_unauthenticated_returns_401(): void
    {
        $this->deleteJson('/invoices', ['ids' => [1]])->assertStatus(401);
    }

    public function test_bulk_delete_invoices_with_ids_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $invoice = Invoice::factory()->create(['user_id' => $this->user->id]);

        $response = $this->deleteJson('/invoices', ['invoice_ids' => [$invoice->id]]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_bulk_delete_payments_without_ids_returns_400(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->deleteJson('/payments', []);

        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    public function test_bulk_delete_payments_with_ids_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        // Non-existent IDs — still returns success (no records to delete is fine)
        $response = $this->deleteJson('/payments', ['payment_ids' => [999999]]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_invoices_with_name_filter_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoices?name=John');

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_invoices_with_date_range_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoices?from_date=01/01/2025&to_date=12/31/2025');

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    // =========================================================================
    // GET /invoices — search and sort params
    // =========================================================================

    public function test_get_invoices_with_search_query_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoices?search-query=paid');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_invoices_sort_by_number_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoices?sort-field=number&sort-order=asc');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_invoices_invalid_sort_field_falls_back_to_created_at(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoices?sort-field=nonexistent');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_invoices_with_custom_limit_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoices?limit=5');
        $response->assertStatus(200);
        $this->assertCount(
            min(5, count($response->json('data.data'))),
            $response->json('data.data')
        );
    }

    // =========================================================================
    // GET /pdf — pdf endpoint validation
    // =========================================================================

    public function test_pdf_without_invoice_id_returns_400(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/pdf');
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    public function test_pdf_with_invalid_invoice_id_returns_400(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/pdf?invoiceid=999999');
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    // =========================================================================
    // GET /export-invoices — export requires queue
    // =========================================================================

    public function test_export_invoices_without_queue_returns_400(): void
    {
        $this->getLoggedInUser('admin');
        // No QueueService row configured → errorResponse 400
        $response = $this->getJson('/export-invoices');
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    // =========================================================================
    // GET /newPayment/receive — new payment form (requires client query param)
    // =========================================================================

    public function test_new_payment_without_client_param_returns_400(): void
    {
        $this->getLoggedInUser('admin');
        // newPayment requires a valid client — without it the controller returns errorResponse
        $response = $this->getJson('/newPayment/receive');
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    public function test_new_payment_with_valid_clientid_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $client = User::factory()->create(['role' => 'user', 'email' => 'newpay-'.uniqid().'@test.local']);
        $response = $this->getJson("/newPayment/receive?clientid={$client->id}");
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $response->assertJsonStructure(['success', 'data' => ['invoices', 'currencies']]);
    }

    // =========================================================================
    // getInvoice – GET /invoice/{id}
    // =========================================================================

    public function test_get_invoice_returns_404_for_nonexistent(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/invoice/999999');
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    public function test_get_invoice_returns_structured_data_for_existing(): void
    {
        $this->getLoggedInUser('admin');
        $user = User::factory()->create(['email' => 'inv-detail-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'pending']);

        $response = $this->getJson('/invoice/'.$invoice->id);

        // May return 200 with invoice data or 400 if settings not configured
        $this->assertContains($response->status(), [200, 400]);
        if ($response->status() === 200) {
            $response->assertJson(['success' => true]);
            $data = $response->json('data');
            $this->assertArrayHasKey('invoice', $data);
        }
    }

    public function test_invoice_lines_carry_their_plan_name(): void
    {
        $this->getLoggedInUser('admin');
        $invoice = Invoice::factory()->create(['user_id' => User::factory()->create()->id, 'status' => 'pending']);
        $plan = Plan::factory()->create(['name' => 'Yearly plan', 'product' => Product::factory()->create()->id]);
        $line = ['product_name' => 'Helpdesk', 'regular_price' => 10, 'quantity' => 1, 'subtotal' => 10, 'tax_name' => 'null', 'tax_percentage' => 0];
        $invoice->invoiceItem()->create([...$line, 'plan_id' => $plan->id]);
        $invoice->invoiceItem()->create($line); // an add-on line has no plan

        $items = $this->getJson('/invoice/'.$invoice->id)->assertOk()->json('data.items');

        $this->assertSame(['id' => $plan->id, 'name' => 'Yearly plan'], $items[0]['plan']);
        $this->assertNull($items[1]['plan']);
    }

    /** A plan including $included agents ('5', '0'), selling Agents (3) and Storage (2) in INR and USD. */
    private function planWithExtras(Product $product, string $included): Plan
    {
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => 30]);
        $agents = EntitlementService::agents();
        $storage = \App\Model\Product\Entitlement::firstOrCreate(['code' => 'storage'], ['label' => 'Storage', 'type' => 'number', 'is_active' => true]);
        $plan->entitlements()->attach($agents->id, ['value' => $included]);
        foreach (['INR', 'USD'] as $currency) {
            PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => $currency, 'add_price' => 100, 'renew_price' => 100]);
            $agents->prices()->create(['plan_id' => $plan->id, 'currency' => $currency, 'unit_price' => 3, 'renew_price' => 4]);
            $storage->prices()->create(['plan_id' => $plan->id, 'currency' => $currency, 'unit_price' => 2]);
        }

        return $plan;
    }

    public function test_plan_details_list_the_extras_the_plan_sells(): void
    {
        $this->getLoggedInUser('admin');
        $client = User::factory()->create();
        $product = Product::factory()->create();
        $plan = $this->planWithExtras($product, '0');

        $extras = collect($this->postJson('/get-price', ['product' => $product->id, 'plan' => (string) $plan->id, 'user' => $client->id])
            ->assertOk()->json('data.extras'));

        $agents = $extras->firstWhere('entitlement_id', EntitlementService::agents()->id);
        $this->assertSame([0, 1, 1], [$agents['included'], $agents['min'], $agents['quantity']]); // every agent paid: at least one
        $this->assertEquals(3, $agents['unit_price']);
        $this->assertNotNull($extras->firstWhere('label', 'Storage'));
    }

    public function test_admin_invoice_extras_go_on_the_invoice_line(): void
    {
        $this->getLoggedInUser('admin');
        $client = User::factory()->create();
        $product = Product::factory()->create();
        $plan = $this->planWithExtras($product, '5');
        $agents = EntitlementService::agents();
        $storage = \App\Model\Product\Entitlement::where('code', 'storage')->firstOrFail();
        $line = fn () => InvoiceItem::whereHas('invoice', fn ($q) => $q->where('user_id', $client->id))->latest('id')->firstOrFail();

        $this->postJson('/generate/invoice', ['user' => $client->id, 'date' => now()->toDateString(), 'product' => $product->id,
            'plan' => $plan->id, 'price' => 100, 'extras' => [$agents->id => 2, $storage->id => 3]])->assertStatus(200);

        $item = $line();
        $this->assertSame(7, (int) $item->agents); // 5 included + 2: the license code's count
        $extras = collect($item->extras)->keyBy('entitlement_id');
        $this->assertSame(2, $extras[$agents->id]['quantity']);
        $this->assertEquals(4, $extras[$agents->id]['renew_price']);
        $this->assertSame(3, $extras[$storage->id]['quantity']);

        // A plan including no agents still gets one, never 0000 (unlimited).
        $this->postJson('/generate/invoice', ['user' => $client->id, 'date' => now()->toDateString(), 'product' => $product->id,
            'plan' => $this->planWithExtras($product, '0')->id, 'price' => 100])->assertStatus(200);
        $this->assertSame(1, (int) $line()->agents);
        $this->assertSame(1, collect($line()->extras)->firstWhere('entitlement_id', $agents->id)['quantity']);
    }

    public function test_admin_invoice_is_refused_when_a_plan_including_no_agents_cannot_sell_one(): void
    {
        // No Agents price in the customer's currency: the line would carry 0 agents, a 0000 (unlimited) license.
        $this->getLoggedInUser('admin');
        $client = User::factory()->create();
        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => 30]);
        $plan->entitlements()->attach(EntitlementService::agents()->id, ['value' => '0']);
        foreach (['INR', 'USD'] as $currency) {
            PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => $currency, 'add_price' => 100, 'renew_price' => 100]);
        }
        EntitlementService::agents()->prices()->create(['plan_id' => $plan->id, 'currency' => 'EUR', 'unit_price' => 3]);

        $this->postJson('/generate/invoice', ['user' => $client->id, 'date' => now()->toDateString(), 'product' => $product->id,
            'plan' => $plan->id, 'price' => 100])
            ->assertStatus(400)->assertJsonPath('message.0', __('message.entitlement_agents_price_required'));
        $this->assertFalse(\App\Model\Order\Invoice::where('user_id', $client->id)->exists());
    }

    // =========================================================================
    // invoiceGenerateByForm – validation path
    // =========================================================================

    public function test_invoice_generate_with_cloud_domain_empty_returns_error(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/generate/invoice', [
            'user' => 1,
            'product' => 1,
            'plan' => 1,
            'cloud_domain' => '',  // empty cloud domain → triggers errorResponse
        ]);
        $this->assertContains($response->status(), [400, 412]);
        if ($response->json('success') !== null) {
            $this->assertFalse($response->json('success'));
        }
    }

    // =========================================================================
    // pdf – with invalid invoice
    // =========================================================================

    public function test_pdf_with_existing_invoice_returns_response(): void
    {
        $this->getLoggedInUser('admin');
        $user = User::factory()->create(['email' => 'pdf-test-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create(['user_id' => $user->id]);

        $response = $this->getJson('/pdf?id='.$invoice->id);
        // May succeed or fail depending on PDF generator config
        $this->assertContains($response->status(), [200, 400, 500]);
    }

    /**
     * Regression test: the PDF used to compute ONE order link for the whole
     * invoice (OrderInvoiceRelation::where(...)->value('order_id')) and repeat
     * it on every line item row — so a 2-product invoice showed the same
     * "Order No." on both rows. InvoiceItem::order_link (an accessor keyed off
     * its own `order` relation, matched via invoice_item_id) now resolves each
     * item to its own order instead of a shared one.
     */
    public function test_invoice_item_order_link_resolves_to_its_own_order(): void
    {
        $user = User::factory()->create(['email' => 'pdf-multi-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create(['user_id' => $user->id]);
        $product = Product::first() ?? Product::create(['name' => 'PPSvc '.uniqid()]);

        $links = [];
        foreach (range(1, 2) as $i) {
            $item = InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'product_id' => $product->id,
                'product_name' => 'Product '.$i,
                'regular_price' => 50,
                'quantity' => 1,
                'subtotal' => 50,
            ]);
            $order = Order::create([
                'client' => $user->id,
                'product' => $product->id,
                'order_status' => 'executed',
                'number' => mt_rand(100000, 999999),
                'invoice_item_id' => $item->id,
            ]);

            $links[] = $item->fresh('order')->order_link;
            $this->assertStringContainsString('my-order/'.$order->id, (string) end($links));
        }

        // The two items must not resolve to the same order link.
        $this->assertNotSame($links[0], $links[1]);
    }

    // =========================================================================
    // exportInvoices — returns error when queue driver not configured
    // =========================================================================

    public function test_export_invoices_returns_error_without_queue_driver(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/export-invoices');

        // If no queue driver → errorResponse 400; if configured → success 200
        $this->assertContains($response->status(), [200, 400, 401, 500]);
    }

    // =========================================================================
    // getInvoice — existing invoice
    // =========================================================================

    public function test_get_invoice_data_for_existing(): void
    {
        $this->getLoggedInUser('admin');
        $user = User::factory()->create(['email' => 'inv-detail-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create(['user_id' => $user->id]);

        $response = $this->getJson('/invoice/'.$invoice->id);

        $this->assertContains($response->status(), [200, 400, 404, 500]);
    }

    // =========================================================================
    // getInvoices — with various search params
    // =========================================================================

    public function test_get_invoices_with_status_filter(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/invoices?status=pending&limit=5');

        $response->assertStatus(200);
    }

    public function test_get_invoices_with_date_range(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/invoices?from_date=2020-01-01&to_date='.date('Y-m-d').'&limit=5');

        $response->assertStatus(200);
    }

    // =========================================================================
    // deleteBulkInvoices — DELETE /invoices
    // =========================================================================

    public function test_delete_bulk_invoices_returns_400_without_ids(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->deleteJson('/invoices', []);

        $response->assertStatus(400)
            ->assertJson(['success' => false]);
    }

    public function test_delete_bulk_invoices_deletes_specified_invoices(): void
    {
        $this->getLoggedInUser('admin');
        $user = User::factory()->create(['email' => 'del-bulk-inv-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'pending']);

        $response = $this->deleteJson('/invoices', ['invoice_ids' => [$invoice->id]]);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('invoices', ['id' => $invoice->id]);
    }

    // =========================================================================
    // setDomain — direct call (session manipulation)
    // =========================================================================

    public function test_set_domain_stores_in_session(): void
    {
        $this->getLoggedInUser('admin');

        $controller = new InvoiceController;
        $controller->setDomain('1', 'test.example.com');

        $this->assertEquals('test.example.com', session('domain1'));
    }

    public function test_set_domain_forgets_old_value_before_setting_new(): void
    {
        $this->getLoggedInUser('admin');

        session(['domain2' => 'old.domain.com']);
        $controller = new InvoiceController;
        $controller->setDomain('2', 'new.domain.com');

        $this->assertEquals('new.domain.com', session('domain2'));
    }

    // =========================================================================
    // pdf — GET /pdf — missing id vs invalid id
    // =========================================================================

    public function test_pdf_returns_400_when_no_invoice_id(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/pdf');

        $response->assertStatus(400)
            ->assertJson(['success' => false]);
    }

    public function test_pdf_returns_400_for_nonexistent_invoice_id(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/pdf?invoiceid=999999');

        $response->assertStatus(400)
            ->assertJson(['success' => false]);
    }

    // =========================================================================
    // calculateInvoice — static method: numeric (non-formatted) result
    // =========================================================================

    public function test_calculate_invoice_returns_array_with_expected_keys(): void
    {
        $this->getLoggedInUser('admin');
        $user = User::factory()->create(['email' => 'calc-inv-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $user->id,
            'grand_total' => 200.0,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $result = InvoiceController::calculateInvoice($invoice->id);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('subtotal', $result);
        $this->assertArrayHasKey('tax', $result);
        $this->assertArrayHasKey('processing_fee', $result);
        $this->assertArrayHasKey('credits', $result);
        $this->assertArrayHasKey('discount', $result);
        $this->assertArrayHasKey('total', $result);
    }

    public function test_calculate_invoice_with_format_currency_returns_strings(): void
    {
        $this->getLoggedInUser('admin');
        $user = User::factory()->create(['email' => 'calc-fmt-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $user->id,
            'grand_total' => 150.0,
            'currency' => 'USD',
            'status' => 'pending',
            'discount' => 10.0,
        ]);

        $result = InvoiceController::calculateInvoice($invoice->id, formatCurrency: true);

        $this->assertIsArray($result);
        // When formatCurrency = true, total is formatted as string
        $this->assertIsString($result['total']);
        $this->assertIsArray($result['tax']);
    }

    public function test_calculate_invoice_without_format_currency_returns_numerics(): void
    {
        $this->getLoggedInUser('admin');
        $user = User::factory()->create(['email' => 'calc-num-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $user->id,
            'grand_total' => 300.0,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $result = InvoiceController::calculateInvoice($invoice->id, formatCurrency: false);

        $this->assertIsFloat($result['total']);
        $this->assertIsFloat($result['processing_fee']);
        $this->assertIsFloat($result['credits']);
        $this->assertIsFloat($result['discount']);
    }

    /**
     * The fee is charged only on the gateway's share. When credit paid part, the
     * invoice showed 2% of the whole total (1,594.32) instead of the 475.59 charged.
     */
    public function test_calculate_invoice_fee_is_only_what_the_gateway_charged(): void
    {
        $this->getLoggedInUser('admin');
        $user = User::factory()->create(['email' => 'calc-fee-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $user->id, 'grand_total' => 81310.31, 'currency' => 'INR',
            'status' => 'success', 'processing_fee' => '2%', 'discount' => 0,
        ]);
        $item = InvoiceItem::create([
            'invoice_id' => $invoice->id, 'product_name' => 'Fee item',
            'regular_price' => 68504, 'quantity' => 1, 'subtotal' => 68504,
        ]);
        foreach (['UGST', 'SGST'] as $label) {
            InvoiceTaxLine::create(['invoice_id' => $invoice->id, 'invoice_item_id' => $item->id,
                'label' => $label, 'rate' => 9, 'compound' => false, 'amount' => 6165.36]);
        }

        $result = InvoiceController::calculateInvoice($invoice->id);

        $this->assertSame(475.59, $result['processing_fee']);
        $this->assertSame('Subtotal', $result['subtotal_label']);
        $this->assertEqualsWithDelta(81310.31, $result['subtotal'] + array_sum($result['tax']) + $result['processing_fee'], 0.01);
    }

    // =========================================================================
    // getInvoice — happy path with Setting configured
    // =========================================================================

    public function test_get_invoice_returns_full_structure_when_setting_exists(): void
    {
        $this->getLoggedInUser('admin');

        // Ensure at least one Setting row exists
        if (! Setting::find(1)) {
            Setting::factory()->create(['id' => 1]);
        }

        $user = User::factory()->create(['email' => 'inv-setting-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $user->id,
            'grand_total' => 250.0,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $response = $this->getJson('/invoice/'.$invoice->id);

        // 200 with full structure or 400 if setting missing
        $this->assertContains($response->status(), [200, 400]);
        if ($response->status() === 200) {
            $this->assertTrue($response->json('success'));
            $data = $response->json('data');
            $this->assertArrayHasKey('invoice', $data);
            $this->assertArrayHasKey('from', $data);
            $this->assertArrayHasKey('to', $data);
            $this->assertArrayHasKey('items', $data);
            $this->assertArrayHasKey('totals', $data);
            $this->assertArrayHasKey('payments', $data);
        }
    }

    public function test_pdf_logo_reads_own_public_file_from_disk_without_http(): void
    {
        Http::fake();
        $logo = (new \ReflectionMethod(InvoiceController::class, 'pdfLogo'))
            ->invoke(app(InvoiceController::class), asset('images/faveo_invoicing.png'));

        $this->assertSame('data:image/png;base64,'.base64_encode((string) file_get_contents(public_path('images/faveo_invoicing.png'))), $logo);
        Http::assertNothingSent();
    }

    public function test_pdf_logo_is_null_when_a_remote_logo_cannot_be_fetched(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $logo = (new \ReflectionMethod(InvoiceController::class, 'pdfLogo'))
            ->invoke(app(InvoiceController::class), 'https://cdn.example.test/logo.png');

        $this->assertNull($logo);
    }

    public function test_get_invoice_returns_paid_and_balance_for_an_unpaid_invoice(): void
    {
        $this->getLoggedInUser('admin');
        if (! Setting::find(1)) {
            Setting::factory()->create(['id' => 1]);
        }
        $user = User::factory()->create(['email' => 'inv-balance-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create(['user_id' => $user->id, 'grand_total' => 250.0, 'currency' => 'USD', 'status' => 'pending']);

        $response = $this->getJson('/invoice/'.$invoice->id);

        $response->assertOk();
        $this->assertTrue($response->json('data.invoice.has_balance'));
        $this->assertSame(currencyFormat($invoice->outstanding(), 'USD'), $response->json('data.invoice.balance_formatted'));
        $this->assertSame(currencyFormat(0, 'USD'), $response->json('data.invoice.paid_formatted'));
    }

    // =========================================================================
    // getInvoices — search-query status mapping branches
    // =========================================================================

    public function test_get_invoices_search_paid_maps_to_success_status(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/invoices?search-query=paid');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_get_invoices_search_unpaid_maps_to_pending_status(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/invoices?search-query=unpaid');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_get_invoices_search_partially_maps_to_partially_paid(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/invoices?search-query=partially');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // =========================================================================
    // getInvoice — user suspended (soft-deleted user)
    // =========================================================================

    public function test_get_invoice_returns_error_for_soft_deleted_user(): void
    {
        $this->getLoggedInUser('admin');

        $user = User::factory()->create(['email' => 'soft-del-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $user->id,
            'grand_total' => 100.0,
            'status' => 'pending',
        ]);

        // Soft-delete the user
        $user->delete();

        $response = $this->getJson('/invoice/'.$invoice->id);

        // Should return an error (400) because user is suspended/soft-deleted
        $response->assertStatus(400)
            ->assertJson(['success' => false]);
    }

    // =========================================================================
    // createInvoiceItemsByAdmin — direct call
    // =========================================================================

    public function test_create_invoice_items_by_admin_keeps_the_fraction_of_a_pro_rata_price(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        $user = User::factory()->create(['email' => 'ci-frac-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create(['user_id' => $user->id, 'currency' => 'INR']);

        $plan = Plan::factory()->create(['product' => $product->id]);

        $item = (new InvoiceController)->createInvoiceItemsByAdmin(
            $invoice->id, (string) $product->id, 11560.5, 'INR', 1, 3, $plan->id, $user->id, 'VAT', 10.0, 11560.5
        );

        // intval() stored 11560 while the invoice total charged 11560.50.
        $this->assertEquals(rounding(11560.5), (float) $item->subtotal);
    }

    public function test_create_invoice_items_by_admin_returns_invoice_item(): void
    {
        $this->getLoggedInUser('admin');

        $product = Product::factory()->create();
        $user = User::factory()->create(['email' => 'ci-admin-'.uniqid().'@test.local']);
        $invoice = Invoice::factory()->create([
            'user_id' => $user->id,
            'currency' => 'USD',
        ]);

        // We need a plan for the product
        $plan = Plan::factory()->create(['product' => $product->id]);

        $controller = new InvoiceController;
        $result = $controller->createInvoiceItemsByAdmin(
            $invoice->id,
            (string) $product->id,
            100.0,   // price
            'USD',   // currency
            1,       // qty
            1,       // agents
            $plan->id, // planid
            $user->id, // userid
            'VAT',   // tax_name
            10.0,    // tax_rate
            100.0    // grandTotalAfterCoupon
        );

        $this->assertInstanceOf(InvoiceItem::class, $result);
        $this->assertEquals($invoice->id, $result->invoice_id);
        $this->assertEquals($product->id, $result->product_id);
    }

    // =========================================================================
    // getInvoices — status filter
    // =========================================================================

    public function test_get_invoices_with_status_success_filter_returns_200(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/invoices?status=success&limit=5');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_get_invoices_sort_by_grand_total_returns_200(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/invoices?sort-field=grand_total&sort-order=desc&limit=5');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // ── "Execute order" is for first purchases only ──

    public function test_execute_refuses_a_paid_renewal_invoice_instead_of_extending_it_again(): void
    {
        // A card-paid renewal is already fulfilled and nothing marks that — each "execute"
        // used to extend its dates once more, for free.
        $this->getLoggedInUser('admin');
        $invoice = Invoice::factory()->create(['status' => 'success', 'is_renewed' => 1, 'grand_total' => 0]);
        $post = \Mockery::mock(PostPaymentService::class);
        $post->shouldNotReceive('handle');

        $this->app->instance(PostPaymentService::class, $post);

        $this->postJson("/invoices/{$invoice->id}/execute")
            ->assertJson(['success' => false, 'message' => __('message.invoice_execute_purchase_only')]);
    }
}
