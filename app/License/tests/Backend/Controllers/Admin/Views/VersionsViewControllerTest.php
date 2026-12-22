<?php

namespace App\License\tests\Backend\Controllers\Admin\Views;

use App\License\Controllers\Admin\LicenseLogController;
use App\License\Controllers\Admin\Views\VersionsViewController;
use App\License\Models\VersionCallback;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class VersionsViewControllerTest extends LicenseTestCase
{
    private VersionsViewController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new VersionsViewController;
    }

    #[Test]
    #[Group('license-admin')]
    public function get_version_info_returns_version_and_product(): void
    {
        $product = $this->createProduct(['name' => 'Version Detail Product']);
        $version = $this->createVersion($product, ['version' => '5.5.5']);

        $response = $this->controller->getVersionInfo($version->id);
        $json = $this->assertSuccessfulJson($response);

        $this->assertSame($version->id, $json['data']['id']);
        $this->assertSame('5.5.5', $json['data']['version_number']);
        $this->assertSame($product->name, $json['data']['product_title']);
    }

    #[Test]
    #[Group('license-admin')]
    public function a_version_lists_the_sites_using_it_and_its_own_log(): void
    {
        $product = $this->createProduct();
        $version = $this->createVersion($product, ['version' => '6.6.6']);
        $other = $this->createVersion($product, ['version' => '6.6.7']);
        $license = $this->createLicense(['product_id' => $product->id]);
        $site = $this->createInstallation(['license' => $license, 'installation_domain' => 'a.example.com', 'version' => '6.6.6']);
        $this->createInstallation(['license' => $license, 'installation_domain' => 'b.example.com', 'version' => '6.6.7']);
        foreach ([$version, $other] as $row) {
            VersionCallback::create(['product_id' => $product->id, 'version_id' => $row->id, 'callback_type' => 1, 'callback_ip' => '10.30.40.50', 'callback_date_time' => now(), 'callback_status' => 1]);
        }

        $rows = $this->jsonContent($this->controller->getVersionInstallations($this->moduleRequest([]), $version->id))['data']['data'];
        $this->assertSame([[$site->id, $license->id]], array_map(fn (array $row): array => [$row['id'], $row['license_id']], $rows));

        $log = $this->jsonContent(resolve(LicenseLogController::class)->downloads($this->moduleRequest(['version_id' => $version->id])))['data']['data'];
        $this->assertSame([[$version->id, 'check']], array_map(fn (array $row): array => [$row['version_id'], $row['type']], $log));
    }
}
