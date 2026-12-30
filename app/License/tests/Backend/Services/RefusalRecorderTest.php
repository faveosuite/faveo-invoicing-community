<?php

namespace App\License\tests\Backend\Services;

use App\License\Models\License;
use App\License\Models\LicenseReport;
use App\License\Services\RefusalRecorder;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class RefusalRecorderTest extends LicenseTestCase
{
    #[Test]
    #[Group('license-callbacks')]
    public function it_keeps_what_was_sent_beside_what_we_have(): void
    {
        $license = $this->createLicense(['license_domain' => 'old.test']);

        $report = $this->refuse('notification_invalid_domain', $license, ['root_url' => 'https://www.new.test/help/']);

        $this->assertSame(['invalid_domain', 'new.test/help', $license->user_id], [$report->reason, $report->domain, $report->user_id]);
        $this->assertSame('https://www.new.test/help/', $report->details['sent']['root_url']);
        $this->assertSame('old.test', $report->details['expected']['license_domain']);
    }

    #[Test]
    #[Group('license-callbacks')]
    public function the_same_refusal_on_one_day_is_one_row_with_a_count(): void
    {
        $license = $this->createLicense();
        $this->refuse('notification_license_expired', $license);
        $report = $this->refuse('notification_license_expired', $license);

        $this->assertSame(2, $report->attempts);
        $this->assertSame(1, LicenseReport::where('license_code', $license->license_code)->count());
    }

    #[Test]
    #[Group('license-callbacks')]
    public function an_incomplete_request_names_the_fields_and_never_stores_secrets(): void
    {
        $license = $this->createLicense();
        $report = $this->refuse('notification_unknown_error', $license, [
            'root_url' => 'not a url', 'installation_hash' => 'secret-hash', 'license_signature' => 'secret-sign', 'product_key' => 'secret-key',
        ]);

        $this->assertSame('bad_request', $report->reason);
        $this->assertSame(['root_url', 'installation_hash'], $report->details['problems']);
        $this->assertStringNotContainsString('secret-', (string) $report->getRawOriginal('details'));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function a_signature_made_for_yesterday_blames_the_clients_clock(): void
    {
        $license = $this->createLicense();
        $url = 'https://example.test';
        $ips = gethostbynamel((string) parse_url(url('/'), PHP_URL_HOST));
        if (! $ips) {
            $this->markTestSkipped('This machine cannot resolve its own app URL.');
        }
        $sign = fn (string $day): string => hash('sha256', $day.$url.$license->license_code.$license->product_id.implode('', $ips));

        $report = $this->refuse('notification_invalid_signature', $license, ['root_url' => $url, 'license_signature' => $sign(gmdate('Y-m-d', strtotime('-1 day')))]);
        $this->assertSame('client_clock', $report->details['note']);

        $report = $this->refuse('notification_invalid_signature', $license, ['root_url' => $url, 'license_signature' => 'wrong']);
        $this->assertSame('signature_mismatch', $report->details['note']);
    }

    #[Test]
    #[Group('license-callbacks')]
    public function not_activated_lists_the_installations_the_license_does_have(): void
    {
        $license = $this->createLicense();
        $this->createInstallation(['license' => $license, 'installation_domain' => 'other.test', 'installation_ip' => '9.9.9.9']);

        $report = $this->refuse('notification_installation_not_found', $license, ['root_url' => 'https://example.test']);

        $this->assertSame('other.test', $report->details['installations'][0]['domain']);
        $this->assertFalse($report->details['installations'][0]['same_key']);
    }

    #[Test]
    #[Group('license-callbacks')]
    public function an_unknown_product_id_is_kept_without_breaking(): void
    {
        $code = 'UNKNOWN'.strtoupper(uniqid());
        $this->moduleRequest(['product_id' => 99999999, 'license_code' => $code], 'POST');
        resolve(RefusalRecorder::class)->record('notification_product_not_found', product: null, license: null);

        $report = LicenseReport::where('license_code', $code)->sole();
        $this->assertNull($report->product_id);
        $this->assertSame('99999999', $report->details['sent']['product_id']);
    }

    private function refuse(string $case, License $license, array $request = []): LicenseReport
    {
        $this->moduleRequest($request + ['product_id' => $license->product_id, 'license_code' => $license->license_code], 'POST');
        resolve(RefusalRecorder::class)->record($case, $license->product, $license);

        return LicenseReport::where('license_code', $license->license_code)->latest('id')->firstOrFail();
    }
}
