<?php

namespace App\License\Services;

use App\License\Models\Installation;
use App\License\Models\InstallationLog;
use App\License\Models\License;
use App\License\Models\LicenseCallback;
use App\License\Models\LicenseOption;
use App\License\Models\LicenseReport;
use App\Model\Configure\PluginCompatibleWithProducts;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class LicenseService
{
    /** @var array<int, array<int, string>> per licence id: one /api/updates answer asks twice */
    private array $owned = [];

    /** @var array<int, list<int>> per product id */
    private array $candidates = [];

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
        $licenses = License::with('product')
            ->whereIn('license_code', $licenseCodes)
            ->get();
        $entitlements = resolve(EntitlementService::class);

        // The plugins a licence's features unlock. A separately bought add-on with none is the
        // licence's own product. Gated on 'addon' so the main product never lists itself.
        $productsFor = function (License $license) use ($entitlements) {
            $ids = $entitlements->pluginIds($license);

            // @phpstan-ignore nullsafe.neverNull (BelongsTo may return null for orphaned product_id)
            return $ids === [] && $license->product?->product_type === 'addon'
                ? collect([$license->product])
                : Product::whereIn('id', $ids)->get();
        };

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
                'shoping_cart_link' => $product->storeUrl(),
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
        $isClientLicensed = License::where('license_code', License::currentCode($mainLicenseCode))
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

        $pluginLicense = License::where('license_code', License::currentCode($pluginLicenseCode))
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
        $owned = $this->ownedPlugins($license);
        if ($owned === []) {
            return [];
        }
        $ids = array_keys($owned);
        $products = Product::where('product_type', 'addon')->whereIn('id', $ids)->get()->keyBy('id');
        $versions = ProductUpload::whereIn('product_id', $ids)->active()->orderByDesc('id')->get()->unique('product_id')->keyBy('product_id');
        // Already installed under the code it would use: nothing left to install.
        $installed = Installation::whereIn('product_id', $ids)->whereIn('license_code', array_unique($owned))->get(['product_id', 'license_code'])
            ->map(fn (Installation $i): string => $i->product_id.'|'.$i->license_code)->flip();

        $rows = [];
        foreach ($owned as $id => $code) {
            $product = $products->get($id);
            $version = $versions->get($id);
            if ($product === null || $version === null || $installed->has($id.'|'.$code)) {
                continue;
            }
            $rows[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'product_key' => $product->product_key,
                'product_description' => $product->product_description,
                'version' => $version->version,
                'license_code' => $code,
                'path' => $product->product_path,
                'dependency' => $version->dependencies,
            ];
        }

        return $rows;
    }

    /**
     * Add-ons that work with this licence's product but its customer doesn't have yet, for the
     * client's plugin list: each says where to buy it. Never a licence code or product key — the
     * add-on is installed only after it's bought and shows up in getLicensedPlugins().
     *
     * Where to buy is decided here, so every client just opens the link: an add-on sold as an
     * extra on the customer's plan is bought on their order page (it joins this licence and
     * renews with it, nothing to type in); anything else on its store page, where the customer
     * picks a plan.
     *
     * @return list<array{product_id: int, product_name: string, product_description: string|null, version: string, buy_url: string}>
     */
    public function purchasablePlugins(License $license): array
    {
        $candidates = array_diff($this->candidatePluginIds((int) $license->product_id), array_keys($this->ownedPlugins($license)));
        if ($candidates === []) {
            return [];
        }

        $order = $license->order;
        $planId = $order ? Subscription::where('order_id', $order->id)->value('plan_id') : null;
        $plan = $planId ? Plan::find((int) $planId) : null;
        $orderPage = $order ? url('my-order/'.$order->id).'?tab=extras' : null;
        $versions = ProductUpload::whereIn('product_id', $candidates)->active()->orderByDesc('id')->get()->unique('product_id')->keyBy('product_id');

        $rows = [];
        foreach (Product::with('unlocksEntitlement.prices')->where('product_type', 'addon')->whereIn('id', $candidates)->orderBy('name')->get() as $product) {
            $version = $versions->get($product->id);
            if ($version === null) {
                continue; // nothing to download yet
            }
            $soldAsExtra = $orderPage !== null && $product->unlocksEntitlement?->canBeSoldOn($plan) === true;

            $rows[] = [
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'product_description' => $product->product_description,
                'version' => (string) $version->version,
                'buy_url' => $soldAsExtra ? $orderPage : $product->storeUrl(),
            ];
        }

        return $rows;
    }

    /**
     * Add-ons that work with a product: compatible ones plus those its plans include or sell.
     *
     * @return list<int>
     */
    private function candidatePluginIds(int $productId): array
    {
        return $this->candidates[$productId] ??= array_values(array_unique(array_merge(
            Product::where('product_type', 'addon')
                ->whereIn('id', PluginCompatibleWithProducts::where('product_id', $productId)->pluck('plugin_id'))
                ->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            EntitlementService::productPluginIds($productId),
        )));
    }

    /**
     * Every add-on this licence's customer has for it, with the licence code it's issued on: those
     * the licence unlocks, and add-ons bought on the customer's own orders (unexpired). The
     * customer comes from the licence's order, never from the request.
     *
     * @return array<int, string> add-on product id => licence code
     */
    private function ownedPlugins(License $license): array
    {
        if (isset($this->owned[$license->id])) {
            return $this->owned[$license->id];
        }
        $clientId = $license->order?->client;
        $candidates = $this->candidatePluginIds((int) $license->product_id);
        $codes = $clientId === null ? [] : Order::where('client', $clientId)->whereIn('product', $candidates)->pluck('serial_key')->filter()->all();

        $licenses = License::whereIn('license_code', array_unique([$license->license_code, ...$codes]))
            ->where('license_status', 1)
            ->where(fn (Builder $q) => $q->whereNull('license_expire_date')->orWhere('license_expire_date', '>=', today()->toDateString()))
            ->get();

        $owned = [];
        foreach ($licenses as $held) {
            foreach (resolve(EntitlementService::class)->pluginIds($held) ?: [(int) $held->product_id] as $id) {
                $owned[(int) $id] ??= (string) $held->license_code; // one code per add-on
            }
        }

        return $this->owned[$license->id] = $owned;
    }

    /**
     * Update license code, on the license and on everything found by it: its installations (blocked
     * ones stay blocked), their logs, the callbacks and the reports.
     * Mirrors: POST /api/admin/license/updateLicenseCode.
     */
    public function updateLicenseCode(string $oldCode, string $newCode): int
    {
        return DB::transaction(function () use ($oldCode, $newCode): int {
            // Through the model, so its saved hook counts the record's version up (the agents are in the code).
            $licenses = License::where('license_code', $oldCode)->get()
                ->each(fn (License $license) => $license->update(['license_code' => $newCode]));

            if ($licenses->isNotEmpty()) {
                foreach ([Installation::class, InstallationLog::class, LicenseCallback::class, LicenseReport::class] as $model) {
                    // Not a visit: "last seen" dates stay
                    $model::query()->toBase()->where('license_code', $oldCode)->update(['license_code' => $newCode]);
                }
            }

            return $licenses->count();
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
     * Reissue license (delete installations for cloud re-issue). The cloud calls it without
     * credentials, so it only touches cloud products' licenses and keeps what an admin blocked.
     * Mirrors: POST /api/LicenseReissue.
     */
    public function reissueLicenseCloud(string $licenseCode): int
    {
        if (! License::where('license_code', $licenseCode)->whereIn('product_id', cloudPopupProducts())->exists()) {
            return 0;
        }

        return Installation::where('license_code', $licenseCode)->where('installation_status', 1)->delete();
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
