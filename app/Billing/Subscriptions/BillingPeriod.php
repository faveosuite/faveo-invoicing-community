<?php

declare(strict_types=1);

namespace App\Billing\Subscriptions;

use Carbon\CarbonImmutable;

/**
 * Billing period date math. Every period starts on the anchor day of a month (clamped to the
 * month's length), so a subscription started on the 31st renews on Jan 31, Feb 28, Mar 31 … and
 * never drifts the way chaining "+1 month" does.
 */
final class BillingPeriod
{
    /** @return array{start: CarbonImmutable, end: CarbonImmutable} */
    public static function next(CarbonImmutable $currentEnd, int $months, int $anchorDay): array
    {
        $start = $currentEnd->startOfDay()->addDay();
        // A period that does not start on its anchor (dates moved by hand) re-anchors on the day it starts,
        // so the period is always a whole interval long.
        if ($start->day !== min(max(1, $anchorDay), $start->daysInMonth)) {
            $anchorDay = $start->day;
        }
        $nextStart = self::onAnchor($start->startOfMonth()->addMonthsNoOverflow($months), $anchorDay);

        return ['start' => $start, 'end' => $nextStart->subDay()];
    }

    /** Months in a plan's billing interval, or null when the plan does not renew on a calendar interval. */
    public static function intervalMonths(int $planDays): ?int
    {
        return match (true) {
            $planDays >= 28 && $planDays <= 31 => 1,
            $planDays >= 89 && $planDays <= 92 => 3,
            $planDays >= 180 && $planDays <= 184 => 6,
            $planDays >= 365 && $planDays <= 366 => 12,
            $planDays >= 730 && $planDays <= 732 => 24,
            $planDays >= 1095 && $planDays <= 1097 => 36,
            default => null,
        };
    }

    /**
     * Billing columns for a subscription just bought: paid from today through its end date, renewing
     * on the day after. Empty for a plan that never ends or does not renew on a calendar interval.
     *
     * @return array<string, int|string>
     */
    public static function firstPeriodColumns(?string $endsAt, ?int $intervalMonths): array
    {
        if ($endsAt === null || $intervalMonths === null) {
            return [];
        }
        $end = CarbonImmutable::parse($endsAt)->startOfDay();

        return [
            'current_period_start' => CarbonImmutable::today()->toDateString(),
            'current_period_end' => $end->toDateString(),
            'billing_anchor_day' => $end->addDay()->day,
            'billing_status' => BillingStatus::Active->value,
            'collection' => 'manual',
        ];
    }

    private static function onAnchor(CarbonImmutable $monthStart, int $anchorDay): CarbonImmutable
    {
        return $monthStart->setDay(min(max(1, $anchorDay), $monthStart->daysInMonth));
    }
}
