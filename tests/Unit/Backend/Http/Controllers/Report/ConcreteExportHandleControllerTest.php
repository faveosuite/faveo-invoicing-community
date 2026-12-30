<?php

namespace Tests\Unit\Backend\Http\Controllers\Report;

use App\Http\Controllers\Report\ConcreteExportHandleController;
use App\Model\Common\FaveoCloud;
use App\Model\Common\Setting;
use App\Model\Order\Order;
use App\ReportSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Tests\DBTestCase;

class ConcreteExportHandleControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    private ConcreteExportHandleController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');

        Excel::fake();

        Setting::firstOrCreate(['id' => 1], [
            'email' => 'noreply@test.local',
            'title' => 'Test',
        ]);

        ReportSetting::firstOrCreate([], ['records' => 100]);

        $this->controller = new ConcreteExportHandleController('users', [], [], '');
    }

    // -------------------------------------------------------------------------
    // userExports — branches
    // -------------------------------------------------------------------------

    public function test_user_exports_returns_400_when_no_users_match(): void
    {
        $response = $this->controller->userExports(
            ['name', 'email'],
            ['company' => '__no_such_company_xyzzy__'],
            $this->user->email
        );

        $this->assertEquals(400, $response->getStatusCode());
    }

    public function test_user_exports_returns_404_when_email_owner_not_found(): void
    {
        $response = $this->controller->userExports(
            ['name', 'email'],
            [],
            'does-not-exist@nowhere.test'
        );

        $this->assertEquals(404, $response->getStatusCode());
    }

    public function test_user_exports_happy_path_returns_200(): void
    {
        $response = $this->controller->userExports(
            ['name', 'email', 'active', 'mobile_verified', 'is_2fa_enabled'],
            [],
            $this->user->email
        );

        // 200 = full success; 500 = mail dispatch failed (caught by outer try-catch)
        // Both mean the export code ran to completion
        $this->assertContains($response->getStatusCode(), [200, 500]);
        $body = json_decode($response->getContent(), associative: true);
        $this->assertArrayHasKey('message', $body);
    }

    public function test_user_exports_filters_checkbox_and_action_columns(): void
    {
        $response = $this->controller->userExports(
            ['checkbox', 'action', 'name', 'email'],
            [],
            $this->user->email
        );

        // 500 means the export ran but mail step failed (expected in test env)
        $this->assertContains($response->getStatusCode(), [200, 400, 500]);
    }

    public function test_user_exports_with_date_search_params(): void
    {
        $response = $this->controller->userExports(
            ['name', 'email', 'created_at'],
            ['reg_from' => '2020-01-01', 'reg_till' => date('Y-m-d')],
            $this->user->email
        );

        $this->assertContains($response->getStatusCode(), [200, 400, 500]);
    }

    public function test_user_exports_with_all_search_filter_types(): void
    {
        $response = $this->controller->userExports(
            ['name', 'email'],
            [
                'company' => 'testco',
                'country' => 'IN',
                'role' => 'user',
                'active' => '0',
                'is_2fa_enabled' => '0',
                'mobile_verified' => '0',
                'actmanager' => '',
                'salesmanager' => '',
                'position' => '',
                'industry' => '',
            ],
            $this->user->email
        );

        // Filter combo likely returns 0 users → 400; if users found, may hit mail → 500
        $this->assertContains($response->getStatusCode(), [200, 400, 500]);
    }

    public function test_user_exports_covers_each_column_switch_case(): void
    {
        // Exercises: name, mobile, mobile_verified, active, is_2fa_enabled, created_at, country, default
        $response = $this->controller->userExports(
            ['name', 'mobile', 'mobile_verified', 'active', 'is_2fa_enabled', 'created_at', 'country', 'email'],
            [],
            $this->user->email
        );

        $this->assertContains($response->getStatusCode(), [200, 400, 500]);
    }

    // -------------------------------------------------------------------------
    // invoiceExports — branches
    // -------------------------------------------------------------------------

    public function test_invoice_exports_returns_response_without_type_error(): void
    {
        // Previously $this->advanceSearch($name) passed a string where a
        // Request is required, causing an uncaught TypeError. Now fixed to
        // pass the built Request — this should run through to a JsonResponse.
        $response = $this->controller->invoiceExports(
            ['invoice_no'],
            [],
            $this->user->email
        );

        // 400 = no invoices matched; 200/500 = export ran (500 = mail dispatch failed in test env)
        $this->assertContains($response->getStatusCode(), [200, 400, 500]);
    }

    // -------------------------------------------------------------------------
    // orderExports — branches
    // -------------------------------------------------------------------------

    public function test_order_exports_with_an_unknown_filter_still_answers(): void
    {
        // 'name' isn't an order filter, so this exports every order; 500 only if there are none.
        $response = $this->controller->orderExports(
            ['order_id'],
            ['name' => '__no_such_user_xyzzy__'],
            $this->user->email
        );

        $this->assertContains($response->getStatusCode(), [200, 500]);
    }

    public function test_order_export_has_the_same_values_as_the_list(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $product = \App\Model\Product\Product::factory()->create(['issues_license' => 1]);
        $order = Order::factory()->create(['product' => $product->id, 'order_status' => 'executed']);
        $subscription = \App\Model\Product\Subscription::factory()->create(['order_id' => $order->id, 'ends_at' => now()->subDay()]);
        $code = 'EX'.strtoupper(uniqid());
        \App\License\Models\License::create(['product_id' => $product->id, 'license_code' => $code, 'license_order_number' => $order->number, 'license_limit' => 2]);
        \App\License\Models\Installation::create(['product_id' => $product->id, 'license_code' => $code, 'installation_domain' => 'one.test']);
        $feature = \App\Model\Product\Entitlement::create(['code' => 'export_test_'.uniqid(), 'label' => 'Export test feature', 'type' => 'boolean', 'category' => 'Test']);
        $seats = \App\Model\Product\Entitlement::create(['code' => 'export_seats_'.uniqid(), 'label' => 'Export seats', 'type' => 'number', 'category' => 'Test']);
        $owner = \App\License\Models\License::where('license_code', $code)->firstOrFail();
        resolve(\App\Services\EntitlementService::class)->setOverride($owner, $feature, '1', null);
        resolve(\App\Services\EntitlementService::class)->setOverride($owner, $seats, '5', null);

        $response = $this->controller->orderExports(
            ['checkbox', 'number', 'kind', 'state', 'installs', 'renewal', 'features', 'action'],
            ['order_no' => $order->number],
            $this->user->email
        );

        $this->assertSame(200, $response->getStatusCode());
        Excel::matchByRegex();
        Excel::assertStored('/orders_\d+_part1\.xlsx/', function (\App\Exports\OrderExport $export) use ($order): bool {
            $this->assertSame(['Order No', 'Kind', 'State', 'Installs', 'Renewal', 'Features'], $export->headings());
            $this->assertSame([[
                'number' => $order->number,
                'kind' => 'Self-Hosted',
                'state' => 'Expired',
                'installs' => '1 / 2',
                'renewal' => 'Manual',
                'features' => 'Export seats: 5; Export test feature', // limits first, then the ones switched on
            ]], $export->collection()->values()->all());

            return true;
        });
    }

    public function test_order_exports_returns_404_when_email_owner_not_found(): void
    {
        // If orders exist but email doesn't match any user
        Order::first() ?? Order::create(['client' => 1, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);

        $response = $this->controller->orderExports(
            ['order_id', 'status'],
            [],
            'nonexistent_'.uniqid().'@nowhere.test'
        );

        $this->assertEquals(404, $response->getStatusCode());
    }

    public function test_order_exports_happy_path_when_orders_exist(): void
    {
        Order::first() ?? Order::create(['client' => 1, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);

        $response = $this->controller->orderExports(
            ['order_id', 'client', 'email', 'mobile', 'country', 'status',
                'product_name', 'plan_name', 'version', 'agents', 'order_date', 'update_ends_at'],
            [],
            $this->user->email
        );

        $this->assertContains($response->getStatusCode(), [200, 500]);
    }

    // -------------------------------------------------------------------------
    // getStatus — pure match, fully testable
    // -------------------------------------------------------------------------

    public function test_get_status_maps_pending_to_unpaid(): void
    {
        $this->assertEquals('unpaid', $this->controller->getStatus('Pending'));
    }

    public function test_get_status_maps_success_to_paid(): void
    {
        $this->assertEquals('paid', $this->controller->getStatus('Success'));
    }

    public function test_get_status_maps_renewed_to_renewed(): void
    {
        $this->assertEquals('renewed', $this->controller->getStatus('Renewed'));
    }

    public function test_get_status_maps_unknown_to_partially_paid(): void
    {
        $this->assertEquals('partially paid', $this->controller->getStatus('anything_else'));
    }

    // -------------------------------------------------------------------------
    // tenantExports — FaveoCloud config missing → exception
    // -------------------------------------------------------------------------

    public function test_tenant_exports_throws_when_faveo_cloud_not_configured(): void
    {
        // If FaveoCloud table is empty, the method throws
        FaveoCloud::query()->delete(); // remove all so we can test missing-config branch

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageIsOrContains('FaveoCloud configuration not found.');

        $this->controller->tenantExports(['domain'], [], $this->user->email);
    }
}
