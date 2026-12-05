<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

/** Plan length in days → gateway billing period in months; null when auto-renewal can't bill it. */
final class BillingInterval
{
    public static function months(int $planDays): ?int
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
}
