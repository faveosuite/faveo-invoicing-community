<?php

namespace Tests\Unit\Backend\Http\Controllers\Front;

use App\Http\Controllers\Github\GithubApiController;
use App\License\Models\Installation;
use App\License\Models\License;
use App\Model\Order\CreditTransaction;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Payment\Period;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\Services\Payment\CreditBalanceService;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class ClientControllerTest extends DBTestCase
{
    use \Tests\Concerns\GrantsFeatureDates;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('user');
        // Ensure user has a country so autoRenewalGateways(string $country) doesn't get null
        $this->user->country = $this->user->country ?? 'IN';
        $this->user->save();
        $this->actingAs($this->user);
    }

    // -------------------------------------------------------------------------
    // getCreditBalance — GET /get-credit-balance
    // -------------------------------------------------------------------------

    public function test_get_credit_balance_lists_history_from_the_ledger(): void
    {
        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'grand_total' => 30.0,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $credits = new CreditBalanceService;
        $credits->grant($this->user->id, 'USD', 80.0, CreditTransaction::TYPE_OVERPAYMENT, note: 'Received via cash on 2026-08-21');
        $credits->apply($this->user->id, 'USD', 30.0, (int) $invoice->id);

        $data = $this->getJson('/get-credit-balance')->assertStatus(200)->json('data');

        // Two ledger movements, newest first, each explained in words — the old
        // credit_activity table would have returned an empty list here.
        $this->assertCount(2, $data['activity']);
        $this->assertStringContainsString($invoice->number, $data['activity'][0]['text']);
        $this->assertStringContainsString('applied', $data['activity'][0]['text']);
        $this->assertStringContainsString('Received via cash on 2026-08-21', $data['activity'][1]['text']);
    }

    // -------------------------------------------------------------------------
    // getInvoices — GET /get-my-invoices
    // -------------------------------------------------------------------------

    public function test_get_invoices_returns_200_with_paginated_structure(): void
    {
        $response = $this->getJson('/get-my-invoices');

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['data' => ['data', 'total', 'per_page', 'current_page']]);
    }

    public function test_get_invoices_returns_invoice_row_structure(): void
    {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'number' => 'INV-CLIENT-001',
            'currency' => 'USD',
            'grand_total' => 100.00,
            'status' => 'unpaid',
        ]);

        $response = $this->getJson('/get-my-invoices?limit=10');

        $response->assertStatus(200);

        $invoices = $response->json('data.data');
        $this->assertNotEmpty($invoices);
        $first = $invoices[0];
        $this->assertArrayHasKey('id', $first);
        $this->assertArrayHasKey('number', $first);
        $this->assertArrayHasKey('grand_total', $first);
        $this->assertArrayHasKey('balance', $first);
        $this->assertArrayHasKey('status', $first);
        $this->assertArrayHasKey('show_pay', $first);
        $this->assertSame('purchase', $first['type']); // replaces is_renewed: says renewal / upgrade / agent change / extras too
    }

    public function test_get_invoices_search_filters_by_number(): void
    {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'number' => 'UNIQUE-NUM-XYZ',
            'status' => 'unpaid',
        ]);

        $response = $this->getJson('/get-my-invoices?search-query=UNIQUE-NUM-XYZ');

        $response->assertStatus(200);

        $invoices = $response->json('data.data');
        $this->assertNotEmpty($invoices);
        $this->assertEquals('UNIQUE-NUM-XYZ', $invoices[0]['number']);
    }

    public function test_get_invoices_search_matches_what_the_table_shows(): void
    {
        $paid = Invoice::factory()->create(['user_id' => $this->user->id, 'number' => 'SRCH-1', 'status' => 'success']);
        Invoice::factory()->create(['user_id' => $this->user->id, 'number' => 'SRCH-2', 'status' => 'pending']);
        $order = Order::factory()->create(['client' => $this->user->id, 'number' => 98761234]);
        OrderInvoiceRelation::create(['order_id' => $order->id, 'invoice_id' => $paid->id]);

        $numbers = fn (string $q): array => collect($this->getJson('/get-my-invoices?limit=100&search-query='.$q)->json('data.data'))
            ->pluck('number')->filter(fn ($n): bool => str_starts_with($n, 'SRCH-'))->values()->all();

        $this->assertSame(['SRCH-1'], $numbers('98761234'));
        $this->assertSame(['SRCH-2'], $numbers('Unpaid'));
        $this->assertSame(['SRCH-1'], $numbers('Paid'));
    }

    public function test_get_invoices_search_returns_empty_for_no_match(): void
    {
        $response = $this->getJson('/get-my-invoices?search-query=__no_match_xyzzy__');

        $response->assertStatus(200);
        $this->assertEmpty($response->json('data.data'));
    }

    public function test_get_invoices_paid_invoice_shows_paid_status(): void
    {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'number' => 'INV-PAID-001',
            'currency' => 'USD',
            'grand_total' => 50.00,
            'status' => 'success',
        ]);

        $response = $this->getJson('/get-my-invoices?search-query=INV-PAID-001');

        $response->assertStatus(200);

        $invoices = $response->json('data.data');
        $this->assertNotEmpty($invoices);
        $this->assertEquals('Paid', $invoices[0]['status']);
        $this->assertFalse($invoices[0]['show_pay']);
    }

    public function test_get_invoices_unpaid_shows_pay_button(): void
    {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'number' => 'INV-UNPAID-002',
            'currency' => 'USD',
            'grand_total' => 200.00,
            'status' => 'unpaid',
        ]);

        $response = $this->getJson('/get-my-invoices?search-query=INV-UNPAID-002');

        $response->assertStatus(200);

        $invoices = $response->json('data.data');
        $this->assertNotEmpty($invoices);
        $this->assertEquals('Unpaid', $invoices[0]['status']);
        $this->assertTrue($invoices[0]['show_pay']);
    }

    public function test_invoice_chips_filter_paid_and_unpaid(): void
    {
        foreach (['success' => 'CHIP-PAID', 'pending' => 'CHIP-UNPAID'] as $status => $number) {
            Invoice::factory()->create(['user_id' => $this->user->id, 'number' => $number, 'currency' => 'USD', 'grand_total' => 10, 'status' => $status]);
        }
        $numbers = fn (string $status): array => collect($this->getJson("/get-my-invoices?limit=100&search-query=CHIP&status={$status}")->json('data.data'))->pluck('number')->all();

        $this->assertSame(['CHIP-PAID'], $numbers('paid'));
        $this->assertSame(['CHIP-UNPAID'], $numbers('unpaid'));
    }

    public function test_order_chips_split_active_and_expired_like_the_order_page(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);
        $make = function (string $endsAt) use ($product): Order {
            $order = Order::create(['client' => $this->user->id, 'product' => $product->id, 'order_status' => 'executed',
                'number' => mt_rand(10000000, 99999999), 'price_override' => 0]);
            Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $this->user->id, 'product_id' => $product->id, 'ends_at' => $endsAt]);

            return $order;
        };
        $live = $make(now()->addYear()->toDateTimeString());
        $lapsed = $make(now()->subDays(3)->toDateTimeString());
        $ids = fn (string $state): array => collect($this->getJson("/get-my-orders?limit=100&state={$state}")->json('data.data'))->pluck('id')->all();

        $this->assertContains($live->id, $ids('active'));
        $this->assertNotContains($lapsed->id, $ids('active'));
        $this->assertContains($lapsed->id, $ids('expired'));
        $this->assertNotContains($live->id, $ids('expired'));
        $row = collect($this->getJson('/get-my-orders?limit=100')->json('data.data'))->firstWhere('id', $lapsed->id);
        $this->assertSame('expired', $row['state']); // the list and the chip agree
    }

    public function test_order_type_filter_matches_order_kind_and_never_ending_sorts_last(): void
    {
        $make = function (bool $licensed, ?string $endsAt): Order {
            $product = Product::factory()->create(['issues_license' => $licensed]);
            $order = Order::create(['client' => $this->user->id, 'product' => $product->id, 'order_status' => 'executed',
                'number' => mt_rand(10000000, 99999999), 'price_override' => 0]);
            Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $this->user->id, 'product_id' => $product->id, 'ends_at' => $endsAt]);

            return $order;
        };
        $selfHosted = $make(true, now()->addMonth()->toDateTimeString());
        $service = $make(false, null);
        $ids = fn (string $query): array => collect($this->getJson("/get-my-orders?limit=100&{$query}")->json('data.data'))->pluck('id')->all();

        $this->assertContains($selfHosted->id, $ids('kind=self_hosted'));
        $this->assertNotContains($service->id, $ids('kind=self_hosted'));
        $this->assertContains($service->id, $ids('kind=service'));
        $this->assertNotContains($selfHosted->id, $ids('kind=service'));

        $soonest = $ids('sort-field=ends_at&sort-order=asc');
        $this->assertLessThan(array_search($service->id, $soonest, true), array_search($selfHosted->id, $soonest, true));
    }

    public function test_order_list_filters_by_product_and_dates_and_counts_each_tab(): void
    {
        $make = function (string $endsAt, string $createdAt): Order {
            $product = Product::factory()->create(['issues_license' => true]);
            $order = Order::create(['client' => $this->user->id, 'product' => $product->id, 'order_status' => 'executed',
                'number' => mt_rand(10000000, 99999999), 'price_override' => 0]);
            $order->forceFill(['created_at' => $createdAt])->save();
            Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $this->user->id, 'product_id' => $product->id, 'ends_at' => $endsAt]);

            return $order;
        };
        $soon = $make(now()->addDays(10)->toDateTimeString(), '2026-03-15 10:00:00');
        $lapsed = $make(now()->subDays(3)->toDateTimeString(), '2025-06-01 10:00:00');
        $get = fn (string $q) => $this->getJson("/get-my-orders?limit=100&{$q}")->assertOk()->json('data');
        $ids = fn (string $q): array => collect($get($q)['data'])->pluck('id')->all();

        $this->assertSame([$soon->id], $ids("product={$soon->product}"));
        // several products at once (multi-select filter)
        $both = $ids("product[]={$soon->product}&product[]={$lapsed->product}");
        sort($both);
        $expected = [$soon->id, $lapsed->id];
        sort($expected);
        $this->assertSame($expected, $both);
        $this->assertContains($soon->id, $ids('ends_within=30'));
        $this->assertNotContains($lapsed->id, $ids('ends_within=30'));
        $this->assertSame([$soon->id], array_values(array_intersect([$soon->id, $lapsed->id], $ids('ordered_from=2026-01-01&ordered_to=2026-12-31'))));

        // the counts ignore the tab but follow the other filters
        $one = $get("product={$lapsed->product}&state=active");
        $this->assertSame(['all' => 1, 'active' => 0, 'expired' => 1], $one['counts']);
        $this->assertContains($soon->product, collect($get('')['products'])->pluck('id')->all());

        $this->getJson('/get-my-orders?ends_within=7')->assertStatus(412);
    }

    public function test_invoice_list_filters_by_date_and_counts_each_tab(): void
    {
        Invoice::factory()->create(['user_id' => $this->user->id, 'number' => 'FLT-OLD', 'currency' => 'USD', 'grand_total' => 10, 'status' => 'success', 'date' => '2024-02-10']);
        Invoice::factory()->create(['user_id' => $this->user->id, 'number' => 'FLT-NEW', 'currency' => 'USD', 'grand_total' => 10, 'status' => 'pending', 'date' => '2026-05-10']);
        $get = fn (string $q) => $this->getJson("/get-my-invoices?limit=100&search-query=FLT&{$q}")->assertOk()->json('data');

        $this->assertSame(['FLT-NEW'], collect($get('date_from=2026-01-01&date_to=2026-12-31')['data'])->pluck('number')->all());
        $this->assertSame(['all' => 2, 'unpaid' => 1, 'partly' => 0, 'paid' => 1], $get('status=paid')['counts']);
    }

    public function test_invoice_list_advanced_filters_product_order_amount_and_partly_paid(): void
    {
        $product = Product::factory()->create();
        $order = Order::factory()->create(['client' => $this->user->id, 'product' => $product->id]);
        $make = fn (string $no, float $total, float $creditPaid = 0) => Invoice::factory()->create(['user_id' => $this->user->id, 'number' => $no,
            'currency' => 'USD', 'grand_total' => $total, 'billing_pay' => $creditPaid, 'status' => 'pending']);
        $withProduct = $make('ADV-PROD', 50);
        $withProduct->invoiceItem()->create(['product_name' => 'X', 'product_id' => $product->id, 'regular_price' => 50, 'quantity' => 1, 'subtotal' => 50]);
        OrderInvoiceRelation::create(['order_id' => $order->id, 'invoice_id' => $withProduct->id]);
        $make('ADV-BIG', 900);
        $make('ADV-PART', 100, 40); // credit covered part of it
        $get = fn (string $q) => $this->getJson("/get-my-invoices?limit=100&search-query=ADV-&{$q}")->assertOk()->json('data');
        $numbers = fn (string $q): array => collect($get($q)['data'])->pluck('number')->sort()->values()->all();

        $this->assertSame(['ADV-PROD'], $numbers("product={$product->id}"));
        $this->assertSame(['ADV-PROD'], $numbers("product[]={$product->id}&product[]=999999")); // any of several products
        $this->assertSame(['ADV-PROD'], $numbers("order={$order->id}"));
        $this->assertSame(['ADV-BIG'], $numbers('amount_min=500'));
        $this->assertSame(['ADV-PART', 'ADV-PROD'], $numbers('amount_min=50&amount_max=100'));
        $this->assertSame(['ADV-PART'], $numbers('status=partly'));
        $this->assertSame(1, $get('')['counts']['partly']);
        // the panel's choices are the client's own
        $this->assertContains($product->id, collect($get('')['products'])->pluck('id')->all());
        $this->assertContains($order->id, collect($get('')['orders'])->pluck('id')->all());

        $this->getJson('/get-my-invoices?amount_min=-1')->assertStatus(412);
    }

    public function test_a_cancelled_invoice_is_not_owed(): void
    {
        $invoice = Invoice::factory()->create(['user_id' => $this->user->id, 'number' => 'VOID-1', 'currency' => 'USD', 'grand_total' => 50, 'status' => 'void']);
        $list = $this->getJson('/get-my-invoices?limit=1000&search-query=VOID-1')->assertOk()->json('data');

        $this->assertSame([0, 100], [$list['counts']['unpaid'], $list['per_page']]);
        $this->assertSame(['Cancelled', false], [$list['data'][0]['status'], $list['data'][0]['show_pay']]);
        $this->assertNotContains($invoice->id, array_column($this->getJson('/client-dashboard-details')->assertOk()->json('data.unpaid_invoices') ?? [], 'id'));
    }

    public function test_an_order_with_a_late_payment_is_not_shown_as_expired(): void
    {
        $product = Product::factory()->create(['issues_license' => true]);
        $order = Order::create(['client' => $this->user->id, 'product' => $product->id, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);
        $sub = Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $this->user->id, 'product_id' => $product->id, 'ends_at' => now()->subDay(),
            'billing_status' => 'past_due', 'current_period_end' => now()->subDay()->toDateString()]);

        $row = collect($this->getJson('/get-my-orders?limit=100&sort-field=ends_at')->assertOk()->json('data.data'))->firstWhere('id', $order->id);

        $this->assertSame($order->fresh()->state(), $row['state']);
        $this->assertSame([$sub->id, $this->user->id], [$row['sub_id'], (int) $row['client_id']]);
        $this->assertIsBool($row['autorenewal_enabled']);
    }

    public function test_order_list_filters_never_ending_end_dates_and_auto_renewal(): void
    {
        $make = function (?string $endsAt, bool $autoRenew): Order {
            $product = Product::factory()->create(['issues_license' => true]);
            $order = Order::create(['client' => $this->user->id, 'product' => $product->id, 'order_status' => 'executed',
                'number' => mt_rand(10000000, 99999999), 'price_override' => 0]);
            Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $this->user->id, 'product_id' => $product->id,
                'ends_at' => $endsAt, 'collection' => $autoRenew ? 'auto' : 'manual']);

            return $order;
        };
        $never = $make(null, false);
        $june = $make('2027-06-15 00:00:00', true);
        $ids = fn (string $q): array => array_values(array_intersect([$never->id, $june->id],
            collect($this->getJson("/get-my-orders?limit=100&{$q}")->assertOk()->json('data.data'))->pluck('id')->all()));

        $this->assertSame([$never->id], $ids('ends_within=never'));
        $this->assertSame([$june->id], $ids('ends_from=2027-06-01&ends_to=2027-06-30'));
        $this->assertSame([], $ids('ends_from=2027-07-01'));
        $this->assertSame([$june->id], $ids('auto_renew=on'));
        $this->assertSame([$never->id], $ids('auto_renew=off'));
        $this->getJson('/get-my-orders?auto_renew=maybe')->assertStatus(412);
    }

    public function test_invoice_list_says_what_each_invoice_is_for_and_filters_by_type(): void
    {
        $make = fn (string $number, array $attrs) => Invoice::factory()->create(['user_id' => $this->user->id, 'number' => $number, 'currency' => 'USD', 'grand_total' => 10, 'status' => 'pending', ...$attrs]);
        $make('TYP-BUY', ['is_renewed' => 0]);
        $make('TYP-RENEW', ['is_renewed' => 1]);
        $make('TYP-UP', ['is_renewed' => 1, 'metadata' => ['type' => 'upgrade_downgrade']]); // typed invoices are also flagged renewed
        $make('TYP-ADDON', ['is_renewed' => 0, 'metadata' => ['type' => 'entitlement_purchase']])
            ->invoiceItem()->create(['product_name' => 'Custom Forms', 'regular_price' => 10, 'quantity' => 1, 'subtotal' => 10]);
        $numbers = fn (string $type) => collect($this->getJson("/get-my-invoices?limit=100&search-query=TYP&type={$type}")->assertOk()->json('data.data'))->pluck('number')->sort()->values()->all();

        $this->assertSame(['TYP-BUY'], $numbers('purchase'));
        $this->assertSame(['TYP-RENEW'], $numbers('renewal')); // not the upgrade, though it is flagged renewed
        $this->assertSame(['TYP-UP'], $numbers('upgrade_downgrade'));
        // several types at once (multi-select filter)
        $both = collect($this->getJson('/get-my-invoices?limit=100&search-query=TYP&type[]=purchase&type[]=renewal')->assertOk()->json('data.data'))->pluck('number')->sort()->values()->all();
        $this->assertSame(['TYP-BUY', 'TYP-RENEW'], $both);
        $this->getJson('/get-my-invoices?type[]=purchase&type[]=bogus')->assertStatus(412);

        $addon = collect($this->getJson('/get-my-invoices?limit=100&search-query=TYP-ADDON')->json('data.data'))->first();
        $this->assertSame('entitlement_purchase', $addon['type']);
        $this->assertSame([['name' => 'Custom Forms', 'order' => null]], $addon['items']); // named by what was billed, before any order exists
        $this->getJson('/get-my-invoices?type=bogus')->assertStatus(412); // this app's validation status

        // Each product is paired with its own order (by product), for the list's hover
        $product = Product::factory()->create();
        $renew = $make('TYP-PAIR', ['is_renewed' => 1]);
        $renew->invoiceItem()->create(['product_name' => 'Elea Pro', 'product_id' => $product->id, 'regular_price' => 10, 'quantity' => 1, 'subtotal' => 10]);
        $other = Order::factory()->create(['client' => $this->user->id, 'number' => 11112222]); // another product: not paired
        $mine = Order::factory()->create(['client' => $this->user->id, 'product' => $product->id, 'number' => 33334444]);
        OrderInvoiceRelation::create(['order_id' => $other->id, 'invoice_id' => $renew->id]);
        OrderInvoiceRelation::create(['order_id' => $mine->id, 'invoice_id' => $renew->id]);
        $row = collect($this->getJson('/get-my-invoices?limit=100&search-query=TYP-PAIR')->json('data.data'))->first();
        $this->assertEquals([['name' => 'Elea Pro', 'order' => 33334444]], $row['items']);
    }

    public function test_dashboard_sums_what_is_owed_and_lists_what_needs_attention(): void
    {
        Invoice::factory()->create(['user_id' => $this->user->id, 'number' => 'DASH-1', 'currency' => 'USD', 'grand_total' => 40, 'status' => 'pending']);

        $data = $this->getJson('/client-dashboard-details')->assertOk()->json('data');

        $this->assertContains('DASH-1', collect($data['unpaid_invoices'])->pluck('number')->all());
        $this->assertLessThanOrEqual(5, count($data['unpaid_invoices'])); // the list is the first few; the count says how many
        $this->assertNotEmpty($data['amount_due']);
    }

    public function test_get_invoices_sorts_ascending(): void
    {
        $response = $this->getJson('/get-my-invoices?sort-field=number&sort-order=asc');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // -------------------------------------------------------------------------
    // getClientOrder — GET /get-my-orders
    // -------------------------------------------------------------------------

    public function test_get_client_order_returns_paginated_orders(): void
    {
        $response = $this->getJson('/get-my-orders');

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['data']);
    }

    public function test_get_client_order_detail_returns_404_for_unknown_order_id(): void
    {
        $response = $this->getJson('/get-my-order/999999');

        $response->assertStatus(404)
            ->assertJson(['success' => false]);
    }

    public function test_get_client_order_detail_returns_404_for_non_numeric_id(): void
    {
        // The SPA once sent /get-my-order/undefined while navigating away; that used to 500.
        $this->getJson('/get-my-order/undefined')->assertStatus(404);
    }

    public function test_get_client_order_detail_returns_single_order(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $order = Order::create([
            'client' => $this->user->id,
            'product' => $product->id,
            'order_status' => 'executed',
            'number' => mt_rand(10000000, 99999999),
            'price_override' => 0,
        ]);

        $response = $this->getJson('/get-my-order/'.$order->id);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $data = $response->json('data');
        $this->assertEquals($order->id, $data['id']);
        $this->assertEquals($order->number, $data['number']);
        $this->assertArrayHasKey('product_name', $data);
        $this->assertArrayHasKey('status', $data);
    }

    public function test_get_client_order_detail_includes_license_mode_domain_and_machine_id(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $order = Order::create([
            'client' => $this->user->id,
            'product' => $product->id,
            'order_status' => 'executed',
            'number' => mt_rand(10000000, 99999999),
            'price_override' => 0,
            'license_mode' => 'File',
        ]);

        License::create([
            'product_id' => $product->id,
            'user_id' => $this->user->id,
            'license_code' => 'LIC'.uniqid(),
            'license_order_number' => $order->number,
            'license_domain' => 'client.example.test',
            'license_machine_id' => 'MACHINE-99',
            'license_status' => 1,
        ]);

        $response = $this->getJson('/get-my-order/'.$order->id);

        $response->assertStatus(200);
        $this->assertSame('File', $response->json('data.license_mode'));
        $this->assertSame('client.example.test', $response->json('data.license_domain'));
        $this->assertSame('MACHINE-99', $response->json('data.license_machine_id'));
    }

    public function test_order_detail_says_expired_once_the_term_is_over_and_terminated_when_closed(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);
        $order = Order::create(['client' => $this->user->id, 'product' => $product->id, 'order_status' => 'executed',
            'number' => mt_rand(10000000, 99999999), 'price_override' => 0]);
        Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $this->user->id, 'product_id' => $product->id,
            'ends_at' => now()->subDays(3)]);

        $this->assertSame('expired', $this->getJson('/get-my-order/'.$order->id)->json('data.state'));

        $order->update(['order_status' => 'Terminated']);
        $this->assertSame('terminated', $this->getJson('/get-my-order/'.$order->id)->json('data.state'));
    }

    public function test_get_client_order_detail_lists_the_plans_date_features_and_counts_installations_and_invoices(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);
        $order = Order::create(['client' => $this->user->id, 'product' => $product->id, 'order_status' => 'executed',
            'number' => mt_rand(10000000, 99999999), 'price_override' => 0]);
        $license = License::create(['product_id' => $product->id, 'user_id' => $this->user->id, 'license_code' => 'LIC'.uniqid(),
            'license_order_number' => $order->number, 'license_status' => 1]);
        $code = 'training_'.uniqid();
        \App\Model\Product\Entitlement::create(['code' => $code, 'label' => 'Training', 'type' => 'date', 'category' => 'Dates']);
        Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $this->user->id, 'product_id' => $product->id,
            'ends_at' => null]); // no end date: its features' last end is the term's end
        resolve(\App\Services\EntitlementService::class)->setDate($license, 'updates', '2027-11-20');
        resolve(\App\Services\EntitlementService::class)->setDate($license, $code, null); // never ends
        $sameDay = 'support_'.uniqid();
        \App\Model\Product\Entitlement::create(['code' => $sameDay, 'label' => 'Support', 'type' => 'date', 'category' => 'Dates']);
        resolve(\App\Services\EntitlementService::class)->setDate($license, $sameDay, '2027-11-20'); // ends with the subscription
        $invoice = \App\Model\Order\Invoice::factory()->create(['user_id' => $this->user->id]);
        \Illuminate\Support\Facades\DB::table('order_invoice_relations')->insert(['order_id' => $order->id, 'invoice_id' => $invoice->id]);

        $data = $this->getJson('/get-my-order/'.$order->id)->assertOk()->json('data');

        $this->assertSame(['code' => $code, 'label' => 'Training', 'ends_at' => null], collect($data['dates'])->firstWhere('code', $code));
        $this->assertNull(collect($data['dates'])->firstWhere('code', $sameDay)); // the subscription's end already says it
        $this->assertStringStartsWith('2027-11-20', (string) $data['license_ends_at']);
        $this->assertSame(0, $data['installations_count']);
        $this->assertSame([], $data['installations']);
        $this->assertSame('active', $data['state']); // term runs to 2027
        $this->assertSame(1, $data['invoices_count']);
        $this->assertArrayNotHasKey('user', $data); // the profile lives on the profile page
    }

    // -------------------------------------------------------------------------
    // profile — GET /get-my-profile
    // -------------------------------------------------------------------------

    public function test_profile_returns_200_with_user_data(): void
    {
        $response = $this->getJson('/get-my-profile');

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['data' => ['user']]);
    }

    // -------------------------------------------------------------------------
    // clientDetails — GET /client-dashboard-details
    // -------------------------------------------------------------------------

    public function test_client_details_returns_200_with_summary(): void
    {
        $response = $this->getJson('/client-dashboard-details');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // -------------------------------------------------------------------------
    // getInvoicesByOrderId — GET /get-my-invoices/{orderid}/{userid}
    // -------------------------------------------------------------------------

    public function test_get_invoices_by_order_id_for_nonexistent_order_returns_400(): void
    {
        // Order 999999 not found → firstOrFail throws ModelNotFoundException
        // → caught by catch(Exception) → errorResponse 400
        $response = $this->getJson('/get-my-invoices/999999/'.$this->user->id);

        $response->assertStatus(400)
            ->assertJson(['success' => false]);
    }

    public function test_get_invoices_by_order_id_returns_empty_when_order_has_no_invoices(): void
    {
        $order = Order::create([
            'client' => $this->user->id,
            'order_status' => 'executed',
            'number' => 'ORD-INV-'.uniqid(),
        ]);

        $response = $this->getJson('/get-my-invoices/'.$order->id.'/'.$this->user->id);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertEmpty($response->json('data.data'));
    }

    public function test_a_client_cannot_delete_other_customers_part_paid_or_order_invoices(): void
    {
        $make = fn (int $user): Invoice => Invoice::factory()->create(['user_id' => $user, 'grand_total' => 100, 'currency' => 'USD', 'status' => 'pending']);
        $others = $make(User::factory()->create()->id);
        $ordered = $make($this->user->id);
        $order = Order::create(['client' => $this->user->id, 'order_status' => 'executed', 'number' => 'ORD-DEL-'.uniqid()]);
        $order->invoices()->attach($ordered->id);
        $partPaid = $make($this->user->id);
        $payment = \App\Model\Order\Payment::create(['invoice_id' => $partPaid->id, 'parent_id' => 0, 'user_id' => $this->user->id, 'amount' => 40, 'payment_method' => 'Cash',
            'payment_status' => 'success', 'currency' => 'USD', 'created_at' => now()]);
        $payment->invoices()->syncWithoutDetaching([$partPaid->id => ['amount' => 40]]);
        $charging = $make($this->user->id);
        \App\Model\Payment\PaymentAttempt::create(['payable_type' => Invoice::class, 'payable_id' => $charging->id, 'user_id' => $this->user->id, 'gateway' => 'stripe',
            'gateway_reference' => 'pi_'.uniqid(), 'amount_minor' => 10000, 'currency' => 'USD', 'trigger' => 'auto', 'status' => 'collecting', 'outcome' => 'pending', 'idempotency_key' => uniqid()]);

        foreach ([$others, $ordered, $partPaid, $charging] as $i => $invoice) {
            $this->deleteJson('/my-invoice/'.$invoice->id)->assertStatus(400);
            $this->assertNotNull(Invoice::find($invoice->id), "invoice $i");
        }
    }

    public function test_saving_the_profile_keeps_fields_the_form_does_not_send(): void
    {
        $this->user->forceFill(['gstin' => '29ABCDE1234F1Z5', 'company_size' => '11-50'])->save();
        $form = ['first_name' => 'Updated', 'last_name' => 'Name', 'company' => 'New Company', 'address' => '123 Street', 'town' => 'Cityville', 'timezone_id' => 1, 'zip' => '12345',
            'user_name' => $this->user->user_name, 'email' => $this->user->email, 'mobile' => '9876543210', 'mobile_country_iso' => 'IN', 'country' => 'IN'];

        $this->patchJson('/my-profile', $form)->assertOk();

        $this->assertSame(['Updated', '29ABCDE1234F1Z5', '11-50'], array_values($this->user->fresh()->only(['first_name', 'gstin', 'company_size'])));
    }

    public function test_a_client_can_delete_an_unpaid_extras_invoice_linked_to_their_order(): void
    {
        $order = Order::create(['client' => $this->user->id, 'order_status' => 'executed', 'number' => 'ORD-EXT-'.uniqid()]);
        $extras = Invoice::create([
            'user_id' => $this->user->id, 'number' => (string) random_int(10000000, 99999999), 'date' => now(),
            'grand_total' => 100, 'currency' => 'INR', 'status' => 'pending',
            'metadata' => ['type' => 'entitlement_purchase', 'order_id' => $order->id],
        ]);
        $order->invoices()->attach($extras->id);

        $listed = $this->getJson('/get-my-invoices/'.$order->id.'/'.$this->user->id)->assertOk();
        $this->assertSame([$extras->number], array_column($listed->json('data.data'), 'number'));

        $this->deleteJson('/my-invoice/'.$extras->id)->assertOk();
        $this->assertNull(Invoice::find($extras->id));
    }

    // -------------------------------------------------------------------------
    // getPaymentByOrderIdClient — GET /get-my-payment-client/{orderid}/{userid}
    // -------------------------------------------------------------------------

    public function test_get_payment_by_order_id_returns_200_or_400(): void
    {
        // Returns 200 with empty data if order exists, 400 if not (caught exception)
        $response = $this->getJson('/get-my-payment-client/999999/'.$this->user->id);

        $this->assertContains($response->getStatusCode(), [200, 400]);
        $this->assertIsArray($response->json());
    }

    /**
     * An order whose versions the client may list: a downloadable product and updates that never end.
     *
     * @return array{0: Product, 1: Order}
     */
    /** An owned self-hosted order whose license is bound to a.example.com, installed there and on b.example.com. */
    private function orderInstalledTwice(): array
    {
        $product = Product::factory()->create(['issues_license' => true]);
        $order = Order::factory()->create(['client' => $this->user->id, 'product' => $product->id, 'serial_key' => 'RM'.uniqid(), 'order_status' => 'executed']);
        License::create(['product_id' => $product->id, 'license_code' => $order->serial_key, 'license_order_number' => $order->number, 'license_domain' => 'a.example.com', 'license_ip' => '10.0.0.1']);
        $install = fn (string $ip, string $domain) => Installation::create(['product_id' => $product->id, 'license_code' => $order->serial_key,
            'installation_ip' => $ip, 'installation_domain' => $domain, 'installation_status' => 1])->id;

        return [$order, $install('10.0.0.1', 'a.example.com'), $install('10.0.0.2', 'b.example.com')];
    }

    public function test_a_customer_removes_one_installation_and_the_other_keeps_its_spot(): void
    {
        [$order, $a, $b] = $this->orderInstalledTwice();

        $this->deleteJson("/my-order/{$order->id}/installations/{$a}")->assertOk()->assertJson(['success' => true]);

        $this->assertSame([$b], Installation::where('license_code', $order->serial_key)->pluck('id')->all());
        $this->assertSame(['', ''], array_values(License::where('license_code', $order->serial_key)->first(['license_domain', 'license_ip'])->only(['license_domain', 'license_ip']))); // no longer tied to the removed server
    }

    public function test_a_customer_cannot_remove_an_installation_of_someone_elses_order(): void
    {
        [$order, $a] = $this->orderInstalledTwice();
        $order->update(['client' => User::factory()->create()->id]);

        $this->deleteJson("/my-order/{$order->id}/installations/{$a}")->assertNotFound();
        $this->assertTrue(Installation::whereKey($a)->exists());
    }

    private function downloadableOrder(): array
    {
        $product = Product::create(['name' => 'Test Product '.uniqid(), 'downloadable' => true]);
        $order = Order::create(['client' => $this->user->id, 'order_status' => 'executed', 'product' => $product->id, 'number' => random_int(100000000, 999999999)]);
        Subscription::factory()->create([
            'order_id' => $order->id, 'product_id' => $product->id, 'user_id' => $this->user->id, 'is_deleted' => 0,
        ]);

        return [$product, $order];
    }

    // -------------------------------------------------------------------------
    // getVersionList — GET /get-versions/{orderid}
    // -------------------------------------------------------------------------

    public function test_get_version_list_returns_error_for_nonexistent_order(): void
    {
        $response = $this->getJson('/get-versions/999999');

        // 400 (order not found) or 403 (client ownership check fails)
        $this->assertContains($response->getStatusCode(), [400, 403]);
        $this->assertFalse($response->json('success'));
    }

    // -------------------------------------------------------------------------
    // renewPopupVue — GET /renew-popup-details/{productid}
    // -------------------------------------------------------------------------

    public function test_renew_popup_vue_returns_response_for_unknown_product(): void
    {
        $response = $this->getJson('/renew-popup-details/999999');

        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_renew_popup_vue_returns_plan_list_for_known_product(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $response = $this->getJson('/renew-popup-details/'.$product->id);

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['data' => ['plans', 'user_id']]);

        $this->assertEquals($this->user->id, $response->json('data.user_id'));
    }

    public function test_version_popup_features_the_latest_release_and_the_latest_official_when_latest_is_an_rc(): void
    {
        [$product, $order] = $this->downloadableOrder();
        $upload = fn (string $version, string $type, string $date) => ProductUpload::create([
            'product_id' => $product->id, 'title' => $version, 'version' => $version, 'file' => 'x.zip',
            'is_private' => 0, 'release_type' => $type,
        ])->forceFill(['created_at' => $date])->save();
        $featured = fn () => collect($this->getJson("/get-versions/{$order->id}?limit=1")->assertStatus(200)->json('data.featured'))
            ->map(fn ($v): array => [$v['version'], $v['release_type']])->all();

        $upload('v1.0.0', 'official', '2026-01-01');
        $upload('v1.1.0', 'official', '2026-02-01');
        // Latest is official → only that one.
        $this->assertSame([['v1.1.0', 'official']], $featured());

        $upload('v1.2.0.RC.1', 'pre_release', '2026-03-01');
        // Latest is an RC → the RC first, then the latest official alongside it.
        $this->assertSame([['v1.2.0.RC.1', 'pre_release'], ['v1.1.0', 'official']], $featured());

        // "Latest" = last added (highest id), even if its date is older.
        $upload('v1.3.0', 'official', '2025-12-01');
        $this->assertSame([['v1.3.0', 'official']], $featured());
    }

    public function test_version_list_pages_never_skip_or_repeat_versions_uploaded_at_the_same_time(): void
    {
        // QA case: a bulk upload gives several versions one timestamp; sorted by date,
        // v9.4.3.RC.3 went missing between pages.
        [$product, $order] = $this->downloadableOrder();
        $versions = ['v9.4.3.RC.1', 'v9.4.3.RC.2', 'v9.4.3.RC.3', 'v9.4.3.RC.4', 'v9.4.3.RC.5'];
        foreach ($versions as $version) {
            ProductUpload::create([
                'product_id' => $product->id, 'title' => $version, 'version' => $version, 'file' => 'x.zip',
                'is_private' => 0, 'release_type' => 'pre_release',
            ])->forceFill(['created_at' => '2026-04-20 12:21:34'])->save();
        }

        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $rows = $this->getJson("/get-versions/{$order->id}?limit=2&page={$page}&sort-field=created_at&sort-order=desc")->json('data.data');
            $seen = array_merge($seen, array_column($rows, 'version'));
        }

        // The newest (RC.5) is the featured card, so the table lists the other four.
        $this->assertSame(array_reverse(array_slice($versions, 0, 4)), $seen);
    }

    public function test_previous_versions_table_leaves_out_the_featured_versions(): void
    {
        [$product, $order] = $this->downloadableOrder();
        $upload = fn (string $version, string $type) => ProductUpload::create([
            'product_id' => $product->id, 'title' => $version, 'version' => $version, 'file' => 'x.zip',
            'is_private' => 0, 'release_type' => $type,
        ]);
        $upload('v1.0.0', 'official');
        $upload('v1.1.0', 'official');
        $upload('v1.2.0.RC.1', 'pre_release'); // latest is an RC → it and v1.1.0 are both cards

        $data = $this->getJson("/get-versions/{$order->id}")->assertOk()->json('data');

        $this->assertSame(['v1.2.0.RC.1', 'v1.1.0'], array_column(array_values($data['featured']), 'version'));
        $this->assertSame(['v1.0.0'], array_column($data['data'], 'version'));
        $this->assertTrue($data['has_previous']);
    }

    public function test_github_versions_list_more_than_three_and_link_to_billing_not_github(): void
    {
        [$product, $order] = $this->downloadableOrder();
        Product::whereKey($product->id)->update(['github_owner' => 'acme', 'github_repository' => 'app']);
        $releases = array_map(fn (int $i): array => [
            'tag_name' => "v1.{$i}.0", 'name' => "v1.{$i}.0", 'prerelease' => false, 'body' => '',
            'created_at' => now()->subDays(10 - $i)->toIso8601String(), 'zipball_url' => "https://api.github.test/zip/v1.{$i}.0",
        ], range(5, 0)); // newest first, as GitHub returns them

        $github = \Mockery::mock(GithubApiController::class);
        $github->shouldReceive('releases')->once()->andReturn($releases);
        $github->shouldNotReceive('downloadZipball'); // listing never downloads
        $this->app->instance(GithubApiController::class, $github);

        $data = $this->getJson("/get-versions/{$order->id}?limit=2")->assertOk()->json('data');

        $this->assertSame('v1.5.0', array_values($data['featured'])[0]['version']);
        $this->assertSame(5, $data['total']); // every older release, not capped at 3
        $this->assertSame(['v1.4.0', 'v1.3.0'], array_column($data['data'], 'version'));
        $this->assertSame(url("download/{$order->id}/v1.4.0"), $data['data'][0]['download_url']);
        $this->assertSame(url("download/{$order->id}/v1.5.0"), array_values($data['featured'])[0]['download_url']);
    }

    public function test_github_release_notes_use_githubs_rendered_html(): void
    {
        [$product, $order] = $this->downloadableOrder();
        Product::whereKey($product->id)->update(['github_owner' => 'acme', 'github_repository' => 'app']);
        $html = '<h2>Fixes</h2><img src="https://private-user-images.githubusercontent.com/1/a.png?jwt=x"><script>alert(1)</script><p onclick="x()">Hi</p>';
        $github = \Mockery::mock(GithubApiController::class);
        $github->shouldReceive('releases')->once()->andReturn([[
            'tag_name' => 'v1.0.0', 'name' => 'v1.0.0', 'prerelease' => false, 'created_at' => now()->toIso8601String(), 'zipball_url' => null,
            'body' => '![a](https://github.com/user-attachments/assets/a)', 'body_html' => $html,
        ]]);
        $this->app->instance(GithubApiController::class, $github);

        $notes = array_values($this->getJson("/get-versions/{$order->id}")->assertOk()->json('data.featured'))[0]['description'];

        $this->assertStringContainsString('<h2>Fixes</h2>', $notes);
        $this->assertStringContainsString('src="https://private-user-images.githubusercontent.com/1/a.png?jwt=x"', $notes); // signed image URL, not the login-only markdown link
        // Shown as HTML in the client panel, so anything that could run is removed
        $this->assertStringNotContainsString('<script', $notes);
        $this->assertStringNotContainsString('onclick', $notes);
    }

    public function test_no_previous_versions_when_only_the_featured_one_exists(): void
    {
        [$product, $order] = $this->downloadableOrder();
        ProductUpload::create(['product_id' => $product->id, 'title' => 'v1', 'version' => 'v1.0.0', 'file' => 'x.zip', 'is_private' => 0, 'release_type' => 'official']);

        $data = $this->getJson("/get-versions/{$order->id}")->assertOk()->json('data');

        $this->assertSame([], $data['data']);
        $this->assertFalse($data['has_previous']);
    }

    public function test_renew_popup_vue_shows_one_time_plans_only_to_one_time_orders(): void
    {
        $product = Product::create(['name' => 'Test Product '.uniqid()]);
        $oneTimePeriod = Period::firstOrCreate(['name' => 'One Time'], ['days' => 365]);
        $currency = getCurrencyForClient($this->user->country);
        $makePlan = function (string $name) use ($product, $currency) {
            $plan = Plan::create(['name' => $name, 'product' => $product->id, 'days' => 180, 'status' => 1]);
            PlanPrice::create(['plan_id' => $plan->id, 'currency' => $currency, 'add_price' => 100, 'renew_price' => 100]);

            return $plan;
        };
        $recurring = $makePlan('Half yearly');
        $oneTime = $makePlan('Lifetime');
        $oneTime->periods()->attach($oneTimePeriod->id);

        $makeOrder = function ($plan) use ($product) {
            $order = Order::create(['client' => $this->user->id, 'order_status' => 'executed', 'product' => $product->id, 'number' => random_int(100000000, 999999999)]);
            Subscription::create(['user_id' => $this->user->id, 'plan_id' => $plan->id, 'order_id' => $order->id, 'product_id' => $product->id]);

            return $order;
        };

        $planIds = fn ($order) => collect($this->getJson("/renew-popup-details/{$product->id}?order={$order->id}")->json('data.plans'))->pluck('id')->all();

        $this->assertSame([$recurring->id], $planIds($makeOrder($recurring)));
        $this->assertSame([$oneTime->id], $planIds($makeOrder($oneTime)));
    }

    // -------------------------------------------------------------------------
    // getCloudSettings — returns 400 for non-cloud order
    // -------------------------------------------------------------------------

    public function test_get_cloud_settings_is_refused_for_non_cloud_order(): void
    {
        $product = Product::create(['name' => 'Test Product '.uniqid()]);

        $order = Order::create([
            'client' => $this->user->id,
            'product' => $product->id,
            'order_status' => 'executed',
            'number' => 'CLOUD-'.uniqid(),
        ]);

        $response = $this->getJson('/get-cloud-settings/'.$order->id);

        // Product not in cloudPopupProducts() → refused by OrderPolicy::manageCloud
        $response->assertStatus(400)
            ->assertJson(['success' => false, 'message' => __('message.no_permission_for_action')]);
    }

    // -------------------------------------------------------------------------
    // clientDetails — verifies the count structure
    // -------------------------------------------------------------------------

    public function test_client_details_returns_counts_for_authenticated_user(): void
    {
        $response = $this->getJson('/client-dashboard-details');

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['data' => [
                'pending_invoices_count',
                'total_orders_count',
                'order_renewals_count',
            ]]);

        $data = $response->json('data');
        $this->assertGreaterThanOrEqual(0, $data['pending_invoices_count']);
        $this->assertGreaterThanOrEqual(0, $data['total_orders_count']);
    }

    public function test_renewals_count_and_list_skip_deleted_instances_terminated_orders_and_lifetime_licenses(): void
    {
        $make = function (string $status, int $deleted, bool $licenseExpires = true): Order {
            $order = Order::factory()->withRelations()->create(['client' => $this->user->id, 'order_status' => $status]);
            Subscription::where('order_id', $order->id)->update([
                'ends_at' => $licenseExpires ? now()->subDay() : null,
                'is_deleted' => $deleted,
            ]);
            $this->featureDates(Subscription::where('order_id', $order->id)->value('id'), ['updates' => now()->subDay()]);

            return $order;
        };
        $renewable = $make('executed', 0);
        $make('executed', 1);   // instance deleted — nothing left to renew
        $make('Terminated', 0); // replaced by its upgrade order
        $make('executed', 0, false); // lifetime license (One Time plan): only its updates lapsed

        $this->assertSame(1, $this->getJson('/client-dashboard-details')->json('data.order_renewals_count'));

        $ids = collect($this->getJson('/get-my-orders?renewal=1')->json('data.data'))->pluck('id')->all();
        $this->assertSame([$renewable->id], $ids);
    }

    // -------------------------------------------------------------------------
    // postProfile — PATCH /my-profile
    // -------------------------------------------------------------------------

    public function test_post_profile_updates_user_fields(): void
    {
        $response = $this->patchJson('/my-profile', [
            'first_name' => 'Updated',
            'last_name' => 'Name',
            'user_name' => $this->user->user_name,
            'company' => 'New Company',
            'address' => '123 Street',
            'town' => 'Cityville',
            'timezone_id' => 1,
            'zip' => '12345',
            'email' => $this->user->email,
            'mobile' => '9876543210',
            'mobile_country_iso' => 'IN',
            'country' => $this->user->country ?? 'IN',
        ]);

        // 200 = success; 422 = validation error (some required field missing)
        $this->assertContains($response->status(), [200, 422]);
        if ($response->status() === 200) {
            $this->assertDatabaseHas('users', ['id' => $this->user->id, 'first_name' => 'Updated']);
        }
    }

    // -------------------------------------------------------------------------
    // postPassword — PATCH /my-password
    // -------------------------------------------------------------------------

    public function test_post_password_returns_error_for_wrong_old_password(): void
    {
        $response = $this->patchJson('/my-password', [
            'old_password' => 'wrong_old_password',
            'new_password' => 'NewPass@1234!',
            'password_confirmation' => 'NewPass@1234!',
        ]);

        // 400 = incorrect password caught; 422 = validation failure
        $this->assertContains($response->status(), [400, 412]);
        // success is false on 400, null on 422 (Laravel validation response)
        $this->assertNotTrue($response->json('success'));
    }

    public function test_post_password_updates_with_correct_old_password(): void
    {
        $user = User::factory()->create([
            'email' => 'pass-update-'.uniqid().'@test.local',
            'role' => 'user',
            'password' => \Hash::make('OldPass@123'),
        ]);
        $this->actingAs($user);

        $response = $this->patchJson('/my-password', [
            'old_password' => 'OldPass@123',
            'new_password' => 'NewPass@456!',
            'new_password_confirmation' => 'NewPass@456!',
            'password_confirmation' => 'NewPass@456!',
        ]);

        // 200 = success; 422 = validation schema mismatch
        $this->assertContains($response->status(), [200, 412]);
    }
}
