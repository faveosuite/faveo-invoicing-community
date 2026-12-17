<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Seeders;

use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\DBTestCase;

/** Existing subscriptions get the billing engine's period columns from their current dates. */
class V4028Rc1BillingBackfillSeederTest extends DBTestCase
{
    use \Tests\Concerns\GrantsFeatureDates;
    private function subscription(int $planDays, ?string $endsAt, ?string $updateEndsAt = null, string $status = 'executed'): Subscription
    {
        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => $planDays]);
        $order = Order::factory()->create(['product' => $product->id, 'order_status' => $status, 'number' => random_int(10000000, 99999999)]);
        $sub = Subscription::factory()->create(['order_id' => $order->id, 'plan_id' => $plan->id, 'product_id' => $product->id]);
        DB::table('subscriptions')->where('id', $sub->id)->update(['ends_at' => $endsAt, 'current_period_end' => null, 'billing_anchor_day' => null]);
        $updateEndsAt !== null && $this->featureDates($sub, ['updates' => $updateEndsAt]); // the earlier seeder steps made it a grant

        return $sub;
    }

    public function test_backfill_sets_period_end_and_anchor_from_ends_at(): void
    {
        $sub = $this->subscription(365, '2027-03-31 10:00:00');

        (new DatabaseSeeder)->backfillBillingColumns();
        (new DatabaseSeeder)->backfillBillingColumns(); // safe to run again

        $row = DB::table('subscriptions')->find($sub->id);
        $this->assertSame('2027-03-31', $row->current_period_end);
        $this->assertSame(1, (int) $row->billing_anchor_day);
        $this->assertSame('manual', $row->collection);
        $this->assertSame('active', $row->billing_status);
    }

    public function test_falls_back_to_updates_date(): void
    {
        $sub = $this->subscription(365, null, '2027-05-14 00:00:00');

        (new DatabaseSeeder)->backfillBillingColumns();

        $row = DB::table('subscriptions')->find($sub->id);
        $this->assertSame('2027-05-14', $row->current_period_end);
        $this->assertSame(15, (int) $row->billing_anchor_day);
    }

    public function test_one_time_plans_and_terminated_orders_are_left_alone(): void
    {
        $oneTime = $this->subscription(0, '2027-03-31 10:00:00');
        $terminated = $this->subscription(365, '2027-03-31 10:00:00', status: 'Terminated');

        (new DatabaseSeeder)->backfillBillingColumns();

        $this->assertNull(DB::table('subscriptions')->where('id', $oneTime->id)->value('current_period_end'));
        $this->assertNull(DB::table('subscriptions')->where('id', $terminated->id)->value('current_period_end'));
    }

    public function test_a_perpetual_plan_with_a_365_day_updates_window_gets_no_billing_period(): void
    {
        $sub = $this->subscription(365, '2027-03-31 10:00:00');
        $once = \App\Model\Payment\Period::create(['name' => 'One Time', 'days' => 365]);
        Plan::find($sub->plan_id)?->periods()->attach($once->id);

        (new DatabaseSeeder)->classifyPeriods();
        (new DatabaseSeeder)->backfillBillingColumns();

        $this->assertSame(\App\Model\Payment\Period::ONE_TIME, $once->fresh()?->kind);
        $this->assertNull(DB::table('subscriptions')->where('id', $sub->id)->value('current_period_end'));
    }

    public function test_periods_are_classified_once_from_their_old_names_and_days(): void
    {
        $make = fn (string $name, int $days) => \App\Model\Payment\Period::create(['name' => $name.' '.uniqid(), 'days' => $days]);
        $year = $make('1 Year', 366);
        $quarter = $make('3 Months', 90);
        $long = $make('4 Years', 1460);
        $trial = $make('14 days', 14);

        (new DatabaseSeeder)->classifyPeriods();

        $this->assertSame([['recurring', 12], ['recurring', 3], ['recurring', 48], ['trial', null]],
            array_map(fn ($p) => [$p->fresh()->kind, $p->fresh()->interval_months], [$year, $quarter, $long, $trial]));
    }

    public function test_long_expired_subscription_is_marked_expired(): void
    {
        $sub = $this->subscription(30, now()->subDays(60)->toDateTimeString());

        (new DatabaseSeeder)->backfillBillingColumns();

        $this->assertSame('expired', DB::table('subscriptions')->where('id', $sub->id)->value('billing_status'));
    }

    public function test_the_retired_auto_renewal_reminder_task_is_removed(): void
    {
        \App\Model\Mailjob\Condition::firstOrCreate(['job' => 'subsExpirymail'], ['command' => 'renewal:notification', 'value' => 'daily', 'active' => true, 'days' => [7]]);

        (new DatabaseSeeder)->removeOldAutoRenewalReminderTask();

        $this->assertFalse(\App\Model\Mailjob\Condition::where('job', 'subsExpirymail')->exists());
        $this->assertTrue(\App\Model\Mailjob\Condition::where('job', 'expiryMail')->exists()); // the other reminders stay
    }
}
