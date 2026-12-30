<?php

namespace App\License\Helpers;

use App\License\Models\License;
use App\License\Models\LicenseBannedHost;
use App\License\Models\LicenseOption;
use App\Model\Product\Product;
use App\Services\EntitlementService;
use App\User;
use Carbon\Exceptions\InvalidFormatException;
use DateTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;

class LicenseValidator
{
    /**
     * Validate connection test request.
     * Original checks: valid IP, valid referrer URL, valid integer product_id,
     * and connection_hash must equal hash('sha256', 'connection_test').
     */
    public function isValidConnection(mixed $product_id, ?string $connection_hash): bool
    {
        $ip = request()->ip();
        $refer = request()->input('refer', request()->header('referer'));

        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($refer, FILTER_VALIDATE_URL) !== false
            && $this->validateIntegerValue($product_id)
            && ! in_array($connection_hash, [null, '', '0'], strict: true)
            && $connection_hash === hash('sha256', 'connection_test');
    }

    /**
     * Validate basic license request parameters.
     * Original checks: valid IP, valid integer product_id, valid URL for root_url,
     * referrer matches root_url, valid installation_hash, non-empty signature,
     * and at least license_code or valid email is provided.
     */
    public function isValidLicenseRequest(string $ip, mixed $product_id, ?string $root_url, ?string $license_code = null, ?string $client_email = null): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && $this->validateIntegerValue($product_id)
            && filter_var($root_url, FILTER_VALIDATE_URL) !== false
            && strpbrk((string) $root_url, '<>"\'') === false // shown on admin pages, never part of a real address
            && (! in_array($license_code, [null, '', '0'], strict: true) || filter_var($client_email, FILTER_VALIDATE_EMAIL) !== false);
    }

    /**
     * Resolve client IP, applying cloud load-balancer override when needed.
     */
    public function resolveIp(Request $request): string
    {
        if ($request->input('is_cloud')) {
            return '138.197.237.160';
        }

        return $request->ip() ?? '';
    }

    /**
     * Check if IP is banned.
     */
    public function isBanned(string $ip): bool
    {
        // `is_cloud` makes resolveIp() answer the cloud's address, so the real caller is checked too.
        $real = (string) request()->ip();

        return LicenseBannedHost::whereIn('banned_host_ip', array_unique(array_filter([$ip, $real])))->exists();
    }

    /**
     * Validate product exists.
     * Returns product if found (regardless of status), null if not found.
     * Controllers check status separately to distinguish not_found vs inactive.
     */
    public function validateProduct(mixed $product_id): ?Product
    {
        /** @var Product|null $product */
        $product = Product::find($product_id);

        return $product;
    }

    /**
     * Validate license status and restrictions.
     * Uses integer status values matching original:
     *   0 = inactive, 1 = active, 2 = suspended.
     *
     * Supports comma-separated IPs and domains (same as original).
     *
     * @return array<mixed>
     */
    public function validateLicense(
        ?License $license,
        int $product_id,
        ?string $client_email,
        string $ip,
        string $root_url
    ): array {
        if (! $license instanceof License) {
            $license = $this->findLicenseByEmail($client_email, $product_id);
        }

        if (! $license instanceof License) {
            return ['valid' => false, 'error' => 'license_not_found'];
        }

        // Check license status (integer: 0=inactive, 1=active, 2=suspended)
        if ($license->license_status === 2) {
            return ['valid' => false, 'error' => 'license_suspended'];
        }

        if ($license->license_status === 0) {
            return [
                'valid' => false,
                'error' => 'license_cancelled',
                'data' => ['cancel_date' => $license->license_cancel_date],
            ];
        }

        // Check expiration
        if ($this->isPastDate($license->license_expire_date)) {
            return [
                'valid' => false,
                'error' => 'license_expired',
                'data' => ['expire_date' => $license->license_expire_date],
            ];
        }

        return $this->locationError($license, $ip, $root_url) ?? ['valid' => true, 'license' => $license];
    }

    /**
     * The install URL is on the licensed domain: the same host or a subdomain of it, and under its
     * path when it has one ("acme.com/support"). A substring match let "evil.com/acme.com" pass.
     */
    public static function domainMatches(string $rootUrl, string $domain): bool
    {
        /** @return array{0: string, 1: string} host, path */
        $parts = fn (string $url): array => [
            strtolower((string) parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST)),
            strtolower(trim((string) parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_PATH), '/')),
        ];
        [$urlHost, $urlPath] = $parts(trim($rootUrl));
        [$host, $path] = $parts(trim($domain));
        if ($host === '' || $urlHost === '') {
            return false;
        }

        return ($urlHost === $host || str_ends_with($urlHost, '.'.$host))
            && ($path === '' || $urlPath === $path || str_starts_with($urlPath, $path.'/'));
    }

    /**
     * The license's IP / domain restrictions for this caller, or null when they all pass.
     *
     * @return array{valid: false, error: string, data: array<string, string>}|null
     */
    private function locationError(License $license, string $ip, string $root_url): ?array
    {
        // Check IP restriction (supports comma-separated IPs)
        if (! empty($license->license_ip) && ! in_array($ip, array_map(trim(...), explode(',', (string) $license->license_ip)))) {
            return ['valid' => false, 'error' => 'invalid_ip', 'data' => ['ip' => $ip]];
        }

        // Check domain restriction (comma-separated domains, each maybe with a path)
        if (! empty($license->license_domain)) {
            $licensed_domains = array_map(trim(...), explode(',', (string) $license->license_domain));
            if (! array_any($licensed_domains, fn ($domain): bool => self::domainMatches($root_url, (string) $domain))) {
                return ['valid' => false, 'error' => 'invalid_domain', 'data' => ['domain' => $root_url]];
            }
        }

        // "Always require domain": root_url must be a real, resolving, non-IP domain
        if ($license->license_require_domain) {
            $rawDomain = $this->getRawDomain($root_url);
            if (filter_var($root_url, FILTER_VALIDATE_URL) === false
                || filter_var(gethostbyname($rawDomain), FILTER_VALIDATE_IP) === false
                || filter_var($rawDomain, FILTER_VALIDATE_IP) !== false) {
                return ['valid' => false, 'error' => 'domain_required', 'data' => ['domain' => $root_url]];
            }
        }

        return null;
    }

    /**
     * Find license by email for a product (public — called from callback controllers)
     * Same logic as original: find user by email → find active license.
     */
    public function findLicenseByEmail(?string $email, int $product_id): ?License
    {
        if (in_array($email, [null, '', '0'], strict: true)) {
            return null;
        }

        $user = User::where('email', $email)->where('active', 1)->first();
        if (! $user) {
            return null;
        }

        return License::where('user_id', $user->id)
            ->where('product_id', $product_id)
            ->where('license_status', 1)
            ->first();
    }

    /**
     * Validate integer value (same as aflValidateIntegerValue).
     */
    public function validateIntegerValue(mixed $number, int $min = 1, int $max = 999999999): bool
    {
        if (is_float($number)) {
            return false;
        }

        return filter_var($number, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]) !== false;
    }

    /**
     * Validate raw domain format (same as aflValidateRawDomain).
     */
    public function validateRawDomain(?string $url): bool
    {
        if (in_array($url, [null, '', '0'], strict: true)) {
            return false;
        }

        return (bool) preg_match('/^[a-z0-9-.]+\.[a-z\.]{2,7}$/', strtolower($url));
    }

    /**
     * Extract raw domain from URL (same as aflGetRawDomain).
     */
    public function getRawDomain(?string $url): string
    {
        if (in_array($url, [null, '', '0'], strict: true)) {
            return '';
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (empty($scheme)) {
            $url = 'http://'.$url;
        }

        return str_ireplace('www.', '', (string) (parse_url($url, PHP_URL_HOST) ?? ''));
    }

    /**
     * Whether an expiry date's day is already over. Empty, unreadable and the "0000-00-00"
     * sentinel all mean "never expires" (Carbon would parse the sentinel as year -1). The stored
     * value carries a time ("2026-10-22 00:00:00"), so compare the day only: it stays valid
     * through its last day.
     */
    public function isPastDate(?string $date): bool
    {
        if (in_array($date, [null, ''], strict: true) || str_starts_with($date, '0000')) {
            return false;
        }

        try {
            return Date::parse($date)->startOfDay()->lt(Date::today());
        } catch (InvalidFormatException) {
            return false;
        }
    }

    /**
     * Verify datetime format (same as aflVerifyDateTime).
     */
    public function verifyDateTime(?string $datetime, string $format): bool
    {
        if (in_array($datetime, [null, '', '0'], strict: true) || ($format === '' || $format === '0')) {
            return false;
        }

        $dt = DateTime::createFromFormat($format, $datetime);
        $errors = DateTime::getLastErrors();

        return $dt && empty($errors['warning_count']);
    }

    /**
     * Verify script signature received from user's script.
     * Original: hash('sha256', gmdate('Y-m-d') . $root_url . $client_email . $license_code . $product_id . implode('', $root_ips_array)).
     */
    public function verifyScriptSignature(?string $license_signature, string $product_id, ?string $root_url, ?string $client_email, ?string $license_code, ?string $day = null): bool
    {
        if (in_array($license_signature, [null, '', '0'], strict: true)) {
            return false;
        }

        $rootUrl = url('/');
        $rootIps = @gethostbynamel($this->getRawDomain($rootUrl));

        if (empty($rootIps)) {
            // Matches original: DNS resolution failed, signature cannot be verified.
            return false;
        }

        $expected = hash('sha256', ($day ?? gmdate('Y-m-d')).$root_url.$client_email.$license_code.$product_id.implode('', $rootIps));

        return hash_equals($expected, $license_signature);
    }

    /**
     * Find license by code (with plugin support). A request with a code is answered by that code
     * alone: a wrong code never falls back to the email, which anyone can know. Only a request
     * without any code (very old clients) may still look up by email, while that's switched on.
     */
    public function findLicense(?string $license_code, ?string $client_email, int $product_id): ?License
    {
        if (! in_array($license_code, [null, '', '0'], strict: true)) {
            return $this->findLicenseWithPlugins($license_code, $product_id);
        }

        // ponytail: on by default so old installs keep working; set license option allow_email_lookup = 0 once none are left.
        return LicenseOption::getValue('allow_email_lookup') !== '0' ? $this->findLicenseByEmail($client_email, $product_id) : null;
    }

    /**
     * Find license by license_code. A plugin installs on its main license: the license is
     * returned for the plugin's product when it has the feature that unlocks that plugin.
     */
    public function findLicenseWithPlugins(?string $license_code, int $product_id): ?License
    {
        if (in_array($license_code, [null, '', '0'], strict: true)) {
            return null;
        }
        $license_code = License::currentCode($license_code);

        // Direct match: license_code + product_id
        $license = License::where('license_code', $license_code)
            ->where('product_id', $product_id)
            ->first();

        if ($license) {
            return $license;
        }

        // A plugin on its main license: allowed when the license has the plugin's feature.
        $baseLicense = License::where('license_code', $license_code)->first();
        if (! $baseLicense) {
            return null;
        }

        if (in_array($product_id, resolve(EntitlementService::class)->pluginIds($baseLicense), strict: true)) {
            // Return the base license but associate it with the requested product_id
            $baseLicense->product_id = $product_id;

            return $baseLicense;
        }

        return null;
    }

    /**
     * Validate installation hash.
     * Original: hash('sha256', $root_url . $client_email . $license_code).
     */
    public function validateInstallationHash(?string $hash, ?string $root_url, ?string $client_email, ?string $license_code): bool
    {
        if (in_array($hash, [null, '', '0'], strict: true)) {
            return false;
        }

        $expected = hash('sha256', $root_url.$client_email.$license_code);

        return hash_equals($expected, $hash);
    }

    /**
     * Verify AFU (Auto Faveo Updater) script signature.
     * Original: hash('sha256', gmdate('Y-m-d') . $product_id . $product_key . implode('', $root_ips_array)).
     */
    public function verifyAfuScriptSignature(?string $script_signature, string $product_id, ?string $product_key, ?string $day = null): bool
    {
        if (in_array($script_signature, [null, '', '0'], strict: true)) {
            return false;
        }

        $rootUrl = url('/');
        $rootIps = @gethostbynamel($this->getRawDomain($rootUrl));

        if (empty($rootIps)) {
            // Matches original: DNS resolution failed, signature cannot be verified.
            return false;
        }

        $expected = hash('sha256', ($day ?? gmdate('Y-m-d')).$product_id.$product_key.implode('', $rootIps));

        return hash_equals($expected, $script_signature);
    }

    /**
     * Validate basic AFU (version/update) request parameters.
     * Original checks: valid IP, valid integer product_id, non-empty product_key,
     * non-empty user_local_path, non-empty script_signature.
     */
    public function isValidAfuRequest(string $ip, mixed $product_id, ?string $product_key, ?string $user_local_path, ?string $script_signature): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && $this->validateIntegerValue($product_id)
            && ! in_array($product_key, [null, '', '0'], strict: true)
            && ! in_array($user_local_path, [null, '', '0'], strict: true)
            && ! in_array($script_signature, [null, '', '0'], strict: true);
    }
}
