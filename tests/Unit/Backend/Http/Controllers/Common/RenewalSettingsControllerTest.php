<?php

namespace Tests\Unit\Backend\Http\Controllers\Common;

use App\Model\Common\Setting;
use Tests\DBTestCase;

class RenewalSettingsControllerTest extends DBTestCase
{
    public function test_shows_the_master_switch_and_schedule(): void
    {
        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();
        Setting::where('id', 1)->update(['autorenewal_status' => 1]);

        $this->getJson('/settings/renewals-data')->assertOk()
            ->assertJsonPath('data.autorenewal_status', true)
            ->assertJsonStructure(['data' => ['billing_reminder_days', 'billing_retry_days', 'billing_max_attempts', 'auto_renewal_grace_days', 'billing_cancel_days']]);
    }

    public function test_saves_the_master_switch_and_schedule(): void
    {
        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();

        $this->patchJson('/settings/renewals-data', ['autorenewal_status' => 0, 'billing_reminder_days' => 10, 'billing_retry_days' => '2, 4',
            'billing_max_attempts' => 5, 'auto_renewal_grace_days' => 9, 'billing_cancel_days' => 20])->assertOk();

        $this->assertDatabaseHas('settings', ['id' => 1, 'autorenewal_status' => 0]);
        $this->assertDatabaseHas('status_settings', ['billing_reminder_days' => 10, 'billing_retry_days' => '2,4', 'billing_max_attempts' => 5,
            'auto_renewal_grace_days' => 9, 'billing_cancel_days' => 20]);
    }

    public function test_rejects_a_bad_schedule(): void
    {
        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();

        $this->patchJson('/settings/renewals-data', ['billing_retry_days' => 'soon'])->assertStatus(412);
        $this->patchJson('/settings/renewals-data', ['auto_renewal_grace_days' => 10, 'billing_cancel_days' => 9])->assertStatus(412); // ends before it is suspended
    }
}
