<?php

namespace App\License\tests\Backend\Controllers\Admin;

use App\License\Models\LicenseCallback;
use App\License\Models\Installation;
use App\License\Controllers\Admin\LicenseLogController;
use App\License\Models\LicenseReport;
use App\License\Models\VersionCallback;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class LicenseLogControllerTest extends LicenseTestCase
{
    #[Test]
    #[Group('license-admin')]
    public function check_ins_are_found_by_customer_email_and_link_to_the_license(): void
    {
        $user = $this->createUser(['email' => 'logs-'.uniqid().'@example.test']);
        $license = $this->createLicense(['user_id' => $user->id]);
        $callback = $this->createLicenseCallback(['license' => $license]);
        $this->createLicenseCallback();
        $this->createLicenseCallback(['license' => $license, 'callback_status' => 0]); // old failed row: not shown

        $rows = $this->rows('checkIns', ['search-query' => $user->email]);

        $this->assertSame([$callback->id], array_column($rows, 'id'));
        $this->assertSame($license->id, $rows[0]['license_id']);
        $this->assertSame($user->email, $rows[0]['customer']);
    }

    #[Test]
    #[Group('license-admin')]
    public function refused_filters_by_reason_and_leaves_out_old_admin_reports(): void
    {
        $code = 'LOG'.strtoupper(uniqid());
        $this->report(['license_code' => $code, 'reason' => 'invalid_ip']);
        $wanted = $this->report(['license_code' => $code, 'reason' => 'invalid_domain', 'attempts' => 4, 'details' => ['sent' => ['ip' => '1.1.1.1']]]);
        $this->report(['report_text' => 'Deleted 1 '.$code, 'report_system' => 1]);

        $this->assertCount(2, $this->rows('refused', ['search-query' => $code]));
        $rows = $this->rows('refused', ['search-query' => $code, 'reason' => 'invalid_domain']);
        $this->assertSame([$wanted->id], array_column($rows, 'id'));
        $this->assertSame(4, $rows[0]['attempts']);
        $this->assertSame('1.1.1.1', $rows[0]['details']['sent']['ip']);
    }

    #[Test]
    #[Group('license-admin')]
    public function downloads_filter_by_type_and_day_and_show_the_path(): void
    {
        $license = $this->createLicense();
        $version = $this->createVersion($license->product);
        $path = '/var/www/'.uniqid();
        foreach ([['1', now(), 1], ['2', now(), 1], ['2', now(), 0], ['2', now()->subDays(3), 1]] as [$type, $date, $status]) {
            VersionCallback::create(['product_id' => $license->product_id, 'version_id' => $version->id, 'license_code' => $license->license_code,
                'callback_type' => $type, 'callback_ip' => '8.8.8.8', 'callback_path' => $path, 'callback_date_time' => $date, 'callback_status' => $status]);
        }

        $rows = $this->rows('downloads', ['search-query' => $path, 'type' => 'download', 'from' => today()->toDateString()]);

        $this->assertCount(1, $rows);
        $this->assertSame([$path, $version->version, $license->id], [$rows[0]['path'], $rows[0]['version'], $rows[0]['license_id']]);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $tab, array $query): array
    {
        return $this->assertSuccessfulJson(resolve(LicenseLogController::class)->{$tab}($this->moduleRequest($query)))['data']['data'];
    }

    private function report(array $attributes): LicenseReport
    {
        return LicenseReport::create($attributes + ['report_date_time' => now(), 'report_text' => 'x', 'report_system' => 0, 'report_status' => 0]);
    }

    #[Test]
    #[Group('license-admin')]
    public function an_installations_checks_are_one_timeline(): void
    {
        $site = uniqid().'.example.com';
        $main = $this->createInstallation(['installation_domain' => $site]);
        $sms = $this->createInstallation(['license' => $main->license, 'installation_domain' => $site, 'product_id' => $this->createProduct()->id]);
        $check = fn (Installation $of, string $date, string $domain): LicenseCallback => $this->createLicenseCallback(['license' => $main->license, 'product_id' => $of->product_id, 'callback_domain' => $domain, 'callback_date_time' => $date]);
        $check($main, '2026-01-01 10:00:00', $site);
        $check($sms, '2026-01-02 10:00:00', $site);
        $check($main, '2026-01-04 10:00:00', 'other-'.$site);
        LicenseReport::create(['license_code' => $main->license_code, 'product_id' => $main->product_id, 'domain' => $site, 'ip' => '9.9.9.9', 'reason' => 'license_expired',
            'report_text' => 'expired', 'report_date_time' => '2026-01-03 10:00:00', 'report_status' => 0, 'attempts' => 2]);

        $rows = fn (Installation $of, array $query = []): array => $this->jsonContent(resolve(LicenseLogController::class)->ofInstallation($this->moduleRequest($query), $of->id))['data']['data'];
        $days = fn (array $rows): array => array_map(fn (array $row): string => substr((string) $row['date'], 0, 10), $rows);

        $all = $rows($main);
        $this->assertSame(['2026-01-03', '2026-01-02', '2026-01-01'], $days($all));
        $this->assertSame([false, true, true], array_column($all, 'approved'));
        $this->assertSame([__('message.refusals.license_expired.title'), 2], [$all[0]['explanation']['title'], $all[0]['attempts']]);
        $this->assertNull($all[1]['explanation']);

        $this->assertSame(['2026-01-03'], $days($rows($main, ['result' => 'refused'])));
        $this->assertSame(['2026-01-02'], $days($rows($main, ['by' => 'plugins'])));
        $this->assertSame(['2026-01-01', '2026-01-03'], $days($rows($main, ['by' => 'product', 'sort-order' => 'asc'])));
        $this->assertSame(['2026-01-02'], $days($rows($sms)));
    }
}
