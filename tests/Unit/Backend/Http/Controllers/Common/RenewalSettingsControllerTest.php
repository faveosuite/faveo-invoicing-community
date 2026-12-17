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

    public function test_shows_and_saves_the_billing_tasks_on_off_and_days(): void
    {
        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();
        \App\Model\Mailjob\Condition::where('job', 'cloud')->update(['active' => false]);

        $tasks = $this->getJson('/settings/renewals-data')->assertOk()->json('data.tasks');
        $this->assertEqualsCanonicalizing(['expiryMail', 'postExpirymail', 'invoiceReminder', 'cloud', 'invoice'], array_keys($tasks));
        $this->assertFalse($tasks['cloud']['active']);
        $this->assertArrayNotHasKey('condition', $tasks['cloud']); // always daily: nothing to choose

        $this->patchJson('/settings/renewals-data', ['tasks' => [
            'expiryMail' => ['active' => true, 'days' => [30, 7]],
            'cloud' => ['active' => true, 'days' => 10],
            'deleteLogs' => ['active' => false, 'days' => 1], // not a billing task: ignored here
        ]])->assertOk();

        $this->assertSame([30, 7], \App\Model\Mailjob\Condition::dayList('expiryMail'));
        $this->assertSame(10, \App\Model\Mailjob\Condition::dayCount('cloud'));
        $this->assertDatabaseHas('conditions', ['job' => 'cloud', 'active' => true]);
        $this->assertNotSame(1, \App\Model\Mailjob\Condition::dayCount('deleteLogs'));
    }
}
