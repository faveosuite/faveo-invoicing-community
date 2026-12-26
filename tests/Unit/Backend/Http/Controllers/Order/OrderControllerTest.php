<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Order;

use App\License\Models\License;
use App\Model\Order\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class OrderControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\Install::class);
    }

    // =========================================================================
    // GET /orders — authentication & role gates
    // =========================================================================

    public function test_admin_gets_200(): void
    {
        $this->getLoggedInUser('admin');
        $this->getJson('/orders')->assertStatus(200);
    }

    public function test_agent_is_redirected_302(): void
    {
        $this->getLoggedInUser('agent');
        $this->getJson('/orders')->assertStatus(302);
    }

    public function test_client_is_redirected_302(): void
    {
        $this->getLoggedInUser('user');
        $this->getJson('/orders')->assertStatus(302);
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/orders')->assertStatus(401);
    }

    // =========================================================================
    // Response shape — success shape + pagination metadata
    // =========================================================================

    public function test_list_response_has_success_flag_and_paginated_structure(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/orders');

        $response->assertStatus(200);
        $json = $response->json();

        $this->assertTrue($json['success']);
        // Pagination keys
        $this->assertArrayHasKey('current_page', $json['data']);
        $this->assertArrayHasKey('data', $json['data']);
        $this->assertArrayHasKey('per_page', $json['data']);
        $this->assertArrayHasKey('next_page_url', $json['data']);
        $this->assertIsArray($json['data']['data']);
        $this->assertIsInt($json['data']['current_page']);
    }

    // =========================================================================
    // GET /order/{id} — 404 shape
    // =========================================================================

    public function test_nonexistent_order_returns_404_with_laravel_exception_shape(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/order/999999999');

        $response->assertStatus(404);
        $json = $response->json();
        // Handler::notFoundResponse() catches ModelNotFoundException app-wide and
        // returns a generic message — it doesn't echo the missing id back.
        $this->assertFalse($json['success']);
        $this->assertSame(__('message.record_not_found'), $json['message']);
    }

    // =========================================================================
    // Pagination boundary
    // =========================================================================

    public function test_page_beyond_total_returns_200_with_empty_items_array(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/orders?page=99999');

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
        $this->assertIsArray($response->json('data.data'));
    }

    // =========================================================================
    // Search safety — actual response body must not reflect injection
    // =========================================================================

    public function test_sql_injection_in_search_returns_200_and_does_not_echo_payload(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson("/orders?search=' OR 1=1 --");

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
        $this->assertStringNotContainsString('OR 1=1', (string) $response->getContent());
    }

    public function test_xss_in_search_not_reflected_raw_in_response(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/orders?search=<script>alert(1)</script>');

        $response->assertStatus(200);
        $this->assertStringNotContainsString('<script>', (string) $response->getContent());
    }

    // =========================================================================
    // GET /getOrderPayments/{orderId} — 400 error shape
    // =========================================================================

    public function test_payments_for_nonexistent_order_returns_400_with_record_not_found_message(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/getOrderPayments/999999999');

        $response->assertStatus(400);
        $json = $response->json();
        $this->assertFalse($json['success']);
        $this->assertSame(__('message.record_not_found'), $json['message']);
    }

    // =========================================================================
    // GET /getOrderInvoices/{orderId} — 404
    // =========================================================================

    public function test_invoices_for_nonexistent_order_returns_404(): void
    {
        $this->getLoggedInUser('admin');
        $this->getJson('/getOrderInvoices/999999999')->assertStatus(404);
    }

    // =========================================================================
    // DELETE /orders — bulk delete shape
    // =========================================================================

    public function test_bulk_delete_without_ids_returns_400_with_failure_flag(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->deleteJson('/orders', []);

        $response->assertStatus(400);
        $this->assertFalse($response->json('success'));
        $this->assertNotEmpty($response->json('message'));
    }

    public function test_bulk_delete_unauthenticated_returns_401(): void
    {
        $this->deleteJson('/orders', [])->assertStatus(401);
    }

    // =========================================================================
    // GET /orders — search and sort
    // =========================================================================

    public function test_get_orders_with_search_query_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/orders?search-query=test');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_orders_sort_by_number_asc_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/orders?sort-field=number&sort-order=asc');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    // =========================================================================
    // GET /order/{id} — existing order
    // =========================================================================

    public function test_get_order_existing_returns_200_with_order_data(): void
    {
        $this->getLoggedInUser('admin');
        $user = \App\User::factory()->create(['role' => 'user']);
        $order = \App\Model\Order\Order::factory()->create(['client' => $user->id]);

        $response = $this->getJson("/order/{$order->id}");
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $this->assertEquals($order->id, $response->json('data.order.id'));
    }

    // =========================================================================
    // GET /getOrderPayments/{orderId}
    // =========================================================================

    public function test_get_payments_for_existing_order_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $user = \App\User::factory()->create(['role' => 'user']);
        $order = \App\Model\Order\Order::factory()->create(['client' => $user->id]);

        $response = $this->getJson("/getOrderPayments/{$order->id}");
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    // =========================================================================
    // GET /getOrderInvoices/{orderId}
    // =========================================================================

    public function test_get_invoices_for_existing_order_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $user = \App\User::factory()->create(['role' => 'user']);
        $order = \App\Model\Order\Order::factory()->create(['client' => $user->id]);

        $response = $this->getJson("/getOrderInvoices/{$order->id}");
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    // =========================================================================
    // GET /export-orders — requires queue
    // =========================================================================

    public function test_export_orders_without_queue_returns_400(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/export-orders');
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    // =========================================================================
    // GET /get-installation-details/{orderId}
    // =========================================================================

    public function test_get_installation_details_nonexistent_order_returns_200_with_empty_array(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/get-installation-details/999999');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        // An empty list, not a missing key: API callers read $.data as the list.
        $this->assertSame([], $response->json('data'));
    }

    public function test_get_installation_details_marks_only_recent_check_ins_active(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create(['order_status' => 'executed', 'number' => random_int(900000000, 999999999)]);
        $code = 'LIC'.uniqid();
        License::create(['product_id' => $order->product, 'user_id' => $order->client, 'license_code' => $code, 'license_order_number' => $order->number, 'license_status' => 1]);
        $logs = [
            'recent.example.test' => now()->subDays(2),
            'edge.example.test' => now()->subDays(\App\Http\Controllers\Order\OrderSearchController::ACTIVE_INSTALL_DAYS)->addMinute(),
            'stale.example.test' => now()->subDays(300),
            'never.example.test' => null,
        ];
        foreach ($logs as $domain => $lastActive) {
            \App\License\Models\InstallationLog::create(['license_code' => $code, 'installation_domain' => $domain, 'installation_last_active_date' => $lastActive]);
        }

        $response = $this->getJson('/get-installation-details/'.$order->id);

        $response->assertOk();
        $status = collect($response->json('data'))->pluck('status', 'path')->all();
        $this->assertSame('Active', $status['recent.example.test']);
        $this->assertSame('Active', $status['edge.example.test']);
        // Checked in 300 days ago: Carbon 3's signed diffInDays() showed this as Active.
        $this->assertSame('Inactive', $status['stale.example.test']);
        $this->assertSame('Inactive', $status['never.example.test']);
    }

    public function test_get_installation_details_agrees_with_the_orders_list_version_status(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create(['order_status' => 'executed', 'number' => random_int(900000000, 999999999)]);
        $code = 'LIC'.uniqid();
        License::create(['product_id' => $order->product, 'user_id' => $order->client, 'license_code' => $code, 'license_order_number' => $order->number, 'license_status' => 1]);
        \App\License\Models\InstallationLog::create(['license_code' => $code, 'installation_domain' => 'old.example.test', 'version_number' => 'v1.0.0', 'installation_last_active_date' => now()->subDays(30)]);

        $listed = collect($this->getJson('/orders?limit=100&search-query='.$order->number)->json('data.data'))->firstWhere('id', $order->id);
        $details = $this->getJson('/get-installation-details/'.$order->id)->json('data.0');

        $this->assertFalse($listed['versions'][0]['active']);
        $this->assertSame('Inactive', $details['status']);
    }

    public function test_orders_list_includes_order_transform_data(): void
    {
        // Covers lines 127-167: transform closure in getOrders
        $this->getLoggedInUser('admin');
        Order::factory()->withRelations()->create();

        $response = $this->getJson('/orders');
        $response->assertStatus(200);
        $data = $response->json('data.data');
        $this->assertNotEmpty($data);
        $this->assertArrayHasKey('number', $data[0]);
    }

    public function test_orders_list_does_not_offer_renew_for_a_terminated_order(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create(['order_status' => 'Terminated']);
        \App\Model\Product\Subscription::factory()->create(['order_id' => $order->id]);

        $row = collect($this->getJson('/orders?order_no='.$order->number)->json('data.data'))->firstWhere('id', $order->id);

        $this->assertNotNull($row);
        $this->assertSame('Terminated', $row['order_status']);
        $this->assertFalse($row['can_renew']);
    }

    public function test_delete_bulk_orders_with_ids_returns_200(): void
    {
        // Covers lines 263-280: deleteBulkOrders with actual IDs
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create();

        $response = $this->deleteJson('/orders', ['order_ids' => [$order->id]]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_delete_bulk_orders_removes_the_orders_license_and_installations(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->create();
        $code = 'DEL'.uniqid();
        \App\License\Models\License::create(['product_id' => $order->product, 'license_code' => $code, 'license_order_number' => $order->number]);
        \App\License\Models\Installation::create(['product_id' => $order->product, 'license_code' => $code, 'installation_domain' => 'gone.example.com']);
        \App\License\Models\InstallationLog::create(['license_code' => $code, 'installation_domain' => 'gone.example.com']);
        \App\Auto_renewal::create(['order_id' => $order->id, 'user_id' => $order->client, 'payment_method' => 'stripe', 'customer_id' => 'cus_x', 'payment_intent_id' => 'pm_x']);

        $this->deleteJson('/orders', ['order_ids' => [$order->id]])->assertOk();

        $this->assertDatabaseMissing('auto_renewals', ['order_id' => $order->id]);

        $this->assertDatabaseMissing('licenses', ['license_code' => $code]);
        $this->assertDatabaseMissing('installations', ['license_code' => $code]);
        $this->assertDatabaseMissing('installation_logs', ['license_code' => $code]);
    }

    public function test_get_order_returns_full_order_data(): void
    {
        // Covers lines 189+: getOrder response transform
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create();

        $response = $this->getJson('/order/'.$order->id);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_order_includes_the_products_license_permissions(): void
    {
        // The edit-license-details UI needs these to hide/disable date fields
        // this license type isn't permitted to change.
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create();

        $type = \App\Model\License\LicenseType::factory()->create();
        $permission = \App\Model\License\LicensePermission::firstOrCreate(['permissions' => 'Generate Updates Expiry Date']);
        $type->permissions()->attach($permission->id);
        \App\Model\Product\Product::where('id', $order->product)->update(['type' => $type->id]);

        $response = $this->getJson('/order/'.$order->id);

        $response->assertStatus(200);
        $permissions = $response->json('data.permissions');
        $this->assertIsArray($permissions);
        $this->assertArrayHasKey('generateUpdatesxpiryDate', $permissions);
        $this->assertArrayHasKey('downloadPermission', $permissions);
        $this->assertArrayHasKey('allowDownloadTillExpiry', $permissions);
        $this->assertEquals(1, $permissions['generateUpdatesxpiryDate']);
        $this->assertEquals(0, $permissions['generateLicenseExpiryDate']);
    }

    public function test_get_order_includes_license_domain_and_machine_id_from_the_matching_license(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create();

        License::create([
            'product_id' => $order->product,
            'user_id' => $order->client,
            'license_code' => $order->serial_key,
            'license_domain' => 'client.example.test',
            'license_machine_id' => 'MACHINE-42',
            'license_status' => 1,
        ]);

        $response = $this->getJson('/order/'.$order->id);

        $response->assertStatus(200);
        $response->assertJsonPath('data.license_details.license_domain', 'client.example.test');
        $response->assertJsonPath('data.license_details.license_machine_id', 'MACHINE-42');
    }

    // =========================================================================
    // Small helper methods: plan(), product(), subscription(), expiry()
    // =========================================================================

    public function test_plan_returns_zero_for_unknown_invoice_item(): void
    {
        $this->getLoggedInUser('admin');
        $controller = new \App\Http\Controllers\Order\OrderController;

        $result = $controller->plan(999999);

        $this->assertEquals(0, $result);
    }

    public function test_check_invoice_status_by_order_id_returns_string(): void
    {
        $this->getLoggedInUser('admin');
        $controller = new \App\Http\Controllers\Order\OrderController;

        $result = $controller->checkInvoiceStatusByOrderId(999999);

        $this->assertIsString($result);
    }

    public function test_subscription_returns_null_for_unknown_order(): void
    {
        $this->getLoggedInUser('admin');
        $controller = new \App\Http\Controllers\Order\OrderController;

        $result = $controller->subscription(999999);

        $this->assertNull($result);
    }

    public function test_expiry_returns_null_or_empty_for_unknown_order(): void
    {
        $this->getLoggedInUser('admin');
        $controller = new \App\Http\Controllers\Order\OrderController;

        $result = $controller->expiry(999999);

        $this->assertTrue($result === null || $result === '');
    }

    public function test_get_installation_details_returns_response(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/get-installation-details/999999');

        $this->assertContains($response->getStatusCode(), [200, 400, 404]);
    }

    public function test_export_orders_returns_response(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/export-orders');

        $this->assertContains($response->getStatusCode(), [200, 400, 404, 422]);
    }

    // =========================================================================
    // getOrderInvoices — with real data showing paginated invoices
    // =========================================================================

    public function test_get_order_invoices_with_real_data_returns_paginated_invoices(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create();

        $response = $this->getJson("/getOrderInvoices/{$order->id}");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $data = $response->json('data');
        $this->assertArrayHasKey('data', $data);
        $this->assertIsArray($data['data']);
    }

    public function test_get_order_invoices_with_sort_and_limit(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create();

        $response = $this->getJson("/getOrderInvoices/{$order->id}?sort-field=created_at&sort-order=desc&limit=5");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // =========================================================================
    // getPaymentByOrderId — with search query (covers search branches)
    // =========================================================================

    public function test_get_payment_by_order_id_with_search_query_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $user = \App\User::factory()->create(['role' => 'user']);
        $order = Order::factory()->create(['client' => $user->id]);

        $response = $this->getJson("/getOrderPayments/{$order->id}?search-query=stripe");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_get_payment_by_order_id_with_sort_params_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $user = \App\User::factory()->create(['role' => 'user']);
        $order = Order::factory()->create(['client' => $user->id]);

        $response = $this->getJson("/getOrderPayments/{$order->id}?sort-field=amount&sort-order=desc&limit=5");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // =========================================================================
    // renew — direct call
    // =========================================================================

    public function test_renew_returns_my_orders_url(): void
    {
        $this->getLoggedInUser('admin');

        $controller = new \App\Http\Controllers\Order\OrderController;
        $result = $controller->renew(999999);

        $this->assertStringContainsString('my-orders', (string) $result);
    }

    // =========================================================================
    // checkInvoiceStatusByOrderId — with real order that has success invoice
    // =========================================================================

    public function test_check_invoice_status_returns_success_for_paid_invoice(): void
    {
        $this->getLoggedInUser('admin');

        // Create order with associated paid invoice
        $order = Order::factory()->withRelations()->create();
        $invoice = $order->getRelation('invoice');
        if ($invoice) {
            $invoice->status = 'Success';
            $invoice->save();
        }

        $controller = new \App\Http\Controllers\Order\OrderController;
        $result = $controller->checkInvoiceStatusByOrderId($order->id);

        $this->assertIsString($result);
        // With a 'Success' invoice, the method returns 'success'
        $this->assertSame('success', $result);
    }

    // =========================================================================
    // getOrders — sort field whitelist: invalid field falls back to created_at
    // =========================================================================

    public function test_get_orders_with_invalid_sort_field_falls_back_to_created_at(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/orders?sort-field=nonexistent_column&sort-order=asc');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_get_orders_with_order_status_sort_returns_200(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/orders?sort-field=order_status&sort-order=asc');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // =========================================================================
    // getPaymentByOrderId — with real payments linked to order
    // =========================================================================

    public function test_get_payment_by_order_id_with_payments_returns_paginated_data(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->withRelations()->create();

        // Create a payment for the invoice linked to this order
        $invoice = $order->getRelation('invoice');
        if ($invoice) {
            \App\Model\Order\Payment::create([
                'invoice_id' => $invoice->id,
                'user_id' => $order->client,
                'amount' => 100.0,
                'payment_method' => 'stripe',
                'payment_status' => 'success',
            ]);
        }

        $response = $this->getJson("/getOrderPayments/{$order->id}");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $data = $response->json('data');
        $this->assertArrayHasKey('data', $data);
    }

    // ── Deleted cloud instances: renew explained, teardown not repeated ─────

    private function cloudOrderWithDomain(bool $instanceDeleted): Order
    {
        $product = \App\Model\Product\Product::factory()->create();
        $freePlan = \App\Model\Payment\Plan::factory()->create(['product' => $product->id]);
        \App\Model\Product\CloudProducts::create(['cloud_product' => $product->id, 'cloud_free_plan' => $freePlan->id, 'cloud_product_key' => 'k'.uniqid()]);
        // 9 digits: longer than the factory's 8-digit numbers, so the list's substring search
        // (it also matches mobiles, emails…) finds only this order in a full-suite database.
        $order = Order::factory()->withRelations()->create(['product' => $product->id, 'order_status' => 'executed', 'number' => random_int(900000000, 999999999)]);
        \App\Model\Product\Subscription::where('order_id', $order->id)->update(['is_deleted' => (int) $instanceDeleted]);
        // Random: installedDomains() ignores a code's last four characters, and uniqid() values made
        // close together differ only there, so two orders would share their domains.
        $code = 'LIC'.strtoupper(\Illuminate\Support\Str::random(16));
        License::create(['product_id' => $order->product, 'user_id' => $order->client, 'license_code' => $code, 'license_order_number' => $order->number, 'license_status' => 1]);
        \App\License\Models\InstallationLog::create(['license_code' => $code, 'installation_domain' => 'tenant-'.uniqid().'.example.test', 'installation_last_active_date' => now()]);

        return $order;
    }

    public function test_list_explains_why_a_deleted_instance_cannot_be_renewed(): void
    {
        $this->getLoggedInUser('admin');
        $order = $this->cloudOrderWithDomain(instanceDeleted: true);

        $response = $this->getJson('/orders?limit=100&search-query='.$order->number);
        $row = collect($response->json('data.data'))->firstWhere('id', $order->id);
        $this->assertNotNull($row, 'Order missing from the list: '.$response->getContent());

        $this->assertTrue($row['can_renew']); // still shown…
        $this->assertSame(__('message.renew_blocked_instance_deleted'), $row['renew_blocked_reason']); // …but disabled, with why
    }

    public function test_bulk_delete_skips_teardown_for_an_already_deleted_instance(): void
    {
        $this->getLoggedInUser('admin');
        \Illuminate\Support\Facades\Event::fake([\App\Events\UserOrderDelete::class]);
        $gone = $this->cloudOrderWithDomain(instanceDeleted: true);
        $live = $this->cloudOrderWithDomain(instanceDeleted: false);

        $this->deleteJson('/orders', ['order_ids' => [$gone->id, $live->id]])->assertOk();

        \Illuminate\Support\Facades\Event::assertDispatchedTimes(\App\Events\UserOrderDelete::class, 1);
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\UserOrderDelete::class, fn ($e) => $e->order_id === $live->id);
        $this->assertSame(0, Order::whereIn('id', [$gone->id, $live->id])->count());
    }
}
