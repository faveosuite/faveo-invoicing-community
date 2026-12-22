<?php

namespace App\License\tests\Backend\Controllers\Admin\Views;

use App\License\Controllers\Admin\LicenseLogController;
use App\License\Controllers\Admin\Views\LicenseViewController;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class LicenseViewControllerTest extends LicenseTestCase
{
    private LicenseViewController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new LicenseViewController;
    }

    #[Test]
    #[Group('license-admin')]
    public function get_license_details_returns_counts_and_related_names(): void
    {
        $product = $this->createProduct(['name' => 'Detail Product']);
        $user = $this->createUser(['email' => 'detail-'.uniqid().'@example.test']);
        $license = $this->createLicense(['product_id' => $product->id, 'user_id' => $user->id]);
        $this->createInstallation(['license' => $license]);
        $this->createLicenseCallback(['license' => $license]);

        $response = $this->controller->getLicenseDetails($license->id);
        $json = $this->assertSuccessfulJson($response);

        $this->assertSame($license->id, $json['data']['id']);
        $this->assertSame($product->name, $json['data']['product_title']);
        $this->assertSame($user->email, $json['data']['client_email']);
        $this->assertSame(1, $json['data']['installation_counts']);
        $this->assertSame(1, $json['data']['call_backs_count']);
    }

    #[Test]
    #[Group('license-admin')]
    public function get_license_details_counts_only_the_licenses_own_product(): void
    {
        $license = $this->createLicense();
        $this->createInstallation(['license' => $license]);
        // An add-on installed under the same code counts against the add-on, not this license.
        $this->createInstallation(['license' => $license, 'product_id' => $this->createProduct()->id]);

        $json = $this->assertSuccessfulJson($this->controller->getLicenseDetails($license->id));

        $this->assertSame(1, $json['data']['installation_counts']);
    }

    #[Test]
    #[Group('license-admin')]
    public function get_license_installations_returns_installations_for_license(): void
    {
        $license = $this->createLicense();
        $installation = $this->createInstallation([
            'license' => $license,
            'installation_domain' => 'license-install-detail.example.com',
        ]);

        $response = $this->controller->getLicenseInstallations($this->moduleRequest([
            'search_query' => 'license-install-detail.example.com',
        ]), $license->id);
        $json = $this->assertSuccessfulJson($response);

        $this->assertSame($installation->id, $json['data']['data'][0]['id']);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function rows(string $method, int $id, array $query = []): array
    {
        return $this->jsonContent(resolve(LicenseViewController::class)->{$method}($this->moduleRequest($query), $id))['data']['data'];
    }

    #[Test]
    #[Group('license-admin')]
    public function installations_show_one_row_per_site_with_its_plugins(): void
    {
        $license = $this->createLicense();
        $old = ['license' => $license, 'installation_domain' => 'a.example.com', 'last_check_in' => now()->subDays(3)];
        $this->createInstallation($old);
        $moved = $this->createInstallation(['installation_ip' => '10.0.0.9', 'last_check_in' => now()] + $old); // same domain, new IP
        $this->createInstallation(['product_id' => $this->createProduct()->id] + $old);
        // Without a customer it still belongs to the license.
        $other = $this->createInstallation(['license' => $license, 'installation_domain' => 'b.example.com', 'user_id' => null, 'last_check_in' => now()->subDay()]);

        $rows = $this->rows('getLicenseInstallations', $license->id);
        $this->assertSame([$moved->id, $other->id], array_column($rows, 'id'));
        $this->assertSame([1, 0], array_column($rows, 'plugins_count'));
        $this->assertSame([$other->id], array_column($this->rows('getLicenseInstallations', $license->id, ['search-query' => 'B.example']), 'id'));
        $this->assertSame(2, $this->jsonContent($this->controller->getLicenseDetails($license->id))['data']['installation_counts']);
    }

    #[Test]
    #[Group('license-admin')]
    public function past_installations_leave_out_the_sites_in_use(): void
    {
        $license = $this->createLicense();
        $this->createInstallation(['license' => $license, 'installation_domain' => 'now.example.com']);
        $this->createInstallationLog(['license' => $license, 'installation_domain' => 'now.example.com', 'installation_ip' => '10.0.0.1']);
        $older = $this->createInstallationLog(['license' => $license, 'installation_domain' => 'a.example.com', 'installation_last_active_date' => now()->subYear()]);
        $newer = $this->createInstallationLog(['license' => $license, 'installation_domain' => 'b.example.com', 'installation_last_active_date' => now()->subMonth()]);
        $this->createInstallationLog(['license' => $this->createLicense(), 'installation_domain' => 'c.example.com']);

        $this->assertSame([$newer->id, $older->id], array_column($this->rows('getPastInstallations', $license->id), 'id'));
        $sorted = $this->rows('getPastInstallations', $license->id, ['sort-field' => 'installation_domain', 'sort-order' => 'asc']);
        $this->assertSame([$older->id, $newer->id], array_column($sorted, 'id'));
    }

    #[Test]
    #[Group('license-admin')]
    public function a_missing_license_is_not_found(): void
    {
        $this->assertErrorJson(resolve(LicenseViewController::class)->getLicenseDetails(99999999), 404);
    }

    #[Test]
    #[Group('license-admin')]
    public function old_failed_checks_are_neither_listed_nor_counted(): void
    {
        $license = $this->createLicense();
        $this->createLicenseCallback(['license' => $license, 'callback_date_time' => '2026-01-01 10:00:00']);
        $this->createLicenseCallback(['license' => $license, 'callback_date_time' => '2026-02-01 10:00:00', 'callback_status' => 0]);

        $controller = resolve(LicenseViewController::class);
        $rows = $this->jsonContent(resolve(LicenseLogController::class)->ofLicense($this->moduleRequest(), $license->id))['data']['data'];
        $data = $this->jsonContent($controller->getLicenseDetails($license->id))['data'];

        $this->assertSame([true], array_column($rows, 'approved'));
        $this->assertStringStartsWith('2026-01-01', $rows[0]['date']);
        $this->assertSame([1, '2026-01-01 10:00:00'], [$data['call_backs_count'], $data['latest_call_backs']]);
    }
}
