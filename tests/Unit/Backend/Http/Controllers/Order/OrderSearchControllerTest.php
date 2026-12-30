<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Order;

use App\Billing\Payments\PaymentMethod;
use App\Http\Controllers\Order\OrderSearchController;
use App\Http\Middleware\Install;
use App\License\Models\Installation;
use App\License\Models\License;
use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\CloudProducts;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tests\DBTestCase;

class OrderSearchControllerTest extends DBTestCase
{
    private OrderSearchController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Install::class);
        $this->controller = new OrderSearchController;
    }

    // =========================================================================
    // GET /orders?search=... (HTTP, admin only)
    // =========================================================================

    public function test_search_returns_200_for_admin(): void
    {
        $this->getLoggedInUser('admin');

        $this->getJson('/orders?search=test')->assertStatus(200);
    }

    public function test_search_with_empty_string_returns_200(): void
    {
        $this->getLoggedInUser('admin');

        $this->getJson('/orders?search=')->assertStatus(200);
    }

    public function test_search_result_has_paginated_success_shape(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/orders?search=anything');

        $response->assertStatus(200);

        $json = $response->json();
        $this->assertTrue($json['success']);
        $this->assertArrayHasKey('data', $json);
        $this->assertArrayHasKey('data', $json['data']); // paginated items
    }

    public function test_xss_in_search_not_reflected_raw(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/orders?search=<script>alert(1)</script>');

        $response->assertStatus(200);
        $this->assertStringNotContainsString('<script>', (string) $response->getContent());
    }

    // =========================================================================
    // Internal: advanceOrderSearch() and applyOrdersSearch()
    // =========================================================================

    public function test_advance_order_search_returns_builder(): void
    {
        $this->getLoggedInUser('admin');

        $builder = $this->controller->advanceOrderSearch(new Request);

        $this->assertInstanceOf(Builder::class, $builder);
    }

    public function test_apply_orders_search_with_null_returns_same_builder(): void
    {
        $this->getLoggedInUser('admin');

        $base = $this->controller->advanceOrderSearch(new Request);
        $filtered = $this->controller->applyOrdersSearch($base, search: null);

        $this->assertInstanceOf(Builder::class, $filtered);
    }

    public function test_apply_orders_search_with_status_string_does_not_crash(): void
    {
        $this->getLoggedInUser('admin');

        $base = $this->controller->advanceOrderSearch(new Request);
        $filtered = $this->controller->applyOrdersSearch($base, 'executed');

        $this->assertInstanceOf(Builder::class, $filtered);
    }

    public function test_apply_orders_search_with_status_narrows_results(): void
    {
        $this->getLoggedInUser('admin');

        $base = $this->controller->advanceOrderSearch(new Request);
        $all = $base->count();
        $filtered = $this->controller->applyOrdersSearch(
            $this->controller->advanceOrderSearch(new Request),
            'status_that_does_not_exist_xyz'
        );

        // Filtering on a nonexistent status must return ≤ total (never more)
        $this->assertLessThanOrEqual($all, $filtered->count());
    }

    // =========================================================================
    // advanceOrderSearch — with specific filters exercises private methods
    // =========================================================================

    public function test_advance_order_search_with_order_no_filter(): void
    {
        $this->getLoggedInUser('admin');
        $request = new Request;
        $request->merge(['order_no' => 'NONEXISTENT-ORDER-XYZ']);

        $result = $this->controller->advanceOrderSearch($request);
        $this->assertEquals(0, $result->count());
    }

    public function test_advance_order_search_with_client_filter(): void
    {
        $this->getLoggedInUser('admin');
        $request = new Request;
        $request->merge(['client' => 999999]);

        $result = $this->controller->advanceOrderSearch($request);
        $this->assertEquals(0, $result->count());
    }

    public function test_advance_order_search_with_date_range(): void
    {
        $this->getLoggedInUser('admin');
        $request = new Request;
        $request->merge([
            'from_date' => '2020-01-01',
            'to_date' => '2020-12-31',
        ]);
        $result = $this->controller->advanceOrderSearch($request);
        $this->assertInstanceOf(Builder::class, $result);
    }

    public function test_advance_order_search_with_domain_filter(): void
    {
        $this->getLoggedInUser('admin');
        $request = new Request;
        $request->merge(['domain' => 'nonexistent-domain-xyz.test']);

        $result = $this->controller->advanceOrderSearch($request);
        $this->assertInstanceOf(Builder::class, $result);
    }

    public function test_ends_between_filter_reads_the_term_end(): void
    {
        $this->getLoggedInUser('admin');
        [$soon, $later, $lifetime] = Order::factory()->count(3)->create(['order_status' => 'executed'])->all();
        Subscription::factory()->create(['order_id' => $soon->id, 'ends_at' => now()->addDays(5)]);
        Subscription::factory()->create(['order_id' => $later->id, 'ends_at' => now()->addDays(90)]);
        Subscription::factory()->create(['order_id' => $lifetime->id, 'ends_at' => null]);

        $ids = $this->ids([$soon, $later, $lifetime], ['ends_from' => now()->toDateString(), 'ends_till' => now()->addDays(30)->toDateString()]);

        $this->assertSame([$soon->id], $ids);
    }

    public function test_advance_order_search_with_product_id_filter(): void
    {
        $this->getLoggedInUser('admin');
        $request = new Request;
        $request->merge(['product_id' => 999999]);

        $result = $this->controller->advanceOrderSearch($request);
        $this->assertEquals(0, $result->count());
    }

    public function test_plan_filter_keeps_only_orders_on_that_plan(): void
    {
        $this->getLoggedInUser('admin');
        $onPlan = Order::factory()->create();
        $other = Order::factory()->create();
        $plan = Subscription::factory()->create(['order_id' => $onPlan->id])->plan_id;
        Subscription::factory()->create(['order_id' => $other->id, 'plan_id' => $plan + 100000]);

        $ids = $this->controller->advanceOrderSearch(new Request(['plan_id' => $plan]))
            ->whereIn('orders.id', [$onPlan->id, $other->id])->pluck('orders.id')->all();

        $this->assertSame([$onPlan->id], $ids);
    }

    public function test_renewal_filter_matches_each_subscriptions_renewal_mode(): void
    {
        $this->getLoggedInUser('admin');
        Setting::where('id', 1)->update(['autorenewal_status' => 1]);
        StatusSetting::where('id', 1)->update(['stripe_auto_renewal' => 1, 'razorpay_auto_renewal' => 0]);
        [$auto, $paused, $manual, $noMethod] = $orders = Order::factory()->count(4)->create(['order_status' => 'executed'])->all();
        $this->subscription($auto, ['collection' => 'auto', 'billing_status' => 'active'], 'stripe');
        $this->subscription($paused, ['collection' => 'auto', 'billing_status' => 'active'], 'razorpay'); // its gateway's switch is off
        $this->subscription($manual, ['collection' => 'manual', 'billing_status' => 'active']);
        $this->subscription($noMethod, ['collection' => 'auto', 'billing_status' => 'active']); // falls back to the main switch

        $this->assertSame([$auto->id, $noMethod->id], $this->ids($orders, ['auto_renewal' => 'auto']));
        $this->assertSame([$paused->id], $this->ids($orders, ['auto_renewal' => 'paused']));
        $this->assertSame([$manual->id], $this->ids($orders, ['auto_renewal' => 'manual']));
        $this->assertSame([$paused->id], $this->ids($orders, ['auto_renewal_gateway' => 'razorpay']));
        $this->assertCount(4, $this->ids($orders, ['auto_renewal' => 'bogus', 'auto_renewal_gateway' => 'paypal'])); // unknown values filter nothing
        // The list shows the same: each filter and its row agree.
        foreach (['auto' => [$auto, $noMethod], 'paused' => [$paused], 'manual' => [$manual]] as $mode => $matching) {
            foreach ($matching as $order) {
                $this->assertSame($mode, $order->fresh()->subscription->renewalMode());
            }
        }

        // With the main switch off, every auto-renewal is paused.
        Setting::where('id', 1)->update(['autorenewal_status' => 0]);
        $this->assertSame([], $this->ids($orders, ['auto_renewal' => 'auto']));
        $this->assertSame([$auto->id, $paused->id, $noMethod->id], $this->ids($orders, ['auto_renewal' => 'paused']));
        $this->assertSame('paused', $auto->fresh()->subscription->renewalMode());
    }

    public function test_state_filter_matches_each_orders_list_state(): void
    {
        $this->getLoggedInUser('admin');
        $orders = Order::factory()->count(7)->create(['order_status' => 'executed'])->all();
        [$lifetime, $running, $ended, $pastDue, $suspended, $cancelled, $terminated] = $orders;
        $this->subscription($lifetime, ['ends_at' => null]);
        $this->subscription($running, ['ends_at' => now()->addMonth(), 'billing_status' => 'active']);
        $this->subscription($ended, ['ends_at' => now()->subDay(), 'billing_status' => 'active']); // never marked expired, but its term is over
        $this->subscription($pastDue, ['ends_at' => now()->subDay(), 'billing_status' => 'past_due']); // still in grace: not "expired"
        $this->subscription($suspended, ['billing_status' => 'suspended']);
        $this->subscription($cancelled, ['billing_status' => 'cancelled']);
        $terminated->update(['order_status' => 'Terminated']);
        $this->subscription($terminated, ['billing_status' => 'past_due']); // terminated wins

        $expected = [
            'active' => [$lifetime, $running], 'expired' => [$ended], 'past_due' => [$pastDue], 'suspended' => [$suspended],
            'cancelled' => [$cancelled], 'terminated' => [$terminated],
        ];
        foreach ($expected as $state => $matching) {
            $this->assertSame(array_map(fn (Order $o): int => $o->id, $matching), $this->ids($orders, ['state' => $state]), $state);
        }
        foreach (Order::LIST_STATES as $state) {
            foreach ($expected[$state] as $order) {
                $this->assertSame($state, $order->fresh()->listState(), "order {$order->id}");
            }
        }
    }

    public function test_kind_filter_matches_each_orders_kind(): void
    {
        $this->getLoggedInUser('admin');
        $selfHosted = Order::factory()->create(['product' => Product::factory()->create(['issues_license' => 1])->id]);
        $cloudProduct = Product::factory()->create(['issues_license' => 1]);
        CloudProducts::create(['cloud_product' => $cloudProduct->id, 'cloud_product_key' => 'k'.uniqid()]);
        $cloud = Order::factory()->create(['product' => $cloudProduct->id]);
        $service = Order::factory()->create(['product' => Product::factory()->create(['issues_license' => 0])->id]);
        $orders = [$selfHosted, $cloud, $service];

        foreach (['self_hosted' => $selfHosted, 'cloud' => $cloud, 'service' => $service] as $kind => $order) {
            $this->assertSame([$order->id], $this->ids($orders, ['kind' => $kind]));
            $this->assertSame($kind, $order->fresh()->kind());
        }
    }

    public function test_cancelling_and_trial_filters(): void
    {
        $this->getLoggedInUser('admin');
        [$cancelling, $trial, $plain] = $orders = Order::factory()->count(3)->create(['order_status' => 'executed'])->all();
        $this->subscription($cancelling, ['billing_status' => 'active', 'cancel_at' => now()->addMonth()]);
        $this->subscription($trial, ['plan_id' => Plan::factory()->create(['is_trial' => 1])->id]);
        $this->subscription($plain, ['ends_at' => now()->addYear()]);

        $this->assertSame([$cancelling->id], $this->ids($orders, ['cancelling' => 1]));
        $this->assertSame([$trial->id], $this->ids($orders, ['trial' => 1]));
    }

    public function test_all_installs_used_filter_matches_the_installs_column(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create(['issues_license' => 1]);
        [$full, $room, $noLimit] = $orders = Order::factory()->count(3)->create(['product' => $product->id])->all();
        foreach ([[$full, 1, 1], [$room, 2, 1], [$noLimit, 0, 3]] as [$order, $limit, $installs]) {
            $code = 'AU'.strtoupper(uniqid());
            License::create(['product_id' => $product->id, 'license_code' => $code, 'license_order_number' => $order->number, 'license_limit' => $limit]);
            for ($i = 0; $i < $installs; $i++) {
                Installation::create(['product_id' => $product->id, 'license_code' => $code, 'installation_domain' => "d{$i}.test"]);
            }
        }

        $this->assertSame([$full->id], $this->ids($orders, ['act_ins' => 'all_used']));
        $rows = collect($this->getJson('/orders?product_id='.$product->id)->assertOk()->json('data.data'))->keyBy('id');
        $this->assertSame(['used' => 1, 'limit' => 1], $rows[$full->id]['installs']);
        $this->assertSame(['used' => 1, 'limit' => 2], $rows[$room->id]['installs']);
        $this->assertSame(['used' => 3, 'limit' => 0], $rows[$noLimit->id]['installs']); // 0 = no limit
    }

    public function test_search_finds_an_order_by_its_license_key(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->create();
        License::create(['product_id' => $order->product, 'license_code' => 'LKSEARCH'.strtoupper(uniqid()), 'license_order_number' => $order->number]);

        $numbers = $this->controller->applyOrdersSearch(Order::query(), 'LKSEARCH')->pluck('number')->all();

        $this->assertContainsEquals($order->number, $numbers);
    }

    /**
     * The given orders that the filters keep, by id.
     *
     * @param  list<Order>  $orders
     * @param  array<string, mixed>  $filters
     * @return list<int>
     */
    private function ids(array $orders, array $filters): array
    {
        return $this->controller->advanceOrderSearch(new Request($filters))
            ->whereIn('orders.id', array_map(fn (Order $o): int => $o->id, $orders))
            ->orderBy('orders.id')->pluck('orders.id')->all();
    }

    /** @param  array<string, mixed>  $fields */
    private function subscription(Order $order, array $fields, ?string $gateway = null): Subscription
    {
        $subscription = Subscription::factory()->create(['order_id' => $order->id, 'user_id' => $order->client, 'product_id' => $order->product]);
        if ($gateway !== null) {
            $fields['payment_method_id'] = PaymentMethod::create(['user_id' => $order->client, 'gateway' => $gateway, 'type' => 'card',
                'gateway_customer_ref' => 'c', 'gateway_method_ref' => 'pm_'.uniqid(), 'status' => 'active'])->id;
        }
        $subscription->forceFill($fields)->save();

        return $subscription;
    }

    public function test_an_install_without_a_version_still_shows_in_the_order_list(): void
    {
        $this->getLoggedInUser('admin');
        $order = Order::factory()->create();
        $code = 'NV'.uniqid();
        License::create(['product_id' => $order->product, 'license_code' => $code, 'license_order_number' => $order->number]);
        Installation::create(['product_id' => $order->product, 'license_code' => $code, 'installation_domain' => 'cloud.test', 'installation_status' => 1, 'last_check_in' => now()]);

        $row = collect($this->getJson('/orders?order_no='.$order->number)->assertOk()->json('data.data'))->firstWhere('id', $order->id);

        // The "Active installation" filter counts it, so the list must show it too.
        $this->assertSame([['version' => '—', 'active' => true]], $row['versions']);
    }

    public function test_installation_and_version_filters_split_orders_without_a_product(): void
    {
        $this->getLoggedInUser('admin');
        $count = fn (array $filters): int => $this->controller->advanceOrderSearch(new Request($filters))->count();

        // Installed / not installed partition every order (both read the installation records).
        $this->assertSame($count([]), $count(['act_ins' => 'installed']) + $count(['act_ins' => 'not_installed']));

        // Used to throw "Illegal operator and value combination" when no product was picked.
        $this->assertGreaterThanOrEqual(0, $count(['version' => 'Outdated']));
        $this->assertGreaterThanOrEqual(0, $count(['version' => 'Latest']));
    }

    public function test_activity_and_version_filters_read_what_is_installed_now(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create(['issues_license' => 1]);
        $orders = Order::factory()->count(4)->create(['product' => $product->id])->all();
        $seen = [now(), now()->subDays(30), now(), null];
        foreach ($orders as $i => $order) {
            $code = 'AC'.strtoupper(uniqid());
            License::create(['product_id' => $product->id, 'license_code' => $code, 'license_order_number' => $order->number, 'license_limit' => 1]);
            // The last order was only ever installed: its history alone doesn't count
            \App\License\Models\InstallationLog::create(['license_code' => $code, 'installation_domain' => 'x.test', 'version_number' => 'v1', 'installation_last_active_date' => now()]);
            if ($i < 3) {
                Installation::create(['product_id' => $product->id, 'license_code' => $code, 'installation_domain' => 'a.acme.com',
                    'installation_status' => $i === 2 ? 0 : 1, 'last_check_in' => $seen[$i], 'version' => 'v2']);
            }
        }
        [$active, $quiet, $blocked, $gone] = array_map(fn (Order $o): int => $o->id, $orders);

        $this->assertSame([$active], $this->ids($orders, ['act_ins' => 'paid_ins']));
        $this->assertSame([$quiet, $blocked], $this->ids($orders, ['act_ins' => 'paid_inactive_ins']));
        $this->assertSame([$gone], $this->ids($orders, ['act_ins' => 'not_installed']));
        $this->assertSame([$active, $quiet, $blocked], $this->ids($orders, ['version' => 'v2']));
        $this->assertSame([], $this->ids($orders, ['version' => 'v1']));
    }
}
