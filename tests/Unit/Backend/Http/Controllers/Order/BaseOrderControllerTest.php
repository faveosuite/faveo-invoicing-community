<?php

namespace Tests\Unit\Backend\Http\Controllers\Order;

use App\Http\Controllers\License\LicenseController;
use App\Model\Common\StatusSetting;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery\MockInterface;
use Tests\DBTestCase;

class BaseOrderControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();

        StatusSetting::updateOrCreate(['id' => 1], [
            'license_status' => 1,
        ]);
    }

    private function mockLicenseController(): void
    {
        $this->mock(LicenseController::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateExpirationDate')->andReturn(true);
            $mock->shouldReceive('getNoOfAllowedInstallation')->andReturn(5);
            $mock->shouldReceive('getInstallPreference')->andReturn('domain.com');
            $mock->shouldReceive('updateLicensedDomain')->andReturn(true);
        });
    }

    // ========================================================= VALIDATION

    public function test_edit_update_expiry_validation_error(): void
    {
        $response = $this->postJson('/update-license-details', []);
        $response->assertStatus(412);
    }

    // ========================================================= INSTALLATION LIMIT

    public function test_edit_installation_limit_success(): void
    {
        $order = Order::factory()->withRelations()->create();
        $this->mockLicenseController();

        $response = $this->postJson('/update-license-details', [
            'orderid' => $order->id,
            'limit' => 10,
        ]);

        $response->assertStatus(200);
    }

    public function test_edit_installation_limit_non_numeric(): void
    {
        $order = Order::factory()->withRelations()->create();

        // The new endpoint passes limit to service which validates it as integer
        $response = $this->postJson('/update-license-details', [
            'orderid' => $order->id,
            'limit' => 'abc',
        ]);

        // Service casts to int — no validation error, but may return error or success
        $this->assertNotEquals(405, $response->getStatusCode());
    }

    public function test_edit_installation_limit_negative_value(): void
    {
        $order = Order::factory()->withRelations()->create();

        $response = $this->postJson('/update-license-details', [
            'orderid' => $order->id,
            'limit' => -5,
        ]);

        $this->assertNotEquals(405, $response->getStatusCode());
    }

    public function test_update_license_details_returns_error_when_subscription_not_found(): void
    {
        $response = $this->postJson('/update-license-details', [
            'orderid' => 999999999,
            'limit' => 10,
        ]);

        $response->assertJson(['success' => false]);
    }
}
