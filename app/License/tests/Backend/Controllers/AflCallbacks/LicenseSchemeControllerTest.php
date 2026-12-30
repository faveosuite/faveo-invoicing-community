<?php

namespace App\License\tests\Backend\Controllers\AflCallbacks;

use App\License\Controllers\AflCallbacks\LicenseSchemeController;
use App\License\Helpers\LicenseValidator;
use App\License\Models\LicenseScheme;
use App\License\Services\BannedHostService;
use App\License\tests\Backend\LicenseTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class LicenseSchemeControllerTest extends LicenseTestCase
{
    #[Test]
    #[Group('license-callbacks')]
    public function license_scheme_returns_scheme_when_installation_exists(): void
    {
        $product = $this->createProduct();
        $license = $this->createLicense(['product_id' => $product->id]);
        $installationHash = 'scheme-hash';
        $this->createInstallation([
            'license' => $license,
            'installation_domain' => 'example.com/helpdesk',
            'installation_hash' => $installationHash,
        ]);
        LicenseScheme::query()->delete();
        LicenseScheme::unguarded(fn () => LicenseScheme::create([
            'id' => 1,
            'scheme_query' => 'select 1',
            'scheme_status' => 1,
        ]));

        $validator = Mockery::mock(LicenseValidator::class);
        $validator->shouldReceive('resolveIp')->once()->andReturn('127.0.0.1');
        $validator->shouldReceive('isValidLicenseRequest')->once()->andReturn(true);
        $validator->shouldReceive('validateInstallationHash')->once()->andReturn(true);
        $validator->shouldReceive('verifyScriptSignature')->once()->andReturn(true);
        $validator->shouldReceive('isBanned')->once()->andReturn(false);
        $validator->shouldReceive('validateProduct')->once()->andReturn($product);
        $validator->shouldReceive('findLicense')->once()->andReturn($license);
        $validator->shouldReceive('validateLicense')->once()->andReturn(['valid' => true, 'license' => $license]);

        $response = new LicenseSchemeController($validator, new BannedHostService)->licenseScheme($this->moduleRequest([
            'product_id' => $product->id,
            'root_url' => 'https://example.com/helpdesk',
            'client_email' => 'client@example.com',
            'license_code' => $license->license_code,
            'installation_hash' => $installationHash,
            'license_signature' => 'signature',
            'client_id' => $license->user_id,
        ], 'POST'));

        $this->assertSame('notification_license_ok', $response->headers->get('notification_case'));
        $data = json_decode((string) $response->headers->get('notification_data'), associative: true);
        $this->assertSame('select 1', $data['scheme_query']);
    }

    /** Real license rules and database; only the signature, which needs DNS, is given. */
    private function scheme(\App\License\Models\License $license, bool $signed = true, ?string $code = null): \Symfony\Component\HttpFoundation\Response
    {
        $validator = Mockery::mock(LicenseValidator::class)->makePartial();
        $validator->shouldReceive('verifyScriptSignature')->andReturn($signed);
        $code ??= $license->license_code;

        return new LicenseSchemeController($validator, new BannedHostService)->licenseScheme($this->moduleRequest([
            'product_id' => $license->product_id, 'root_url' => 'https://example.com/helpdesk', 'client_email' => 'client@example.com',
            'license_code' => $code, 'installation_hash' => $this->hashFor($code), 'license_signature' => 'x',
        ], 'POST'));
    }

    private function hashFor(string $code): string
    {
        return hash('sha256', 'https://example.com/helpdeskclient@example.com'.$code);
    }

    /** A license installed at example.com/helpdesk that gets the scheme unless something refuses it. */
    private function installedLicense(array $attributes = []): \App\License\Models\License
    {
        LicenseScheme::query()->delete();
        LicenseScheme::unguarded(fn () => LicenseScheme::create(['id' => 1, 'scheme_query' => 'select 1', 'scheme_status' => 1]));
        $license = $this->createLicense(['license_ip' => null, 'license_domain' => null, ...$attributes]);
        $this->createInstallation(['license' => $license, 'installation_domain' => 'example.com/helpdesk', 'installation_hash' => $this->hashFor($license->license_code)]);

        return $license;
    }

    private function assertRefused(string $case, \Symfony\Component\HttpFoundation\Response $response): void
    {
        $this->assertSame($case, $response->headers->get('notification_case'));
        $this->assertStringNotContainsString('scheme_query', (string) $response->headers->get('notification_data').$response->getContent());
    }

    #[Test]
    #[Group('license-callbacks')]
    public function a_banned_host_gets_no_scheme(): void
    {
        $license = $this->installedLicense();
        \App\License\Models\LicenseBannedHost::create(['banned_host_ip' => '127.0.0.1']);

        $this->assertRefused('notification_host_banned', $this->scheme($license));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function a_request_without_a_valid_signature_gets_no_scheme(): void
    {
        $this->assertRefused('notification_invalid_signature', $this->scheme($this->installedLicense(), signed: false));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function an_expired_license_gets_no_scheme(): void
    {
        $license = $this->installedLicense(['license_expire_date' => now()->subDays(2)->format('Y-m-d')]);

        $this->assertRefused('notification_license_expired', $this->scheme($license));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function a_license_not_installed_here_gets_no_scheme(): void
    {
        $license = $this->installedLicense();
        \App\License\Models\Installation::where('license_code', $license->license_code)->delete();

        $this->assertRefused('notification_installation_not_found', $this->scheme($license));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function an_install_with_its_old_code_works_after_a_change_of_agents_unless_blocked(): void
    {
        $prefix = strtoupper(\Illuminate\Support\Str::random(12));
        $license = $this->installedLicense(['license_code' => $prefix.'0005']);
        resolve(\App\License\Services\LicenseService::class)->updateLicenseCode($prefix.'0005', $prefix.'0007');

        $this->assertSame('notification_license_ok', $this->scheme($license, code: $prefix.'0005')->headers->get('notification_case'));
        $this->assertDatabaseHas('license_callbacks', ['license_code' => $prefix.'0007']);

        \App\License\Models\Installation::where('license_code', $prefix.'0007')->update(['installation_status' => 0]);
        $this->assertRefused('notification_installation_not_found', $this->scheme($license, code: $prefix.'0005'));
    }
}
