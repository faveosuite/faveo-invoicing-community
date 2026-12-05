<?php

namespace Tests\Unit\Backend\Services\Payment\AutoRenewal;

use App\Services\Payment\AutoRenewal\BillingInterval;
use PHPUnit\Framework\TestCase;

class BillingIntervalTest extends TestCase
{
    public function test_interval_boundaries(): void
    {
        foreach ([27 => null, 28 => 1, 31 => 1, 32 => null, 89 => 3, 92 => 3, 180 => 6, 184 => 6, 365 => 12, 366 => 12, 730 => 24, 732 => 24, 1095 => 36, 1097 => 36, 1825 => null] as $days => $m) {
            $this->assertSame($m, BillingInterval::months($days), "$days days");
        }
    }
}
