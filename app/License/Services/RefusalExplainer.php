<?php

declare(strict_types=1);

namespace App\License\Services;

use App\License\Models\Installation;
use App\License\Models\LicenseReport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Turns a recorded refusal into what an admin reads: the issue, what happened (with the saved
 * values), the solution and the page to fix it on. The wording lives in message.refusals, one
 * entry per reason; a sentence is shown only when every value in it is known.
 */
class RefusalExplainer
{
    /** Where each kind of refusal is fixed. */
    private const array FIXED_ON = [
        'domain_in_use' => 'installation', 'installation_blocked' => 'installation',
        'license_limit' => 'license', 'installation_not_found' => 'license', 'license_cancelled' => 'license', 'invalid_ip' => 'license',
        'invalid_domain' => 'license', 'domain_required' => 'license', 'license_not_found' => 'license',
        'license_expired' => 'order', 'license_suspended' => 'order', 'plugin_not_included' => 'order', 'plugin_other_account' => 'order',
        'product_not_found' => 'product', 'version_not_found' => 'product', 'version_inactive' => 'product', 'version_expired' => 'product',
        'product_no_versions' => 'product', 'install_archive_not_found' => 'product',
        'host_banned' => 'banned_hosts',
    ];

    /** @return list<array{id: string, name: string}> every reason, for the filter */
    public function reasons(): array
    {
        $reasons = [];
        foreach ((array) __('message.refusals') as $id => $texts) {
            $reasons[] = ['id' => (string) $id, 'name' => (string) $texts['title']];
        }

        return $reasons;
    }

    /**
     * The installations these refusals name that still exist, so a button never opens a deleted one.
     *
     * @param  Collection<int, LicenseReport>  $reports
     * @return list<int>
     */
    public function existingInstallations(Collection $reports): array
    {
        $ids = $reports->map(fn (LicenseReport $report) => $report->details['installations'][0]['id'] ?? null)->filter()->unique();

        return $ids->isEmpty() ? [] : array_values(Installation::whereIn('id', $ids)->pluck('id')->all());
    }

    /**
     * @param  list<int>  $existingInstallations
     * @return array{title: string, happened: list<string>, solution: string|null, fix: array{label: string, to: string}|null}
     */
    public function explain(LicenseReport $report, array $existingInstallations = []): array
    {
        $texts = ((array) __('message.refusals'))[$report->reason ?? ''] ?? null;
        if ($texts === null) {
            // Saved before reasons were kept
            return ['title' => (string) $report->report_text, 'happened' => [], 'solution' => null, 'fix' => null];
        }

        // A closer cause (e.g. the client's clock behind a bad signature) replaces the general text.
        $cause = ((array) __('message.refusal_causes'))[$report->details['note'] ?? ''] ?? [];
        $values = $this->values($report);

        return [
            'title' => $texts['title'],
            'happened' => $this->fill($cause['happened'] ?? $texts['happened'], $values),
            'solution' => $cause['solution'] ?? $texts['solution'],
            'fix' => $this->fix($report, $existingInstallations),
        ];
    }

    /**
     * @param  list<string>  $sentences
     * @param  array<string, string>  $values
     * @return list<string>
     */
    private function fill(array $sentences, array $values): array
    {
        $filled = [];
        foreach ($sentences as $sentence) {
            preg_match_all('/:([a-z_]+)/', $sentence, $needed);
            if (array_diff($needed[1], array_keys($values)) === []) {
                $filled[] = (string) preg_replace_callback('/:([a-z_]+)/', fn (array $m): string => $values[$m[1]], $sentence);
            }
        }

        return $filled;
    }

    /** @return array<string, string> the known values, by the name the texts use */
    private function values(LicenseReport $report): array
    {
        $sent = $report->details['sent'] ?? [];
        $ours = $report->details['expected'] ?? [];
        $installs = $report->details['installations'] ?? [];
        $day = fn (mixed $date): ?string => empty($date) || str_starts_with((string) $date, '0000') ? null : Date::parse($date)->format('j M Y');

        return array_filter([
            'license' => $this->code($report->license_code),
            'domain' => $report->domain,
            'ip' => $report->ip,
            'path' => $sent['user_local_path'] ?? null,
            'product_id' => $sent['product_id'] ?? null,
            'version' => $sent['version_number'] ?? null,
            'product' => $report->product?->name,
            'order' => $ours['order_number'] ?? null,
            'license_product' => $ours['license_product'] ?? null,
            'expired_on' => $day($ours['license_expire_date'] ?? null),
            'allowed_domains' => $ours['license_domain'] ?? null,
            'allowed_ips' => $ours['license_ip'] ?? null,
            'limit' => (string) ($ours['license_limit'] ?? ''),
            'latest_version' => $ours['latest_version'] ?? null,
            'version_expired_on' => $day($ours['version_expire_date'] ?? null),
            'file' => $ours['file'] ?? null,
            'other_license' => $this->code($installs[0]['license_code'] ?? null),
            'other_order' => $installs[0]['order'] ?? null,
            'other_customer' => $installs[0]['customer'] ?? null,
            'installed_on' => implode(', ', array_map(fn (array $install): string => $this->place($install, $report), $installs)),
            'fields' => implode(', ', array_map(fn (string $key): string => (string) __('message.license_logs_field_'.$key), $report->details['problems'] ?? [])),
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * "support.abc.com (1.2.3.4)", with what is wrong when it is this very place.
     *
     * @param  array<string, mixed>  $install
     */
    private function place(array $install, LicenseReport $report): string
    {
        $here = $install['domain'] === $report->domain && $install['ip'] === $report->ip;
        $notes = array_filter([
            $install['ip'],
            $install['active'] ? null : __('message.license_logs_inactive'),
            $here && ! $install['same_key'] ? __('message.license_logs_other_key') : null,
        ]);

        return $install['domain'].' ('.implode(', ', $notes).')';
    }

    private function code(?string $code): ?string
    {
        return $code === null || $code === '' ? null : implode('-', mb_str_split($code, 4));
    }

    /**
     * @param  list<int>  $existingInstallations
     * @return array{label: string, to: string}|null
     */
    private function fix(LicenseReport $report, array $existingInstallations): ?array
    {
        $page = self::FIXED_ON[$report->reason] ?? null;
        $installation = $report->details['installations'][0]['id'] ?? null;
        $to = match ($page) {
            'installation' => in_array($installation, $existingInstallations, true) ? "/installations/{$installation}/view" : null,
            'license' => $report->license ? "/licenses/{$report->license->id}/view" : null,
            'order' => $report->license?->order ? "/orders/{$report->license->order->id}" : null,
            'product' => $report->product ? "/products/{$report->product->id}/edit" : null,
            'banned_hosts' => '/banned-hosts/list',
            default => null,
        };

        return $to === null ? null : ['label' => (string) __('message.license_logs_open_'.$page), 'to' => $to];
    }
}
