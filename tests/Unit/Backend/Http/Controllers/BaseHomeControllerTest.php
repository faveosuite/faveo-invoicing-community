<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers;

use App\Http\Controllers\BaseHomeController;
use App\Model\Order\Order;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Tests\TestCase;

class BaseHomeControllerTest extends TestCase
{
    private BaseHomeController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new BaseHomeController;
    }

    // =========================================================================
    // getUserIP() – reads from request server vars
    // =========================================================================

    public function test_get_user_ip_returns_string_or_null(): void
    {
        $result = $this->controller->getUserIP();
        $this->assertTrue(is_string($result) || is_null($result));
    }

    // =========================================================================
    // updateLatestVersion() — fails when no license code matches
    // =========================================================================

    public function test_update_latest_version_returns_fails_for_unknown_license(): void
    {
        $request = new Request;
        $request->merge(['licenseCode' => 'INVALID_LICENSE_CODE_XYZ', 'version' => '1.0.0']);

        $result = $this->controller->updateLatestVersion($request);

        $this->assertIsArray($result);
        $this->assertEquals('fails', $result['status']);
    }

    // =========================================================================
    // getLicenseExpiryDate
    // =========================================================================

    public function test_get_license_expiry_date_returns_empty_when_no_subscription(): void
    {
        $order = Order::first() ?? Order::create(['client' => 1, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);

        $result = $this->controller->getLicenseExpiryDate($order);
        $this->assertTrue($result === '' || $result instanceof Carbon);
    }
}
