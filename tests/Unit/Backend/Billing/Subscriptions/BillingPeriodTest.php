<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Subscriptions;

use App\Billing\Subscriptions\BillingPeriod;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BillingPeriodTest extends TestCase
{
    /** @return array<string, array{string, int, int, string, string}> current end, months, anchor day → start, end */
    public static function periods(): array
    {
        return [
            'anchor 31 into February' => ['2026-01-30', 1, 31, '2026-01-31', '2026-02-27'],
            'anchor 31 back to a 31-day month' => ['2026-02-27', 1, 31, '2026-02-28', '2026-03-30'],
            'year boundary, anchor 1' => ['2027-12-31', 1, 1, '2028-01-01', '2028-01-31'],
            'leap day start, yearly' => ['2024-02-28', 12, 29, '2024-02-29', '2025-02-27'],
            '36 months from a non-leap February' => ['2025-02-27', 36, 29, '2025-02-28', '2028-02-28'],
            'quarter, anchor 1' => ['2026-12-31', 3, 1, '2027-01-01', '2027-03-31'],
        ];
    }

    #[DataProvider('periods')]
    public function test_next_period_follows_the_anchor_day(string $currentEnd, int $months, int $anchor, string $start, string $end): void
    {
        $next = BillingPeriod::next(CarbonImmutable::parse($currentEnd), $months, $anchor);

        $this->assertSame($start, $next['start']->toDateString());
        $this->assertSame($end, $next['end']->toDateString());
    }

    public function test_three_monthly_renewals_from_jan_31_do_not_drift(): void
    {
        $end = CarbonImmutable::parse('2026-01-30');
        $starts = [];
        for ($i = 0; $i < 3; $i++) {
            $next = BillingPeriod::next($end, 1, 31);
            $starts[] = $next['start']->toDateString();
            $end = $next['end'];
        }

        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], $starts);
    }

    public function test_interval_months_from_plan_days(): void
    {
        $this->assertSame(1, BillingPeriod::intervalMonths(30));
        $this->assertSame(12, BillingPeriod::intervalMonths(365));
        $this->assertSame(36, BillingPeriod::intervalMonths(1095));
        $this->assertNull(BillingPeriod::intervalMonths(0));
        $this->assertNull(BillingPeriod::intervalMonths(45));
    }

    public function test_first_period_columns_for_a_new_renewing_subscription(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-31 15:00:00'));

        $this->assertSame([
            'current_period_start' => '2027-01-31',
            'current_period_end' => '2028-01-31',
            'billing_anchor_day' => 1,
            'billing_status' => 'active',
            'collection' => 'manual',
        ], BillingPeriod::firstPeriodColumns('2028-01-31 15:00:00', 12));
    }

    public function test_no_first_period_for_one_time_or_endless_plans(): void
    {
        $this->assertSame([], BillingPeriod::firstPeriodColumns(null, 12));
        $this->assertSame([], BillingPeriod::firstPeriodColumns('2028-01-31', null));
    }
}
