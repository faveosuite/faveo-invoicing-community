<?php

namespace App\License\tests\Backend\Controllers\Admin;

use App\License\Controllers\Admin\VersionsController;
use App\License\Models\VersionCallback;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class VersionsControllerTest extends LicenseTestCase
{
    #[Test]
    #[Group('license-admin')]
    public function show_filters_sorts_and_formats_versions(): void
    {
        $controller = new VersionsController;
        $product = $this->createProduct(['name' => 'Versioned Product']);
        $version = $this->createVersion($product, ['version' => '7.7.7', 'status' => 1]);
        VersionCallback::create([
            'product_id' => $product->id,
            'version_id' => $version->id,
            'callback_type' => 1,
            'callback_ip' => '127.0.0.1',
            'callback_path' => '/var/www/html',
            'callback_date_time' => now(),
            'callback_status' => 1,
        ]);

        $response = $controller->show($this->moduleRequest([
            'search-query' => '7.7.7',
        ]));
        $json = $this->assertSuccessfulJson($response);
        $row = $json['data']['data'][0];

        $this->assertSame($version->id, $row['id']);
        $this->assertSame('7.7.7', $row['version_number']);
        $this->assertSame($product->name, $row['product_title']);
        $this->assertSame(0, $row['downloads']); // a version check is no download
    }

    #[Test]
    #[Group('license-admin')]
    public function show_filters_versions_and_counts_their_sites_and_downloads(): void
    {
        $product = $this->createProduct();
        $official = $this->createVersion($product, ['version' => '1.0', 'file' => 'a.zip', 'release_type' => 'official', 'version_install_count' => 1]);
        $rc = $this->createVersion($product, ['version' => '1.1', 'file' => '', 'release_type' => 'rc', 'is_private' => 1]);
        foreach (['2', '3', '1'] as $type) {
            VersionCallback::create(['product_id' => $product->id, 'version_id' => $official->id, 'callback_type' => $type, 'callback_ip' => '127.0.0.1', 'callback_date_time' => now(), 'callback_status' => 1]);
        }
        $site = ['license' => $this->createLicense(['product_id' => $product->id]), 'installation_domain' => 'a.example.com', 'version' => '1.0'];
        $this->createInstallation($site);
        $this->createInstallation(['installation_ip' => '10.0.0.9'] + $site); // the same site after a server move

        $rows = fn (array $filter): array => $this->jsonContent(new VersionsController()->show($this->moduleRequest(['product_id' => $product->id, ...$filter])))['data']['data'];
        $ids = fn (array $filter): array => array_column($rows($filter), 'id');
        $this->assertSame([$rc->id, $official->id], $ids([]));
        $this->assertSame([$official->id, $rc->id], $ids(['sort-field' => 'downloads']));
        $this->assertSame([$rc->id], $ids(['release_type' => 'pre_release']));
        $this->assertSame([$rc->id], $ids(['visibility' => 'private']));
        $this->assertSame([$official->id], $ids(['visibility' => 'public']));
        $this->assertSame([], $ids(['till' => today()->subDay()->toDateString()]));

        [$first, $second] = $rows([]);
        $this->assertSame([false, 'pre_release', 0, 0], [$first['has_file'], $first['release_type'], $first['installed_on'], $first['downloads']]);
        $this->assertSame([true, 'official', 1, 2], [$second['has_file'], $second['release_type'], $second['installed_on'], $second['downloads']]);
    }
}
