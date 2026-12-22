<?php

namespace App\License\tests\Backend\Controllers\Admin\Views;

use App\License\Controllers\Admin\Views\InstallationViewController;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class InstallationViewControllerTest extends LicenseTestCase
{
    private InstallationViewController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new InstallationViewController;
    }

    #[Test]
    #[Group('license-admin')]
    public function get_installation_returns_formatted_installation_details(): void
    {
        $product = $this->createProduct(['name' => 'Installation Detail Product']);
        $user = $this->createUser(['email' => 'installation-detail-'.uniqid().'@example.test']);
        $license = $this->createLicense(['product_id' => $product->id, 'user_id' => $user->id]);
        $installation = $this->createInstallation(['license' => $license]);

        $response = $this->controller->getInstallation($installation->id);
        $json = $this->assertSuccessfulJson($response);

        $this->assertSame($installation->id, $json['data']['id']);
        $this->assertSame($product->name, $json['data']['product_title']);
        $this->assertSame($user->email, $json['data']['client_email']);
        $this->assertSame($license->id, $json['data']['license_id']);
    }

    #[Test]
    #[Group('license-admin')]
    public function get_installation_returns_version_and_last_check(): void
    {
        $installation = $this->createInstallation(['version' => '4.5.6', 'last_check_in' => '2026-01-02 03:04:05']);

        $data = $this->jsonContent($this->controller->getInstallation($installation->id))['data'];
        $this->assertSame('4.5.6', $data['version']);
        $this->assertStringStartsWith('2026-01-02T', $data['last_check_in']);
        $this->assertSame('inactive', $data['activity']); // months ago
        $this->assertErrorJson($this->controller->getInstallation(99999999), 404);
    }

    #[Test]
    #[Group('license-admin')]
    public function the_plugins_at_the_same_site_are_listed(): void
    {
        $user = $this->createUser();
        $site = ['installation_domain' => 'with-plugins.example.com'];
        $main = $this->createInstallation(['license' => $this->createLicense(['user_id' => $user->id]), ...$site]);
        $sms = $this->createProduct(['name' => 'SMS']);
        $plugin = $this->createInstallation(['license' => $main->license, ...$site, 'product_id' => $sms->id, 'version' => 'v3', 'last_check_in' => now()]);
        $this->createInstallation(['license' => $main->license, 'installation_domain' => 'elsewhere.example.com', 'product_id' => $sms->id]);
        // Bought with its own license: the same customer's shows, another customer's doesn't.
        $chat = $this->createProduct(['name' => 'Chat', 'product_type' => 'addon']);
        $own = $this->createInstallation(['license' => $this->createLicense(['product_id' => $chat->id, 'user_id' => $user->id]), ...$site]);
        $this->createInstallation(['license' => $this->createLicense(['product_id' => $this->createProduct(['product_type' => 'addon'])->id]), ...$site]);

        $controller = resolve(InstallationViewController::class);
        $list = fn (int $id, array $query = []): array => $this->jsonContent($controller->getInstallationPlugins($this->moduleRequest($query), $id))['data'];
        $rows = $list($main->id)['data'];
        $this->assertSame([$own->id, $plugin->id], array_column($rows, 'id'));
        $this->assertSame($own->license_code, $rows[0]['own_license']['code']);
        $this->assertSame(['SMS', 'v3', 'active', null], [$rows[1]['name'], $rows[1]['version'], $rows[1]['activity'], $rows[1]['own_license']]);
        $this->assertSame([$plugin->id], array_column($list($main->id, ['search-query' => 'sms'])['data'], 'id'));
        $second = $list($main->id, ['limit' => 1, 'page' => 2]);
        $this->assertSame([[$plugin->id], 2], [array_column($second['data'], 'id'), $second['total']]);

        $view = fn (int $id): array => $this->jsonContent($controller->getInstallation($id))['data'];
        $this->assertSame([2, true, false, null], [$view($main->id)['plugins_count'], $view($main->id)['deletes_plugins'], $view($main->id)['is_plugin'], $view($main->id)['installed_with']]);
        foreach ([$plugin, $own] as $row) {
            $this->assertSame([0, true, $main->id], [$view($row->id)['plugins_count'], $view($row->id)['is_plugin'], $view($row->id)['installed_with']['id']]);
        }
    }
}
