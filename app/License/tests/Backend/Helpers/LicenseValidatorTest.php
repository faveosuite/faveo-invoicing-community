<?php

namespace App\License\tests\Backend\Helpers;

use App\License\Helpers\LicenseValidator;
use App\License\Models\License;
use App\License\tests\Backend\LicenseTestCase;
use App\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class LicenseValidatorTest extends LicenseTestCase
{
    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_rejects_ip_based_root_url_when_require_domain_is_enabled(): void
    {
        $license = $this->createLicense([
            'license_ip' => null,
            'license_domain' => null,
            'license_require_domain' => 1,
        ]);

        $result = new LicenseValidator()->validateLicense($license, $license->product_id, 'client@example.com', '127.0.0.1', 'http://127.0.0.1/app');

        $this->assertFalse($result['valid']);
        $this->assertSame('domain_required', $result['error']);
    }

    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_allows_ip_based_root_url_when_require_domain_is_disabled(): void
    {
        $license = $this->createLicense([
            'license_ip' => null,
            'license_domain' => null,
            'license_require_domain' => 0,
        ]);

        $result = new LicenseValidator()->validateLicense($license, $license->product_id, 'client@example.com', '127.0.0.1', 'http://127.0.0.1/app');

        $this->assertTrue($result['valid']);
    }

    /** No IP/domain restrictions unless a test sets them. */
    private function openLicense(array $attributes = []): License
    {
        return $this->createLicense($attributes + ['license_ip' => null, 'license_domain' => null, 'license_require_domain' => 0]);
    }

    private function check(?License $license, string $ip = '127.0.0.1', string $rootUrl = 'https://example.test/app', ?string $email = null, ?int $productId = null): array
    {
        return new LicenseValidator()->validateLicense($license, $productId ?? $license->product_id, $email, $ip, $rootUrl);
    }

    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_without_license_or_email_is_not_found(): void
    {
        $this->assertSame(['valid' => false, 'error' => 'license_not_found'], $this->check(license: null, productId: 1));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_falls_back_to_the_clients_active_license_by_email(): void
    {
        $license = $this->openLicense();
        $user = User::find($license->user_id);
        $user->update(['active' => 1]);

        $result = $this->check(license: null, email: $user->email, productId: $license->product_id);

        $this->assertTrue($result['valid']);
        $this->assertSame($license->id, $result['license']->id);
    }

    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_rejects_suspended_and_cancelled_licenses(): void
    {
        $this->assertSame(['valid' => false, 'error' => 'license_suspended'], $this->check($this->openLicense(['license_status' => 2])));

        $cancelled = $this->openLicense(['license_status' => 0, 'license_cancel_date' => '2024-05-01']);
        $this->assertSame(['valid' => false, 'error' => 'license_cancelled', 'data' => ['cancel_date' => $cancelled->license_cancel_date]], $this->check($cancelled));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_rejects_expired_but_ignores_malformed_expiry(): void
    {
        $expired = $this->openLicense(['license_expire_date' => '2001-01-01']);
        $this->assertSame(['valid' => false, 'error' => 'license_expired', 'data' => ['expire_date' => '2001-01-01']], $this->check($expired));

        $this->assertTrue($this->check($this->openLicense(['license_expire_date' => 'not-a-date']))['valid']);
    }

    #[Test]
    #[Group('license-callbacks')]
    public function is_past_date_reads_stored_datetimes_and_treats_empty_as_never(): void
    {
        $validator = new LicenseValidator;

        // Stored values carry a time: the bug was that this format skipped the expiry check.
        $this->assertTrue($validator->isPastDate(now()->subDay()->format('Y-m-d').' 00:00:00'));
        $this->assertFalse($validator->isPastDate(now()->format('Y-m-d').' 00:00:00')); // valid on its last day
        $this->assertFalse($validator->isPastDate(now()->addDay()->format('Y-m-d').' 00:00:00'));
        $this->assertTrue($validator->isPastDate('2001-01-01'));

        foreach ([null, '', '0000-00-00 00:00:00', 'not-a-date'] as $never) {
            $this->assertFalse($validator->isPastDate($never), var_export($never, return: true));
        }
    }

    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_rejects_a_saved_license_whose_expiry_day_has_passed(): void
    {
        // Re-read, so the expiry comes back from the DB as "Y-m-d 00:00:00", as in production.
        $license = $this->openLicense(['license_expire_date' => now()->subDay()->toDateString()])->fresh();

        $this->assertSame('license_expired', $this->check($license)['error'] ?? null);
    }

    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_checks_comma_separated_ips(): void
    {
        $license = $this->openLicense(['license_ip' => '10.0.0.1, 127.0.0.1']);

        $this->assertTrue($this->check($license, ip: '127.0.0.1')['valid']);
        $this->assertSame(['valid' => false, 'error' => 'invalid_ip', 'data' => ['ip' => '10.0.0.2']], $this->check($license, ip: '10.0.0.2'));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_checks_comma_separated_domains_case_insensitively(): void
    {
        $license = $this->openLicense(['license_domain' => 'other.test, Example.test']);

        $this->assertTrue($this->check($license, rootUrl: 'https://EXAMPLE.test/app')['valid']);
        $this->assertSame(['valid' => false, 'error' => 'invalid_domain', 'data' => ['domain' => 'https://nope.test']], $this->check($license, rootUrl: 'https://nope.test'));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function validate_license_require_domain_needs_a_valid_url_with_resolving_host(): void
    {
        $license = $this->openLicense(['license_require_domain' => 1]);

        // localhost resolves without network access.
        $this->assertTrue($this->check($license, rootUrl: 'http://localhost/app')['valid']);
        $this->assertSame(['valid' => false, 'error' => 'domain_required', 'data' => ['domain' => 'not a url']], $this->check($license, rootUrl: 'not a url'));
    }

    #[Test]
    public function the_domain_must_be_the_licensed_host_or_its_subdomain_under_its_path(): void
    {
        foreach ([
            ['https://acme.com', 'acme.com', true],
            ['https://www.acme.com/', 'acme.com', true],
            ['https://acme.com/support/public', 'acme.com/support', true],
            ['https://evil.com/acme.com', 'acme.com', false],
            ['https://acme.com.evil.com', 'acme.com', false],
            ['https://notacme.com', 'acme.com', false],
            ['https://acme.com/supportx', 'acme.com/support', false],
        ] as [$url, $domain, $expected]) {
            $this->assertSame($expected, LicenseValidator::domainMatches($url, $domain), "$url ~ $domain");
        }
    }

    #[Test]
    #[Group('license-callbacks')]
    public function a_wrong_code_never_falls_back_to_the_customers_email(): void
    {
        $user = User::factory()->create(['email' => 'owner-'.uniqid().'@example.test', 'active' => 1]);
        $license = $this->openLicense(['user_id' => $user->id, 'license_status' => 1]);
        $validator = new LicenseValidator();

        $this->assertNull($validator->findLicense('WRONGCODE0000000', $user->email, $license->product_id));
        $this->assertSame($license->id, $validator->findLicense(null, $user->email, $license->product_id)?->id, 'old clients with no code still work');

        \App\License\Models\LicenseOption::setValue('allow_email_lookup', '0');
        $this->assertNull($validator->findLicense(null, $user->email, $license->product_id), 'switched off once old clients are gone');
    }

    #[Test]
    #[Group('license-callbacks')]
    public function a_banned_caller_stays_banned_when_it_claims_to_be_the_cloud(): void
    {
        \App\License\Models\LicenseBannedHost::create(['banned_host_ip' => '203.0.113.9']);
        $this->app->instance('request', \Illuminate\Http\Request::create('/api/licenseVerify', 'POST', ['is_cloud' => 1], server: ['REMOTE_ADDR' => '203.0.113.9']));
        $validator = new LicenseValidator();

        $ip = $validator->resolveIp(request());
        $this->assertSame('138.197.237.160', $ip); // still matched as the cloud
        $this->assertTrue($validator->isBanned($ip));
    }

    #[Test]
    #[Group('license-callbacks')]
    public function the_code_from_before_a_change_of_agents_still_finds_its_license(): void
    {
        $prefix = strtoupper(\Illuminate\Support\Str::random(12));
        $license = $this->openLicense(['license_code' => $prefix.'0007']);
        $find = fn (string $code): ?License => new LicenseValidator()->findLicense($code, null, $license->product_id);

        $this->assertSame($prefix.'0007', $find($prefix.'0005')?->license_code, 'the answer has the agents of now');
        $this->assertNull($find($prefix.'ABCD'));
        $this->assertNull($find($prefix));
        $this->assertNull($find(substr($prefix, 0, 11).'_0005'));

        $this->openLicense(['license_code' => $prefix.'0009']); // two licenses: can't tell which
        $this->assertNull($find($prefix.'0005'));
        $this->assertSame($license->id, $find($prefix.'0007')?->id);
    }

    #[Test]
    #[Group('license-callbacks')]
    public function an_address_with_markup_is_refused_and_never_stored(): void
    {
        $validator = new LicenseValidator();
        $this->assertTrue($validator->isValidLicenseRequest('127.0.0.1', 1, 'https://acme.com/help', 'CODE'));
        foreach (['<img>', '"x', "'x"] as $markup) {
            $this->assertFalse($validator->isValidLicenseRequest('127.0.0.1', 1, 'https://acme.com/'.$markup, 'CODE'));
            $this->assertDoesNotMatchRegularExpression('/[<>"\']/', \App\License\Helpers\LicenseHelper::installationDomain('https://acme.com/'.$markup));
        }
        $this->assertSame('acme.com/help', \App\License\Helpers\LicenseHelper::installationDomain('https://www.acme.com/help/'));
        $this->assertSame('', \App\License\Helpers\LicenseHelper::installationDomain(null));
    }
}
