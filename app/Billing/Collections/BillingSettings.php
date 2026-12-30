<?php

declare(strict_types=1);

namespace App\Billing\Collections;

use App\Model\Common\StatusSetting;

/** The admin's billing schedule, read with safe limits. */
class BillingSettings
{
    public function reminderDays(): int
    {
        return max(0, (int) (StatusSetting::value('billing_reminder_days') ?? 7));
    }

    /** @return list<int> days after the due date to retry a declined charge, ascending */
    public function retryDays(): array
    {
        $days = array_filter(array_map('intval', array_filter(array_map('trim', explode(',', (string) (StatusSetting::value('billing_retry_days') ?? '1,3,5'))), 'is_numeric')),
            static fn (int $d): bool => $d > 0);
        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    public function maxAttempts(): int
    {
        return max(1, (int) (StatusSetting::value('billing_max_attempts') ?? 8));
    }

    /** Days after the due date before an unpaid subscription is suspended. */
    public function graceDays(): int
    {
        return StatusSetting::autoRenewalGraceDays();
    }

    /** Days after the due date before an unpaid subscription ends; always after suspension. */
    public function cancelDays(): int
    {
        return max($this->graceDays() + 1, (int) (StatusSetting::value('billing_cancel_days') ?? 14));
    }
}
