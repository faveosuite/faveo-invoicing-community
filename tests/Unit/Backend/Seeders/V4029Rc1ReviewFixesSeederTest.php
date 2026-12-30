<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Seeders;

use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use Database\Seeders\v4_0_2_9_RC_1\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\DBTestCase;

/**
 * Upgrade steps that move data. The steps that also drop tables or columns can't run here (MySQL ends
 * the test's transaction on DDL): they are checked by rehearsing the upgrade on a copy of production.
 */
class V4029Rc1ReviewFixesSeederTest extends DBTestCase
{
    public function test_every_subscription_gets_a_billing_period_when_there_are_more_than_one_batch(): void
    {
        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => 365]);
        $userId = \App\User::factory()->create()->id;
        $first = random_int(100_000_000, 900_000_000);
        DB::table('orders')->insert(array_map(fn (int $i): array => ['client' => $userId, 'product' => $product->id, 'order_status' => 'executed', 'number' => $first + $i], range(1, 1100)));
        $orders = DB::table('orders')->where('client', $userId)->pluck('id');
        $row = ['user_id' => $userId, 'product_id' => $product->id, 'plan_id' => $plan->id, 'ends_at' => '2027-03-31 10:00:00', 'current_period_end' => null, 'is_deleted' => 0];
        DB::table('subscriptions')->insert($orders->map(fn ($id): array => $row + ['order_id' => $id])->all());
        $deleted = DB::table('subscriptions')->insertGetId(['is_deleted' => 1, 'order_id' => $orders[0]] + $row);

        (new DatabaseSeeder)->backfillBillingColumns();

        $this->assertSame([$deleted], DB::table('subscriptions')->where('user_id', $userId)->whereNull('current_period_end')->pluck('id')->all());
    }

    public function test_an_unpaid_invoice_from_before_the_upgrade_keeps_its_extra_agents(): void
    {
        $agents = EntitlementService::agents();
        $plan = Plan::factory()->create(['product' => Product::factory()->create()->id, 'days' => 30]);
        DB::table('plan_entitlements')->updateOrInsert(['plan_id' => $plan->id, 'entitlement_id' => $agents->id], ['value' => json_encode(2)]);
        $line = function (string $status, int $count) use ($plan): InvoiceItem {
            $invoice = Invoice::factory()->create(['status' => $status, 'is_renewed' => 0]);

            return InvoiceItem::create(['invoice_id' => $invoice->id, 'product_name' => 'X', 'product_id' => $plan->product, 'plan_id' => $plan->id, 'agents' => $count, 'quantity' => 1, 'regular_price' => 1, 'subtotal' => 1]);
        };
        [$extra, $included, $paid] = [$line('pending', 5), $line('pending', 2), $line('success', 5)];

        (new DatabaseSeeder)->seedUnpaidInvoiceAgentExtras();
        (new DatabaseSeeder)->seedUnpaidInvoiceAgentExtras(); // safe to run again

        $extras = fn (InvoiceItem $i): array => json_decode((string) DB::table('invoice_items')->where('id', $i->id)->value('extras'), true) ?: [];
        $this->assertSame([[$agents->id => 3], [], []], [$extras($extra), $extras($included), $extras($paid)]);
    }

    public function test_free_trials_are_recognised_and_lose_their_renewal_period(): void
    {
        $product = Product::factory()->create();
        $plan = fn (string $name, int $days, float $price): Plan => tap(Plan::create(['name' => $name, 'product' => $product->id, 'days' => $days, 'status' => 1]),
            fn (Plan $p) => PlanPrice::create(['plan_id' => $p->id, 'currency' => 'USD', 'add_price' => $price, 'renew_price' => $price]));
        [$fortnight, $month, $paid, $freeMonth] = [$plan('Two weeks', 14, 0), $plan('Free trial 30 days', 30, 0), $plan('Free Trial then paid', 30, 10), $plan('Community', 30, 0)];
        $period = \App\Model\Payment\Period::create(['name' => 'P '.uniqid(), 'days' => 30]);
        $month->periods()->attach($period->id);
        $paid->periods()->attach($period->id);

        (new DatabaseSeeder)->seedTrialPlans();
        (new DatabaseSeeder)->moveCloudTrialSettings();

        $this->assertSame([true, true, false, false], array_map(fn (Plan $p): bool => (bool) $p->fresh()->is_trial, [$fortnight, $month, $paid, $freeMonth]));
        $this->assertSame([0, 1], [$month->periods()->count(), $paid->periods()->count()]);
    }

    /** A temporary table stands in for the old one: creating it doesn't end the test's transaction. */
    public function test_the_old_update_and_support_dates_become_grants_once(): void
    {
        $sub = Subscription::factory()->create();
        DB::table('grants')->where('subscription_id', $sub->id)->delete();
        DB::statement('CREATE TEMPORARY TABLE subscriptions (id INT, order_id INT, update_ends_at DATETIME NULL, support_ends_at DATETIME NULL)');
        try {
            DB::table('subscriptions')->insert(['id' => $sub->id, 'order_id' => $sub->order_id, 'update_ends_at' => '2027-04-05 10:00:00', 'support_ends_at' => null]);
            (new DatabaseSeeder)->seedSubscriptionDateGrants();
            (new DatabaseSeeder)->seedSubscriptionDateGrants();
        } finally {
            DB::statement('DROP TEMPORARY TABLE subscriptions');
        }

        $this->assertSame(['support' => null, 'updates' => '2027-04-05'],
            DB::table('grants')->where('subscription_id', $sub->id)->orderBy('code')->get()->mapWithKeys(fn ($g): array => [$g->code => $g->ends_at ? substr($g->ends_at, 0, 10) : null])->all());
        $this->assertSame(2, DB::table('grants')->where('subscription_id', $sub->id)->count());
    }
}
