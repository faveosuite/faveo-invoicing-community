<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Collections;

use App\Billing\Collections\BillingSettings;
use App\Model\Common\StatusSetting;
use Tests\DBTestCase;

class BillingSettingsTest extends DBTestCase
{
    private function set(array $values): void
    {
        StatusSetting::query()->update($values);
    }

    public function test_defaults(): void
    {
        $this->set(['billing_reminder_days' => 7, 'billing_retry_days' => '1,3,5', 'billing_max_attempts' => 8, 'billing_cancel_days' => 14, 'auto_renewal_grace_days' => 8]);
        $s = new BillingSettings;

        $this->assertSame(7, $s->reminderDays());
        $this->assertSame([1, 3, 5], $s->retryDays());
        $this->assertSame(8, $s->maxAttempts());
        $this->assertSame(8, $s->graceDays());
        $this->assertSame(14, $s->cancelDays());
    }

    public function test_retry_days_parsed_and_sorted(): void
    {
        $this->set(['billing_retry_days' => ' 5, 1,x,3,3,0,-2 ']);

        $this->assertSame([1, 3, 5], (new BillingSettings)->retryDays());
    }

    public function test_grace_minimum_8(): void
    {
        $this->set(['auto_renewal_grace_days' => 2]);

        $this->assertSame(8, (new BillingSettings)->graceDays());
    }

    public function test_cancel_never_before_suspend(): void
    {
        $this->set(['auto_renewal_grace_days' => 10, 'billing_cancel_days' => 5]);

        $this->assertSame(11, (new BillingSettings)->cancelDays());
    }
}
