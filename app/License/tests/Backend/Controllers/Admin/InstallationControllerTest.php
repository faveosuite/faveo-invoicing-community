<?php

namespace App\License\tests\Backend\Controllers\Admin;

use App\License\Controllers\Admin\InstallationController;
use App\License\Models\Installation;
use App\Model\Product\ProductUpload;
use App\Model\Product\Product;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class InstallationControllerTest extends LicenseTestCase
{
    private InstallationController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new InstallationController;
    }

    #[Test]
    #[Group('license-admin')]
    public function installation_add_creates_installation_from_license(): void
    {
        $license = $this->createLicense();
        $request = $this->moduleRequest([
            'license_code' => $license->license_code,
            'installation_domain' => 'install.example.com',
            'installation_status' => 1,
            'installation_hash' => 'hash-123',
        ], 'POST');

        $response = $this->controller->installationAdd($request);
        $json = $this->assertSuccessfulJson($response);

        $this->assertSame($license->license_code, $json['data']['license_code']);
        $this->assertDatabaseHas('installations', [
            'license_code' => $license->license_code,
            'installation_domain' => 'install.example.com',
            'installation_hash' => 'hash-123',
        ]);
    }

    #[Test]
    #[Group('license-admin')]
    public function installation_add_rejects_unknown_license(): void
    {
        $response = $this->controller->installationAdd($this->moduleRequest([
            'license_code' => 'missing-license',
        ], 'POST'));

        $this->assertErrorJson($response, 404);
    }

    #[Test]
    #[Group('license-admin')]
    public function installation_update_changes_ip_and_status(): void
    {
        $installation = $this->createInstallation([
            'installation_domain' => 'editable-install.example.com',
        ]);

        $response = $this->controller->installationUpdate($this->moduleRequest([
            'id' => $installation->id,
            'installation_ip' => '127.0.0.9',
            'installation_disable_ip' => 1,
            'installation_status' => 2,
        ], 'POST'));
        $json = $this->jsonContent($response);

        $this->assertSame(1, $json['action_success']);
        $installation->refresh();
        $this->assertSame('127.0.0.9', $installation->installation_ip);
        $this->assertSame(2, $installation->installation_status);
        $this->assertSame(1, $installation->installation_disable_ip_verification);
    }

    #[Test]
    #[Group('license-admin')]
    public function deleting_an_installation_removes_its_plugins_there_but_not_on_other_sites(): void
    {
        $license = $this->createLicense();
        $plugin = $this->createProduct();
        $this->grantPlugin($license, $plugin);
        $installation = $this->createInstallation(['license' => $license, 'installation_domain' => 'a.example.com']);
        [$pluginInstallation, $elsewhere] = array_map(fn (string $domain) => $this->createInstallation([
            'license' => $license, 'product_id' => $plugin->id, 'installation_domain' => $domain,
        ]), ['a.example.com', 'b.example.com']);

        $response = $this->controller->installationUpdate($this->moduleRequest([
            'id' => $installation->id,
            'delete_record' => 1,
        ], 'POST'));
        $json = $this->jsonContent($response);

        $this->assertSame(1, $json['action_success']);
        $this->assertDatabaseMissing('installations', ['id' => $installation->id]);
        $this->assertDatabaseMissing('installations', ['id' => $pluginInstallation->id]);
        $this->assertDatabaseHas('installations', ['id' => $elsewhere->id]);
        // The Activity Log says which installations they were.
        $this->assertDatabaseHas('activity_log', ['log_name' => 'License', 'event' => 'deleted',
            'description' => e(sprintf('Installation %s on a.example.com (127.0.0.1), license %s, order %s deleted', $plugin->name, $license->license_code, $license->license_order_number))]);
    }

    #[Test]
    #[Group('license-admin')]
    public function show_filters_and_formats_installations(): void
    {
        $product = $this->createProduct(['name' => 'Installation Product']);
        $user = $this->createUser(['email' => 'installation-'.uniqid().'@example.test']);
        $license = $this->createLicense(['product_id' => $product->id, 'user_id' => $user->id]);
        $installation = $this->createInstallation([
            'license' => $license,
            'installation_domain' => 'search-install.example.com',
        ]);

        $response = $this->controller->show($this->moduleRequest([
            'search_query' => 'search-install.example.com',
            'perPage' => 5,
        ]));
        $json = $this->assertSuccessfulJson($response);
        $row = $json['data']['data'][0];

        $this->assertSame($installation->id, $row['id']);
        $this->assertSame($product->name, $row['product_title']);
        $this->assertSame($user->email, $row['client_email']);
    }

    #[Test]
    #[Group('license-admin')]
    public function edit_returns_installation_payload(): void
    {
        $installation = $this->createInstallation();

        $response = $this->controller->edit($installation->id);
        $json = $this->assertSuccessfulJson($response);

        $this->assertSame($installation->id, $json['data']['installation']['id']);
    }

    #[Test]
    #[Group('license-admin')]
    public function delete_installations_removes_single_record(): void
    {
        $installation = $this->createInstallation();

        $response = $this->controller->deleteInstallations($this->moduleRequest([
            'id' => $installation->id,
        ], 'POST'));
        $this->assertSuccessfulJson($response);

        $this->assertDatabaseMissing('installations', ['id' => $installation->id]);
    }

    #[Test]
    #[Group('license-admin')]
    public function remove_unwanted_installations_deletes_by_domain_path(): void
    {
        $installation = $this->createInstallation(['installation_domain' => 'remove-me.example.com']);

        $deleted = $this->controller->removeUnwantedInstallations($this->moduleRequest([
            'installation_path' => 'remove-me.example.com',
        ], 'POST'));

        $this->assertSame(1, $deleted);
        $this->assertSame(0, Installation::where('id', $installation->id)->count());
    }

    #[Test]
    #[Group('license-admin')]
    public function update_the_license_code_deletes_matching_installations(): void
    {
        $license = $this->createLicense();
        $this->createInstallation(['license' => $license]);

        $deleted = $this->controller->updateTheLicenseCode($this->moduleRequest([
            'old_license_code' => $license->license_code,
        ], 'POST'));

        $this->assertSame(1, $deleted);
        $this->assertSame(0, Installation::where('license_code', $license->license_code)->count());
    }

    #[Test]
    #[Group('license-admin')]
    public function show_sorts_by_product_name(): void
    {
        $domain = 'sorted-'.uniqid().'.example.com';
        foreach (['Bravo', 'Alpha', 'Charlie'] as $name) {
            $this->createInstallation(['license' => $this->createLicense(['product_id' => $this->createProduct(['name' => $name])->id]), 'installation_domain' => $domain]);
        }

        $rows = $this->jsonContent($this->controller->show($this->moduleRequest(['search-query' => $domain, 'sort-field' => 'product_title', 'sort-order' => 'asc'])))['data']['data'];
        $this->assertSame(['Alpha', 'Bravo', 'Charlie'], array_column($rows, 'product_title'));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function rows(array $filters): array
    {
        return $this->jsonContent($this->controller->show($this->moduleRequest($filters)))['data']['data'];
    }

    #[Test]
    #[Group('license-admin')]
    public function plugins_are_counted_on_their_products_row_and_deleted_with_it(): void
    {
        $license = $this->createLicense();
        $site = uniqid().'.example.com';
        $main = $this->createInstallation(['license' => $license, 'installation_domain' => $site]);
        $plugin = $this->createInstallation(['license' => $license, 'installation_domain' => $site, 'product_id' => $this->createProduct()->id]);
        $elsewhere = $this->createInstallation(['license' => $license, 'installation_domain' => 'other-'.$site, 'product_id' => $plugin->product_id]);

        $rows = $this->rows(['search-query' => $site]);
        $this->assertSame([$main->id], array_column($rows, 'id'));
        $this->assertSame(1, $rows[0]['plugins_count']);
        $this->assertCount(3, $this->rows(['search-query' => $site, 'plugins' => 1]));
        // Picking the plugin itself lists it.
        $this->assertCount(2, $this->rows(['search-query' => $site, 'product_id' => $plugin->product_id]));

        // A plugin goes alone, the product takes the plugins of its own site only.
        $this->controller->deleteInstallations($this->moduleRequest(['id' => $main->id], 'POST'));
        $this->assertDatabaseMissing('installations', ['id' => $main->id]);
        $this->assertDatabaseMissing('installations', ['id' => $plugin->id]);
        $this->assertDatabaseHas('installations', ['id' => $elsewhere->id]);

        $again = $this->createInstallation(['license' => $license, 'installation_domain' => 'other-'.$site]);
        $this->controller->deleteInstallations($this->moduleRequest(['id' => $elsewhere->id], 'POST'));
        $this->assertDatabaseMissing('installations', ['id' => $elsewhere->id]);
        $this->assertDatabaseHas('installations', ['id' => $again->id]);
    }

    #[Test]
    #[Group('license-admin')]
    public function the_list_filters_by_status_version_date_and_order_number(): void
    {
        $license = $this->createLicense(['license_order_number' => random_int(10 ** 9, 2 * 10 ** 9)]);
        $make = fn (string $name, array $values): int => $this->createInstallation(['license' => $license, 'installation_domain' => $name.'.example.com', ...$values])->id;
        $active = $make('a', ['last_check_in' => now(), 'version' => 'v2']);
        $inactive = $make('b', ['last_check_in' => now()->subYear(), 'version' => 'v1']);
        $never = $make('c', ['version' => null]);
        $blocked = $make('d', ['last_check_in' => now(), 'installation_status' => 0, 'version' => null]);
        ProductUpload::where('product_id', $license->product_id)->delete();
        $this->createVersion(Product::find($license->product_id), ['version' => 'v2']);

        $found = fn (array $filter): array => collect($this->rows(['search-query' => (string) $license->license_order_number, ...$filter]))->pluck('id')->sort()->values()->all();
        $this->assertSame([$active, $inactive, $never, $blocked], $found([]));
        $this->assertSame([$active], $found(['activity' => 'active']));
        $this->assertSame([$inactive, $never], $found(['activity' => 'inactive']));
        $this->assertSame([$blocked], $found(['activity' => 'blocked']));
        $this->assertSame([$active], $found(['version' => 'Latest']));
        $this->assertSame([$inactive], $found(['version' => 'Outdated']));
        $this->assertSame([$inactive], $found(['version' => 'v1']));
        $this->assertSame([$inactive], $found(['till' => now()->subMonth()->toDateString()]));
        $this->assertSame([$active, $blocked], $found(['from' => now()->subDay()->toDateString()]));
    }

    #[Test]
    #[Group('license-admin')]
    public function the_update_message_escapes_the_address(): void
    {
        $installation = $this->createInstallation(['installation_domain' => 'a.test/<img src=x>']);

        $json = $this->jsonContent($this->controller->installationUpdate($this->moduleRequest([
            'id' => $installation->id, 'installation_ip' => '127.0.0.1', 'installation_disable_ip' => 0, 'installation_status' => 1,
        ], 'POST')));

        $this->assertStringContainsString('a.test/&lt;img src=x&gt;', $json['page_message']);
        $this->assertStringNotContainsString('<img', $json['page_message']);
    }
}
