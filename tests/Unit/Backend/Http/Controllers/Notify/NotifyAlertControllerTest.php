<?php

namespace Tests\Unit\Backend\Http\Controllers\Notify;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class NotifyAlertControllerTest extends DBTestCase
{
    use DatabaseTransactions;
    use NotifyTestData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
    }

    public function test_lists_each_email_under_its_category_with_audience_and_state(): void
    {
        $admin = $this->makeDraft('alert_pay_admin', 'payments');
        $admin->update(['audience' => 'admin', 'active' => false]);

        $alerts = collect(collect($this->getJson('/notify/alerts')->assertOk()->json('data'))->firstWhere('category', 'payments')['alerts']);

        $row = $alerts->firstWhere('id', $admin->id);
        $this->assertSame(['template' => 'alert_pay_admin', 'audience' => 'admin', 'active' => false],
            array_intersect_key($row, array_flip(['template', 'audience', 'active'])));
    }

    public function test_save_sets_each_recipient_on_or_off(): void
    {
        $on = $this->makeDraft();
        $off = $this->makeDraft();

        $this->patchJson('/notify/alerts', ['alerts' => [['id' => $on->id, 'active' => false], ['id' => $off->id, 'active' => true]]])->assertOk();

        $this->assertFalse($on->refresh()->active);
        $this->assertTrue($off->refresh()->active);
    }

    public function test_save_rejects_unknown_emails(): void
    {
        $this->patchJson('/notify/alerts', ['alerts' => [['id' => 999999, 'active' => true]]])->assertStatus(412);
    }
}
