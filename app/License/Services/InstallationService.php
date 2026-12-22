<?php

namespace App\License\Services;

use App\License\Helpers\LicenseHelper;
use App\License\Models\Installation;
use App\License\Models\InstallationLog;
use Illuminate\Support\Collection;

class InstallationService
{
    /**
     * Register an installation, or refresh the one already at this place (LicenseHelper::installationPlace):
     * a real domain whose server got a new IP keeps its installation instead of using up another one.
     *
     * @param  array<mixed>  $data
     */
    public function register(array $data): Installation
    {
        $ip = $data['installation_ip'] ?? request()->ip();
        $domain = $data['installation_domain'] ?? null;
        $key = ['product_id' => $data['product_id'], 'license_code' => $data['license_code'], 'installation_domain' => $domain];

        $installation = Installation::where($key)->where('installation_ip', $ip)->first()
            ?? (LicenseHelper::isPublicDomain($domain) ? Installation::where($key)->latest('installation_date')->first() : null)
            ?? new Installation($key);

        $installation->fill([
            'installation_ip' => $ip,
            'user_id' => $data['user_id'],
            'installation_date' => $data['installation_date'] ?? now(),
            'installation_status' => $data['installation_status'] ?? 1,
            'installation_hash' => $data['installation_hash'] ?? null,
        ])->save();

        return $installation;
    }

    /**
     * Update installation logs
     * Mirrors: POST /api/admin/updateInstallationLogs
     * Returns same format as original.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public function updateLogs(array $data): array
    {
        $domain = (string) ($data['root_url'] ?? $data['installation_domain'] ?? '');
        if ($domain !== '') {
            // The full address, as installations keep it: two installs on one website are two places.
            $domain = LicenseHelper::installationDomain(parse_url($domain, PHP_URL_SCHEME) ? $domain : 'http://'.$domain);
        }

        InstallationLog::updateOrCreate(
            [
                'license_code' => $data['license_code'],
                'installation_domain' => $domain,
            ],
            [
                ...(empty($data['version_number']) ? [] : ['version_number' => $data['version_number']]), // keep the last known one
                'installation_ip' => $data['installation_ip'] ?? request()->ip(),
                'installation_status' => 1,
                'installation_last_active_date' => now(),
            ]
        );

        return [
            'api_action_success' => 1,
            'api_error_detected' => 0,
            'action_success' => 1,
            'error_detected' => 0,
            'page_message' => 'Installation Logs updated successfully',
        ];
    }

    /**
     * @return Collection<int|string, mixed>
     */
    public function getByLicenseCode(string $licenseCode): Collection
    {
        return Installation::where('license_code', $licenseCode) // @phpstan-ignore return.type
            ->with(['product', 'user'])
            ->get();
    }

    /**
     * Remove every installation tied to a license.
     * Used on reissue so the install slots are freed and the user can
     * re-install on a new domain — the install limit check counts rows
     * regardless of installation_status, so they must be deleted, not deactivated.
     *
     * @param  bool  $keepBlocked  leave the ones an admin blocked, or a reset would let them in again
     * @return int Number of deleted rows.
     */
    public function deleteByLicenseCode(string $licenseCode, bool $keepBlocked = false): int
    {
        return Installation::where('license_code', $licenseCode)
            ->when($keepBlocked, fn ($query) => $query->where('installation_status', 1))
            ->delete();
    }

    /**
     * Get installation details for a license filtered by product, formatted as arrays.
     *
     * @return array<mixed>
     */
    public function getInstallationsByProduct(string $licenseCode, int $productId): array
    {
        $installations = $this->getByLicenseCode($licenseCode);

        $domains = [];
        $ips = [];
        $dates = [];
        $statuses = [];

        foreach ($installations as $detail) {
            if ($detail->product_id == $productId) {
                $domains[] = $detail->installation_domain;
                $ips[] = $detail->installation_ip;
                $dates[] = $detail->installation_date;
                $statuses[] = $detail->installation_status;
            }
        }

        return [
            'installed_path' => $domains,
            'installed_ip' => $ips,
            'installation_date' => $dates,
            'installation_status' => $statuses,
        ];
    }
}
