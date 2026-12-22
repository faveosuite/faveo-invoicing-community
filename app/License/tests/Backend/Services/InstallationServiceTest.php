<?php

namespace App\License\tests\Backend\Services;

use App\License\Models\Installation;
use App\License\Models\InstallationLog;
use App\License\Services\InstallationService;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class InstallationServiceTest extends LicenseTestCase
{
    private InstallationService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new InstallationService;
    }

    #[Test]
    #[Group('license-service')]
    public function register_creates_and_updates_matching_installation(): void
    {
        $license = $this->createLicense();

        $installation = $this->service->register([
            'product_id' => $license->product_id,
            'user_id' => $license->user_id,
            'license_code' => $license->license_code,
            'installation_ip' => '10.0.0.1',
            'installation_domain' => 'service-install.test',
            'installation_hash' => 'hash-one',
        ]);
        $updated = $this->service->register([
            'product_id' => $license->product_id,
            'user_id' => $license->user_id,
            'license_code' => $license->license_code,
            'installation_ip' => '10.0.0.1',
            'installation_domain' => 'service-install.test',
            'installation_hash' => 'hash-two',
            'installation_status' => 0,
        ]);

        $this->assertSame($installation->id, $updated->id);
        $this->assertSame('hash-two', $updated->installation_hash);
        $this->assertSame(0, (int) $updated->installation_status);
        $this->assertSame(1, Installation::where('license_code', $license->license_code)->count());
    }

    #[Test]
    #[Group('license-service')]
    public function update_logs_uses_expected_payload_and_domain_normalization(): void
    {
        $license = $this->createLicense();
        $this->createInstallationLog([
            'license' => $license,
            'version_number' => '1.0.0',
            'installation_domain' => 'example.test/path',
            'installation_last_active_date' => now()->subDay(),
        ]);
        $this->createInstallationLog([
            'license' => $license,
            'version_number' => '2.0.0',
            'installation_domain' => 'new-log.test',
            'installation_last_active_date' => now(),
        ]);

        $this->moduleRequest();
        $updated = $this->service->updateLogs([
            'license_code' => $license->license_code,
            'root_url' => 'https://www.example.test/path',
            'version_number' => '3.0.0',
        ]);

        $this->assertSame(1, $updated['api_action_success']);
        $this->assertSame('Installation Logs updated successfully', $updated['page_message']);
        $this->assertDatabaseHas('installation_logs', [
            'license_code' => $license->license_code,
            'installation_domain' => 'example.test/path',
            'version_number' => '3.0.0',
            'installation_ip' => '127.0.0.1',
            'installation_status' => 1,
        ]);
        $this->assertSame(2, InstallationLog::where('license_code', $license->license_code)->count());
    }

    #[Test]
    #[Group('license-service')]
    public function installation_getters_return_license_and_product_filtered_data(): void
    {
        $product = $this->createProduct();
        $otherProduct = $this->createProduct();
        $license = $this->createLicense(['product_id' => $product->id]);
        $matching = $this->createInstallation([
            'license' => $license,
            'product_id' => $product->id,
            'installation_domain' => 'matching-install.test',
            'installation_ip' => '10.0.0.5',
            'installation_date' => '2026-04-21',
            'installation_status' => 1,
        ]);
        $this->createInstallation([
            'license' => $license,
            'product_id' => $otherProduct->id,
            'installation_domain' => 'other-install.test',
        ]);

        $byLicense = $this->service->getByLicenseCode($license->license_code);
        $details = $this->service->getInstallationsByProduct($license->license_code, $product->id);

        $this->assertTrue($byLicense->contains('id', $matching->id));
        $this->assertSame(['matching-install.test'], $details['installed_path']);
        $this->assertSame(['10.0.0.5'], $details['installed_ip']);
        $this->assertSame([1], array_map(intval(...), $details['installation_status']));
    }

    #[Test]
    #[Group('license-service')]
    public function a_new_ip_keeps_a_real_domains_installation_but_not_a_private_ones(): void
    {
        $license = $this->createLicense();
        $register = fn (string $domain, string $ip): Installation => $this->service->register([
            'product_id' => $license->product_id, 'user_id' => $license->user_id, 'license_code' => $license->license_code,
            'installation_ip' => $ip, 'installation_domain' => $domain, 'installation_hash' => 'hash',
        ]);

        $first = $register('support.acme.com/help', '10.0.0.1');
        $moved = $register('support.acme.com/help', '10.0.0.2');
        $this->assertSame([$first->id, '10.0.0.2'], [$moved->id, $moved->installation_ip]);

        // Every computer has a localhost, so another IP is another installation.
        foreach (['faveo.localhost/public', 'localhost/faveo', '192.168.1.5/faveo', 'helpdesk.local'] as $private) {
            $this->assertNotSame($register($private, '10.0.0.1')->id, $register($private, '10.0.0.2')->id, $private);
        }
    }

    #[Test]
    #[Group('license-service')]
    public function a_plugins_check_in_keeps_the_known_version_in_the_history(): void
    {
        $license = $this->createLicense();
        $this->moduleRequest();
        foreach (['9.5.0', null] as $version) {
            $this->service->updateLogs(['license_code' => $license->license_code, 'root_url' => 'https://a.acme.com/help', 'version_number' => $version]);
        }

        $this->assertSame(['9.5.0'], InstallationLog::where('license_code', $license->license_code)->pluck('version_number')->all());
    }

    #[Test]
    #[Group('license-service')]
    public function activity_follows_the_days_the_admin_chose(): void
    {
        $install = $this->createInstallation(['last_check_in' => now()->subDays(10)]);
        $this->assertSame('inactive', $install->activity()); // 7 days unless changed

        \App\Model\Common\Setting::query()->update(['installation_inactive_days' => 30]);
        \Illuminate\Support\Facades\Cache::forget(Installation::INACTIVE_DAYS);
        $this->assertSame('active', $install->activity());

        $this->assertSame('blocked', $install->fill(['installation_status' => 0])->activity());
        $this->assertSame('inactive', $install->fill(['installation_status' => 1, 'last_check_in' => null])->activity());
    }

    #[Test]
    #[Group('license-service')]
    public function repeats_of_a_real_domain_count_as_one_place(): void
    {
        $license = $this->createLicense();
        $row = fn (string $domain, string $ip, array $more = []): Installation => $this->createInstallation(['license' => $license, 'installation_domain' => $domain, 'installation_ip' => $ip] + $more);
        $row('a.acme.com', '10.0.0.1', ['last_check_in' => now()->subYear()]);
        $seen = $row('a.acme.com', '10.0.0.2', ['last_check_in' => now()]);
        $blocked = $row('b.acme.com', '10.0.0.1', ['installation_status' => 0]);
        $row('b.acme.com', '10.0.0.2', ['last_check_in' => now()->subDay()]);
        $local = [$row('localhost', '10.0.0.1')->id, $row('localhost', '10.0.0.2')->id]; // two computers

        $kept = Installation::onePerPlace(Installation::where('license_code', $license->license_code)->get())->pluck('id');

        $this->assertEqualsCanonicalizing([$seen->id, $blocked->id, ...$local], $kept->all());
        $this->assertSame($seen->id, $kept->first());
    }

    #[Test]
    #[Group('license-service')]
    public function a_reset_can_leave_blocked_installations(): void
    {
        $license = $this->createLicense();
        $this->createInstallation(['license' => $license, 'installation_domain' => 'a.acme.com']);
        $blocked = $this->createInstallation(['license' => $license, 'installation_domain' => 'b.acme.com', 'installation_status' => 0]);

        $this->service->deleteByLicenseCode($license->license_code, keepBlocked: true);

        $this->assertSame([$blocked->id], Installation::where('license_code', $license->license_code)->pluck('id')->all());
    }
}
