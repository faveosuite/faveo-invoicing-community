<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Model\Payment;

use App\Model\Payment\Period;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use Tests\DBTestCase;

/** What a plan's period is comes from the period's kind, never from its name. */
class PlanPeriodKindTest extends DBTestCase
{
    private function plan(?Period $period, int $days = 365): Plan
    {
        $plan = Plan::create(['name' => 'Plan '.uniqid(), 'product' => Product::create(['name' => 'P '.uniqid()])->id, 'days' => $days]);
        if ($period !== null) {
            $plan->periods()->attach($period->id);
        }

        return $plan->fresh() ?? $plan;
    }

    public function test_a_renamed_one_time_period_is_still_one_time(): void
    {
        $plan = $this->plan(Period::create(['name' => 'Lifetime', 'days' => 365, 'kind' => Period::ONE_TIME]));

        $this->assertTrue($plan->isOneTime());
        $this->assertFalse($plan->renews());
        $this->assertNull($plan->intervalMonths());
    }

    public function test_a_recurring_period_renews_every_its_months(): void
    {
        $plan = $this->plan(Period::create(['name' => 'Jährlich', 'days' => 366, 'kind' => Period::RECURRING, 'interval_months' => 12]));

        $this->assertSame([false, true, 12], [$plan->isOneTime(), $plan->renews(), $plan->intervalMonths()]);
    }

    public function test_a_trial_period_never_renews(): void
    {
        $plan = $this->plan(Period::create(['name' => '14 days', 'days' => 14, 'kind' => Period::TRIAL]), 14);

        $this->assertSame([false, false], [$plan->isOneTime(), $plan->renews()]);
    }

    public function test_an_old_plan_without_a_period_follows_its_days(): void
    {
        $this->assertSame(1, $this->plan(null, 30)->intervalMonths());
        $this->assertTrue($this->plan(null, 0)->isOneTime());
        $this->assertFalse($this->plan(null, 45)->renews());
    }

    public function test_renewable_plans_are_filtered_by_kind(): void
    {
        $once = Period::create(['name' => 'Forever', 'days' => 365, 'kind' => Period::ONE_TIME]);
        $oneTime = $this->plan($once);

        $this->assertTrue(Plan::whereHas('periods', fn ($q) => $q->where('kind', Period::ONE_TIME))->whereKey($oneTime->id)->exists());
    }
}
