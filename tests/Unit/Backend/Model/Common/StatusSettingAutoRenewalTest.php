<?php

namespace Tests\Unit\Backend\Model\Common;

use App\Model\Common\StatusSetting;
use Tests\DBTestCase;

class StatusSettingAutoRenewalTest extends DBTestCase
{

    public function test_grace_days_never_below_eight(): void
    {
        StatusSetting::where('id', 1)->update(['auto_renewal_grace_days' => 3]);
        $this->assertSame(8, StatusSetting::autoRenewalGraceDays());
        StatusSetting::where('id', 1)->update(['auto_renewal_grace_days' => 12]);
        $this->assertSame(12, StatusSetting::autoRenewalGraceDays());
    }

    public function test_approval_days_default_seven_never_below_one(): void
    {
        $this->assertSame(7, StatusSetting::autoRenewalApprovalDays());
        StatusSetting::where('id', 1)->update(['auto_renewal_approval_days' => 0]);
        $this->assertSame(1, StatusSetting::autoRenewalApprovalDays());
    }
}
