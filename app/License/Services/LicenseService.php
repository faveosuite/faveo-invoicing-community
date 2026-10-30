<?php

namespace App\License\Services;

use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Models\LicenseOption;
use App\License\Models\LicensePlugin;
use App\Model\Configure\PluginCompatibleWithProducts;
use App\Model\Configure\ProductPluginGroup;
use App\Model\Order\Order;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class LicenseService
{
    /**
     * Create a new license
     * Mirrors: POST /api/admin/license/add.
     *
     * @param  array<mixed>  $data
     */
    public function create(array $data): License
    {
        return DB::transaction(fn () => License::create([
            'product_id' => $data['product_id'],
            'user_id' => $data['user_id'] ?? $data['client_id'] ?? null,
            'license_code' => $data['license_code'] ?? $this->generateLicenseCode(),
            'license_order_number' => $data['license_order_number'] ?? null,
            'license_domain' => $data['license_domain'] ?? null,
            'license_ip' => $data['license_ip'] ?? null,
            'license_require_domain' => $data['license_require_domain'] ?? 0,
            'license_expire_date' => $data['license_expire_date'] ?? null,
            'license_expire_email_date' => null,
            'license_updates_date' => $data['license_updates_date'] ?? null,
            'license_updates_email_date' => null,
            'license_support_date' => $data['license_support_date'] ?? null,
            'license_support_email_date' => null,
            'license_limit' => $data['license_limit'] ?? 1,
            'license_status' => $data['license_status'] ?? 1,
            'license_date' => $data['license_date'] ?? now(),
            'license_cancel_date' => null,
            'license_comments' => $data['license_comments'] ?? null,
        ]));
    }

    /**
     * Update an existing license
     * Mirrors: POST /api/admin/license/edit.
     *
     * @param  array<mixed>  $data
     */
    public function update(int $id, array $data): bool
    {
        $license = License::findOrFail($id);

        // Reset email notification dates when expiry dates change
        if (isset($data['license_expire_date']) && $data['license_expire_date'] != $license->license_expire_date) {
            $data['license_expire_email_date'] = null;
        }

        if (isset($data['license_updates_date']) && $data['license_updates_date'] != $license->license_updates_date) {
            $data['license_updates_email_date'] = null;
        }

        if (isset($data['license_support_date']) && $data['license_support_date'] != $license->license_support_date) {
            $data['license_support_email_date'] = null;
        }

        // Set cancel date when status changes to inactive
        if (isset($data['license_status']) && (int) $data['license_status'] === 0 && $license->license_status !== 0) {
            $data['license_cancel_date'] = now();
        }

        return $license->update($data);
    }

    /**
     * Deactivate a license
     * Mirrors: POST /api/admin/license/deactivate.
     */
    public function deactivate(string $licenseCode): bool
    {
        return (bool) License::where('license_code', $licenseCode)
            ->update(['license_status' => 0]);
    }

    /**
     * Get plugin licenses for given license codes (used by GET /api/pluginInfo).
     *
     * @param  array<mixed>  $licenseCodes
     * @return array<mixed>
     */
    public function getPluginLicenses(array $licenseCodes): array
    {
        $licenses = License::with(['plugins.product', 'product'])
            ->whereIn('license_code', $licenseCodes)
            ->get();

        // A separately bought add-on has its own licence with no linked plugins: the add-on is
        // the licence's own product. Gated on 'addon' so the main product never lists itself.
        // @phpstan-ignore nullsafe.neverNull (BelongsTo may return null for orphaned product_id)
        $productsFor = fn (License $license) => $license->plugins->isEmpty() && $license->product?->product_type === 'addon'
            ? collect([$license->product])
            : $license->plugins->pluck('product')->filter();

        $productIds = $licenses->flatMap(fn ($l) => $productsFor($l)->pluck('id'))->unique()->values();

        $latestVersions = ProductUpload::whereIn('product_id', $productIds)
            ->active()
            ->orderByDesc('id')
            ->get()
            ->unique('product_id')
            ->keyBy('product_id');

        $result = [];
        foreach ($licenses as $license) {
            foreach ($productsFor($license) as $product) {
                $latestVersion = $latestVersions->get($product->id);
                $result[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name ?? $product->product_title ?? '',
                    'product_sku' => $product->product_sku ?? '',
                    'product_key' => $product->product_key,
                    'product_description' => $product->product_description,
                    'license_code' => $license->license_code,
                    'path' => $product->product_path,
                    'latest_version' => $latestVersion ? $latestVersion->version : null,
                    'latest_version_file' => $latestVersion ? $latestVersion->file : null,
                ];
            }
        }

        return $result;
    }

    /**
     * Add-ons that work with a product (plugin_compatible_with_products) and can be bought for it,
     * for the client's "Available plugins" list. Unlike bundled add-ons they carry no licence code
     * and no product key: the client asks the admin for the code and gets the key only once
     * verifyCompatiblePluginLicense() accepts it.
     *
     * @param  list<int>  $exceptProductIds  add-ons already listed as bundled
     * @return list<array<string, mixed>>
     */
    public function getCompatiblePlugins(int $productId, array $exceptProductIds = []): array
    {
        $plugins = Product::where('product_type', 'addon')
            ->whereIn('id', PluginCompatibleWithProducts::where('product_id', $productId)->pluck('plugin_id'))
            ->whereNotIn('id', $exceptProductIds)
            ->get();

        $latestVersions = ProductUpload::whereIn('product_id', $plugins->pluck('id'))
            ->active()
            ->orderByDesc('id')
            ->get()
            ->unique('product_id')
            ->keyBy('product_id');

        $result = [];
        foreach ($plugins as $product) {
            $latestVersion = $latestVersions->get($product->id);

            if (! $latestVersion) {
                continue; // nothing to download yet
            }

            $result[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'product_key' => null,
                'product_description' => $product->product_description,
                'license_code' => null,
                'path' => $product->product_path,
                'latest_version' => $latestVersion->version,
                'type' => 'compatible',
                'shoping_cart_link' => $product->shoping_cart_link,
            ];
        }

        return $result;
    }

    /**
     * Check a licence code the admin entered for a compatible add-on, before the client downloads it.
     *
     * The client's own licence must be an active licence of $productId, the add-on must be
     * compatible with that product, and the code must be an active, unexpired licence of the add-on
     * itself (not the helpdesk licence, nor a licence of another add-on).
     *
     * @return array{product_key: string}|array{error: string}
     */
    public function verifyCompatiblePluginLicense(string $mainLicenseCode, int $productId, int $pluginId, string $pluginLicenseCode): array
    {
        $isClientLicensed = License::where('license_code', $mainLicenseCode)
            ->where('product_id', $productId)
            ->where('license_status', 1)
            ->exists();

        if (! $isClientLicensed) {
            return ['error' => __('message.plugin_main_license_invalid')];
        }

        $plugin = Product::where('product_type', 'addon')
            ->whereIn('id', PluginCompatibleWithProducts::where('product_id', $productId)->pluck('plugin_id'))
            ->find($pluginId);

        if (! $plugin) {
            return ['error' => __('message.plugin_not_compatible_with_product')];
        }

        $pluginLicense = License::where('license_code', $pluginLicenseCode)
            ->where('product_id', $plugin->id)
            ->where('license_status', 1)
            ->first();

        if (! $pluginLicense) {
            return ['error' => __('message.plugin_license_code_invalid')];
        }

        if ($pluginLicense->isExpired()) {
            return ['error' => __('message.plugin_license_code_expired')];
        }

        return ['product_key' => (string) $plugin->product_key];
    }

    /**
     * Add-ons this licence's customer can install, for the client's "install plugin" list.
     * Mirrors: POST /api/licensedPlugins (signed, see LicensedPluginsController).
     *
     * The customer comes from the licence's own order — never from anything the client sends —
     * so a licence code only ever reveals its own customer's add-ons. Each row carries what the
     * client needs to download, license and install the add-on: its product key, the licence
     * code it's issued on, the latest version and the folder it installs into.
     *
     * @return list<array<string, mixed>>
     */
    public function getLicensedPlugins(License $license): array
    {
        $productId = (int) $license->product_id;
        $clientId = $license->order?->client;

        // Add-ons that work with this product: compatible ones plus the product's plugin group.
        $candidates = array_unique(array_merge(
            Product::where('product_type', 'addon')
                ->whereIn('id', PluginCompatibleWithProducts::where('product_id', $productId)->pluck('plugin_id'))
                ->pluck('id')->all(),
            ProductPluginGroup::where('product_id', $productId)->pluck('plugin_id')->all(),
        ));

        $codes = $clientId === null ? [] : Order::where('client', $clientId)->whereIn('product', $candidates)->pluck('serial_key')->filter()->all();

        $licenses = License::with('plugins')
            ->whereIn('license_code', array_unique([$license->license_code, ...$codes]))
            ->where(fn (Builder $q) => $q->whereNull('license_expire_date')->orWhere('license_expire_date', '>', now()))
            ->get();

        $rows = [];
        foreach ($licenses as $owned) {
            $ids = $owned->plugins->pluck('product_id')->all() ?: [$owned->product_id];

            foreach (array_unique($ids) as $id) {
                $row = $this->licensedPluginRow((int) $id, $owned->license_code);
                if ($row !== null) {
                    $rows[$row['product_id']] = $row; // one row per add-on
                }
            }
        }

        return array_values($rows);
    }

    /**
     * @return array<string, mixed>|null null when not an add-on, has no active version, or is already installed
     */
    private function licensedPluginRow(int $productId, string $licenseCode): ?array
    {
        $product = Product::where('product_type', 'addon')->find($productId);
        $version = ProductUpload::where('product_id', $productId)->active()->orderByDesc('id')->first();

        if (! $product || ! $version || Installation::where('product_id', $productId)->where('license_code', $licenseCode)->exists()) {
            return null;
        }

        return [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_key' => $product->product_key,
            'product_description' => $product->product_description,
            'version' => $version->version,
            'license_code' => $licenseCode,
            'path' => $product->product_path,
            'dependency' => $version->dependencies,
        ];
    }

    /**
     * Update license code
     * Mirrors: POST /api/admin/license/updateLicenseCode.
     */
    public function updateLicenseCode(string $oldCode, string $newCode): int
    {
        return License::where('license_code', $oldCode)
            ->update(['license_code' => $newCode]);
    }

    /**
     * Sync addon licenses for a parent license
     * Mirrors: POST /api/admin/license/syncAddonLicense.
     *
     * @param  array<mixed>  $options
     * @param  array<mixed>  $productIds
     */
    public function syncAddons(string $licenseCode, array $productIds, array $options = []): void
    {
        $license = License::where('license_code', $licenseCode)->firstOrFail();
        $licenseId = $license->id;

        // Filter out empty values and deduplicate
        $productIds = array_unique(array_filter($productIds, fn ($id): bool => ! empty($id)));

        DB::transaction(function () use ($licenseId, $productIds, $options): void {
            // Insert or update license plugins (upsert like original)
            foreach ($productIds as $productId) {
                LicensePlugin::updateOrCreate(
                    ['license_id' => $licenseId, 'product_id' => $productId],
                    ['license_id' => $licenseId, 'product_id' => $productId]
                );
            }

            // Insert or update license options (upsert like original)
            foreach ($options as $option) {
                $key = $option['key'] ?? $option['option_key'] ?? '';
                if ($key === '') {
                    continue;
                }

                LicenseOption::updateOrCreate(
                    [
                        'option_key' => $key,
                        'option_group' => (string) $licenseId,
                    ],
                    [
                        'option_value' => (string) ($option['value'] ?? $option['option_value'] ?? ''),
                    ]
                );
            }
        });
    }

    /**
     * Find license by code.
     */
    public function findByCode(string $licenseCode): ?License
    {
        return License::where('license_code', $licenseCode)
            ->with(['product', 'user'])
            ->first();
    }

    /**
     * Get individual license info (options)
     * Mirrors: GET /api/IndividuallicenseInfo.
     *
     * @return array<mixed>
     */
    public function getIndividualLicenseInfo(string $licenseCode): array
    {
        $license = License::where('license_code', $licenseCode)->first();
        if (! $license) {
            return [];
        }

        return LicenseOption::where('option_group', (string) $license->id)
            ->get()
            ->map(fn ($option): array => [
                'license_code' => $license->license_code,
                'id' => $option->id,
                'option_group' => $option->option_group,
                'key' => $option->option_key,
                'value' => $option->option_value,
            ])
            ->toArray();
    }

    /**
     * Get order number from license code
     * Mirrors: GET /api/getOrder.
     */
    public function getOrderNumber(string $licenseCode): ?string
    {
        return License::where('license_code', $licenseCode)
            ->value('license_order_number');
    }

    /**
     * Reissue license (delete installations for cloud re-issue)
     * Mirrors: POST /api/LicenseReissue.
     */
    public function reissueLicenseCloud(string $licenseCode): int
    {
        return Installation::where('license_code', $licenseCode)->delete();
    }

    /**
     * Parse a domain string into IP/domain components for license assignment.
     *
     * @return array<mixed>
     */
    public static function parseIpAndDomain(string $domain): array
    {
        if ($domain !== '') {
            if (ip2long($domain)) {
                return ['ip' => $domain, 'domain' => '', 'requireDomain' => 0];
            }

            return ['ip' => '', 'domain' => $domain, 'requireDomain' => 1];
        }

        return ['ip' => '', 'domain' => '', 'requireDomain' => 0];
    }

    /**
     * Generate a unique license code.
     */
    public function generateLicenseCode(): string
    {
        do {
            $code = strtoupper(substr(md5(uniqid((string) random_int(0, mt_getrandmax()), more_entropy: true)), 0, 16));
            $code = chunk_split($code, 4, '-');
            $code = substr($code, 0, -1);
        } while (License::where('license_code', $code)->exists());

        return $code;
    }
}
