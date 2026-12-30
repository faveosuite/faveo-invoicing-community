<?php

namespace App\License\tests\Backend\Services;

use App\License\Models\Installation;
use App\License\Models\LicenseOption;
use App\License\Services\LicenseService;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class LicenseServiceTest extends LicenseTestCase
{
    private LicenseService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new LicenseService;
    }

    #[Test]
    #[Group('license-service')]
    public function create_persists_a_license_with_generated_defaults_and_client_alias(): void
    {
        $product = $this->createProduct();
        $user = $this->createUser();

        $license = $this->service->create([
            'product_id' => $product->id,
            'client_id' => $user->id,
            'license_order_number' => 'ORDER-100',
        ]);

        $this->assertSame($product->id, $license->product_id);
        $this->assertSame($user->id, $license->user_id);
        $this->assertSame('ORDER-100', $license->license_order_number);
        $this->assertSame(1, $license->license_limit);
        $this->assertSame(1, $license->license_status);
        $this->assertMatchesRegularExpression('/^[A-F0-9]{4}(-[A-F0-9]{4}){3}$/', $license->license_code);
        $this->assertNull($license->license_expire_email_date);
        $this->assertDatabaseHas('licenses', ['id' => $license->id]);
    }

    #[Test]
    #[Group('license-service')]
    public function update_resets_notification_dates_and_sets_cancel_date(): void
    {
        $license = $this->createLicense([
            'license_expire_date' => '2027-01-01',
            'license_expire_email_date' => '2027-01-01',
            'license_status' => 1,
        ]);

        $updated = $this->service->update($license->id, [
            'license_expire_date' => '2027-02-01',
            'license_status' => 0,
            'license_comments' => 'Updated by service',
        ]);

        $license->refresh();

        $this->assertTrue($updated);
        $this->assertSame('Updated by service', $license->license_comments);
        $this->assertSame(0, $license->license_status);
        $this->assertNotNull($license->license_cancel_date);
        $this->assertNull($license->license_expire_email_date);
    }

    #[Test]
    #[Group('license-service')]
    public function status_changes_and_license_code_update_work(): void
    {
        $license = $this->createLicense(['license_status' => 1]);
        $newCode = 'SVC'.strtoupper(substr(uniqid(), -10));

        $this->assertTrue($this->service->deactivate($license->license_code));
        $this->assertSame(0, $license->refresh()->license_status);
        $this->assertSame(1, $this->service->updateLicenseCode($license->license_code, $newCode));
        $this->assertSame($newCode, $license->refresh()->license_code);
    }

    #[Test]
    #[Group('license-service')]
    public function individual_info_returns_license_options(): void
    {
        $license = $this->createLicense();
        $option = LicenseOption::create([
            'option_key' => 'seat_count',
            'option_value' => '25',
            'option_group' => (string) $license->id,
        ]);

        $individualInfo = $this->service->getIndividualLicenseInfo($license->license_code);

        $this->assertSame($option->id, $individualInfo[0]['id']);
        $this->assertSame('seat_count', $individualInfo[0]['key']);
        $this->assertSame('25', $individualInfo[0]['value']);
        $this->assertSame([], $this->service->getIndividualLicenseInfo('missing-license'));
    }

    #[Test]
    #[Group('license-service')]
    public function plugin_licenses_return_latest_active_version_metadata(): void
    {
        $license = $this->createLicense();
        $plugin = $this->createProduct(['name' => 'Plugin License Product', 'product_sku' => 'PLUGIN-SVC']);
        $this->createVersion($plugin, ['version' => '1.0.0', 'file' => 'old.zip', 'status' => 1]);
        $latest = $this->createVersion($plugin, ['version' => '2.0.0', 'file' => 'latest.zip', 'status' => 1]);

        $this->grantPlugin($license, $plugin);

        $result = $this->service->getPluginLicenses([$license->license_code]);

        $this->assertSame($plugin->id, $result[0]['product_id']);
        $this->assertSame('Plugin License Product', $result[0]['product_name']);
        $this->assertSame('PLUGIN-SVC', $result[0]['product_sku']);
        $this->assertSame($latest->version, $result[0]['latest_version']);
        $this->assertSame($latest->file, $result[0]['latest_version_file']);
    }

    #[Test]
    #[Group('license-service')]
    public function plugin_licenses_list_a_separately_bought_addon_but_not_the_main_product(): void
    {
        $addon = $this->createProduct(['name' => 'Separate Addon', 'product_type' => 'addon']);
        $this->createVersion($addon, ['version' => '1.2.0', 'status' => 1]);
        $addonLicense = $this->createLicense(['product_id' => $addon->id]);
        $mainLicense = $this->createLicense(['product_id' => $this->createProduct(['product_type' => 'product'])->id]);

        $result = $this->service->getPluginLicenses([$mainLicense->license_code, $addonLicense->license_code]);

        $this->assertCount(1, $result);
        $this->assertSame($addon->id, $result[0]['product_id']);
        $this->assertSame($addonLicense->license_code, $result[0]['license_code']);
        $this->assertSame('1.2.0', $result[0]['latest_version']);
    }

    #[Test]
    #[Group('license-service')]
    public function finders_order_lookup_and_reissue_return_expected_data(): void
    {
        $product = $this->createProduct();
        $user = $this->createUser();
        $license = $this->createLicense([
            'product_id' => $product->id,
            'user_id' => $user->id,
            'license_order_number' => 'ORDER-SVC',
        ]);

        $this->assertSame($license->id, $this->service->findByCode($license->license_code)->id);
        $this->assertSame('ORDER-SVC', $this->service->getOrderNumber($license->license_code));
        $this->assertNull($this->service->getOrderNumber('missing-license'));

        \App\Model\Product\CloudProducts::create(['cloud_product' => $product->id]);
        $this->createInstallation(['license' => $license]);
        $this->assertSame(1, $this->service->reissueLicenseCloud($license->license_code));
        $this->assertSame(0, Installation::where('license_code', $license->license_code)->count());
    }

    #[Test]
    #[Group('license-service')]
    public function parse_ip_domain_and_generated_codes_are_valid(): void
    {
        $this->assertSame(['ip' => '127.0.0.1', 'domain' => '', 'requireDomain' => 0], LicenseService::parseIpAndDomain('127.0.0.1'));
        $this->assertSame(['ip' => '', 'domain' => 'example.test', 'requireDomain' => 1], LicenseService::parseIpAndDomain('example.test'));
        $this->assertSame(['ip' => '', 'domain' => '', 'requireDomain' => 0], LicenseService::parseIpAndDomain(''));
        $this->assertMatchesRegularExpression('/^[A-F0-9]{4}(-[A-F0-9]{4}){3}$/', $this->service->generateLicenseCode());
    }

    #[Test]
    #[Group('license-service')]
    public function a_new_code_moves_everything_found_by_the_old_one_and_back(): void
    {
        $prefix = strtoupper(\Illuminate\Support\Str::random(12));
        $license = $this->createLicense(['license_code' => $prefix.'0005']);
        $blocked = $this->createInstallation(['license' => $license, 'installation_status' => 2]);
        $log = $this->createInstallationLog(['license' => $license]);
        $callback = $this->createLicenseCallback(['license' => $license]);
        $report = \App\License\Models\LicenseReport::create(['license_code' => $prefix.'0005', 'report_text' => 'x']);
        $codes = fn (): array => array_map(fn ($row): string => $row->refresh()->license_code, [$license, $blocked, $log, $callback, $report]);

        $this->service->updateLicenseCode($prefix.'0005', $prefix.'0007');
        $this->assertSame(array_fill(0, 5, $prefix.'0007'), $codes());
        $this->assertSame(2, $blocked->installation_status);

        $this->service->updateLicenseCode($prefix.'0007', $prefix.'0005'); // the cloud refused it
        $this->assertSame(array_fill(0, 5, $prefix.'0005'), $codes());
    }

    #[Test]
    #[Group('license-service')]
    public function reissue_keeps_blocked_installations_and_leaves_self_hosted_licenses_alone(): void
    {
        $selfHosted = $this->createLicense();
        $this->createInstallation(['license' => $selfHosted]);
        $this->assertSame(0, $this->service->reissueLicenseCloud($selfHosted->license_code));

        $cloud = $this->createLicense();
        \App\Model\Product\CloudProducts::create(['cloud_product' => $cloud->product_id]);
        $blocked = $this->createInstallation(['license' => $cloud, 'installation_status' => 0]);
        $this->createInstallation(['license' => $cloud, 'installation_domain' => 'other.test']);
        $this->assertSame(1, $this->service->reissueLicenseCloud($cloud->license_code));
        $this->assertSame([$blocked->id], Installation::where('license_code', $cloud->license_code)->pluck('id')->all());
    }
}
