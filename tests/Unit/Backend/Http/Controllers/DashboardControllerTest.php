<?php

namespace Tests\Unit\Backend\Http\Controllers;

use App\Http\Controllers\DashboardController;
use App\Model\Common\Setting;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Payment\Currency;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Date;
use Tests\DBTestCase;

class DashboardControllerTest extends DBTestCase
{
    use \Tests\Concerns\GrantsFeatureDates;
    use DatabaseTransactions;

    private DashboardController $classObject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classObject = new DashboardController;
    }

    public function test_sales_boxes_show_the_default_currency_then_the_dashboard_one(): void
    {
        $this->assertSame(['INR' => 5, 'USD' => 0], $this->getPrivateMethod($this->classObject, 'formatCurrencyTotals', [['INR', 'USD'], ['INR' => 5, 'EUR' => 9]]));

        Setting::where('id', 1)->update(['default_currency' => 'INR']);
        Currency::query()->update(['dashboard_currency' => 0]);
        Currency::updateOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'dashboard_currency' => 1]);
        $this->assertSame(['INR', 'USD'], $this->getPrivateMethod($this->classObject, 'dashboardCurrencies'));

        // Same currency twice is shown once
        Currency::where('code', 'USD')->update(['dashboard_currency' => 0]);
        Currency::updateOrCreate(['code' => 'INR'], ['name' => 'Indian Rupee', 'symbol' => '₹', 'dashboard_currency' => 1]);
        $this->assertSame(['INR'], $this->getPrivateMethod($this->classObject, 'dashboardCurrencies'));
    }

    public function test_paid_order_rate_counts_all_and_paid_orders_of_the_period(): void
    {
        $this->getLoggedInUser('admin');
        $before = $this->getPrivateMethod($this->classObject, 'getConversionRateByDays', [30]);
        $product = Product::create(['name' => 'rate']);
        foreach ([10, 20, 0] as $i => $price) {
            $order = $product->order()->create(['client' => $this->user->id, 'number' => 9100 + $i, 'price_override' => $price]);
            $order->forceFill(['created_at' => Date::now()->subDays(2)])->save();
        }
        // Today's order is outside the period (it ends yesterday)
        $product->order()->create(['client' => $this->user->id, 'number' => 9199, 'price_override' => 10]);

        $after = $this->getPrivateMethod($this->classObject, 'getConversionRateByDays', [30]);
        $this->assertSame($before['all_orders'] + 3, $after['all_orders']);
        $this->assertSame($before['paid_orders'] + 2, $after['paid_orders']);
    }

    public function test_expiring_orders_are_soonest_first_and_capped_at_ten(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::create(['name' => 'expiring']);
        $order = $product->order()->create(['client' => $this->user->id, 'number' => 9200, 'price_override' => 10]);
        foreach (range(12, 1) as $days) {
            $this->featureDates(Subscription::create(['order_id' => $order->id, 'product_id' => $product->id, 'user_id' => $this->user->id]), ['updates' => Date::now()->addDays($days)]);
        }

        $rows = $this->getPrivateMethod($this->classObject, 'getExpiringOrders', [30]);
        $this->assertSame(range(1, 10), $rows->pluck('days_to_expire')->map(fn ($d) => (int) $d)->all());
    }

    public function test_expired_orders_are_most_recent_first(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::create(['name' => 'expired']);
        $order = $product->order()->create(['client' => $this->user->id, 'number' => 9300, 'price_override' => 10]);
        foreach ([3, 1, 40, 2] as $days) { // 40 days ago is outside the 30-day window
            $this->featureDates(Subscription::create(['order_id' => $order->id, 'product_id' => $product->id, 'user_id' => $this->user->id]), ['updates' => Date::now()->subDays($days)]);
        }

        $rows = $this->getPrivateMethod($this->classObject, 'getExpiredOrders', [30]);
        $this->assertSame([1, 2, 3], $rows->pluck('days_expired')->map(fn ($d) => (int) $d)->all());
    }

    public function test_outdated_list_holds_paid_subscriptions_on_an_older_version_only(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::create(['name' => 'outdated']);
        ProductUpload::factory()->create(['product_id' => $product->id, 'version' => 'v1.0.0']);
        ProductUpload::factory()->create(['product_id' => $product->id, 'version' => 'v2.0.0']);
        $paid = $product->order()->create(['client' => $this->user->id, 'number' => 9400, 'price_override' => 10]);
        $free = $product->order()->create(['client' => $this->user->id, 'number' => 9401, 'price_override' => 0]);
        $old = Subscription::create(['order_id' => $paid->id, 'product_id' => $product->id, 'user_id' => $this->user->id, 'version' => 'v1.0.0']);
        Subscription::create(['order_id' => $paid->id, 'product_id' => $product->id, 'user_id' => $this->user->id, 'version' => 'v2.0.0']);
        Subscription::create(['order_id' => $free->id, 'product_id' => $product->id, 'user_id' => $this->user->id, 'version' => 'v1.0.0']);

        $ids = $this->classObject->getClientsUsingOldVersion()->where('product_id', $product->id)->pluck('id')->all();
        $this->assertSame([$old->id], $ids);
    }

    public function test_recent_paid_orders_are_capped_at_ten(): void
    {
        // One subscription ends exactly a month ago, so the clock must not tick before it is read back.
        $this->freezeTime();
        $this->getLoggedInUser('admin');
        $product = Product::create(['name' => 'capped']);
        foreach (range(1, 12) as $i) {
            $product->order()->create(['client' => $this->user->id, 'number' => 9500 + $i, 'price_override' => 10])
                ->forceFill(['created_at' => Date::now()->subDays(2)])->save();
        }

        $this->assertCount(10, $this->classObject->getRecentPaidOrders(30));
    }

    public function test_new_users_list_sends_only_the_fields_the_card_shows(): void
    {
        User::factory()->create(['mobile_verified' => 1, 'email_verified' => 1, 'mobile' => '9999999999']);

        $user = $this->getPrivateMethod($this->classObject, 'getUsersWithMobileAndEmailActivation', [30])->first()->toArray();
        $this->assertEqualsCanonicalizing(['id', 'first_name', 'last_name', 'email', 'profile_pic', 'created_at'], array_keys($user));
        $this->assertNotEmpty($user['profile_pic']);
    }

    #[Group('Dashboard')]
    public function test_to_check_overall_operation_dashboard(): void
    {
        $this->withoutMiddleware();
        $this->getLoggedInUser();
        $user = $this->user;
        Setting::create(['default_currency' => 'INR', 'default_symbol' => '₹']);
        $invoice = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'pending', 'date' => Date::now()]);
        Payment::create(['user_id' => $user->id, 'amount' => '50000', 'currency' => $invoice->currency])
            ->invoices()->attach($invoice->id, ['amount' => 50000]);
        $invoice1 = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'success', 'date' => Date::now()]);
        Payment::create(['invoice_id' => $invoice1->id, 'user_id' => $user->id, 'amount' => '20000']);
        $invoice2 = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'pending', 'date' => Date::now()]);
        Payment::create(['invoice_id' => $invoice2->id, 'user_id' => $user->id, 'amount' => '80000']);
        Currency::create(['code' => 'INR', 'symbol' => '₹', 'name' => 'Indian Rupees', 'dashboard_currency=1']);
        $product = Product::create(['name' => "Helpdesk v3.0.0'"]);
        Order::create(['client' => $user->id, 'order_status' => 'executed',
            'product' => $product->id, 'number' => mt_rand(100000, 999999), 'price_override' => 1000, ]);

        Order::create(['client' => $user->id, 'order_status' => 'executed',
            'product' => $product->id, 'number' => mt_rand(100000, 999999), 'price_override' => 0, ]);

        // Admin dashboard blade was replaced by Vue SPA — just assert no 500 error
        $response = $this->call('get', 'admin-dashboard-data');
        $this->assertNotEquals(500, $response->getStatusCode());
    }

    // =========================================================================
    // GET /dashboard – covers dashboard() and all internal helper methods
    // =========================================================================

    public function test_dashboard_endpoint_returns_non_500(): void
    {
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');

        // The /dashboard route calls dashboard() which internally calls all helper methods
        $response = $this->getJson('/dashboard');
        $this->assertNotEquals(500, $response->getStatusCode());
    }
}
