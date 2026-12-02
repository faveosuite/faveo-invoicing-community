<?php

namespace App\License\Controllers\AflCallbacks;

use App\License\Controllers\Traits\AflCallbackHelpers;
use App\License\Controllers\Traits\LicenseCheck;
use App\License\Helpers\LicenseValidator;
use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Services\BannedHostService;
use App\License\Services\Ed25519SigningService;
use App\License\Services\InstallationService;
use App\License\Services\LicenseService;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Services\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * One call for "what's newer than what I run?": the product and every add-on its license unlocks,
 * plus the add-ons it may still install and those it could buy. Replaces getAllVersions (once per add-on), getVersions
 * and licensedPlugins.
 *
 * POST /api/updates — signed and checked like licenseVerify (the installation must be activated).
 * Request adds `installed`: {product_id: version} for the product and each add-on it runs.
 * Answer (JSON body, may be large, so not in headers): {v, data, signature, kid} where `data` is
 * a JSON string signed with billing's Ed25519 key over "product_id|license_code|root_url|data" —
 * the same binding as the license record. Unknown keys must be ignored by clients; `v` goes up
 * only on a breaking change.
 */
class UpdatesController extends Controller
{
    use AflCallbackHelpers;
    use LicenseCheck;

    public const int VERSION = 1;

    public function __construct(
        protected LicenseValidator $validator,
        protected InstallationService $installationService,
        protected BannedHostService $bannedHostService,
        protected LicenseService $licenseService,
    ) {
    }

    public function updates(Request $request): JsonResponse
    {
        $check = $this->checkLicense($request, activate: false);
        if (! is_array($check)) {
            return $check;
        }
        ['product' => $product, 'license' => $license, 'ip' => $ip, 'domain' => $domain] = $check;

        if (! $this->registeredInstallation($request, $license, $ip, $domain) instanceof Installation) {
            $this->createReport($request->input('product_id'), $license->user_id, $license->license_code, 'Installation does not exist or is inactive');

            return $this->notificationResponse('notification_installation_not_found', [], $product, $license);
        }

        $json = (string) json_encode([
            'v' => self::VERSION,
            'issued_at' => now()->toAtomString(),
            'products' => $this->productUpdates($product, $license, $this->installed($request)),
            'plugins' => $this->licenseService->getLicensedPlugins($license), // owned: install them
            'purchasable' => $this->licenseService->purchasablePlugins($license), // not owned: where to buy
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signer = resolve(Ed25519SigningService::class);

        return response()->json([
            'v' => self::VERSION,
            'data' => $json,
            'signature' => $signer->sign($request->input('product_id').'|'.$request->input('license_code').'|'.$request->input('root_url').'|'.$json),
            'kid' => $signer->keyId(),
        ])->header('notification_case', 'notification_license_ok');
    }

    /**
     * The installed version per product id, as sent ({id: version}); the main product falls back
     * to `version_number`, which every check-in already sends.
     *
     * @return array<int, string>
     */
    private function installed(Request $request): array
    {
        $installed = [];
        foreach ((array) $request->input('installed', []) as $id => $version) {
            if (is_numeric($id) && is_scalar($version) && trim((string) $version) !== '') {
                $installed[(int) $id] = trim((string) $version);
            }
        }
        $main = (int) $request->input('product_id');
        $core = trim((string) $request->input('version_number'));
        if (! isset($installed[$main]) && $core !== '') {
            $installed[$main] = $core;
        }

        return $installed;
    }

    /**
     * Newer active releases for the product and each add-on the license unlocks, highest version first.
     * Anything else in `installed` is ignored: a license only learns about what it may use.
     *
     * @param  array<int, string>  $installed
     * @return list<array<string, mixed>>
     */
    private function productUpdates(Product $product, License $license, array $installed): array
    {
        $ids = array_values(array_unique([(int) $product->id, ...resolve(EntitlementService::class)->pluginIds($license)]));
        $names = Product::whereIn('id', $ids)->pluck('name', 'id');
        $releases = ProductUpload::whereIn('product_id', $ids)->active()->orderByDesc('id')->get()->groupBy('product_id');

        $rows = [];
        foreach ($ids as $id) {
            $current = $installed[$id] ?? null;
            $newer = ($releases[$id] ?? collect())
                ->filter(fn (ProductUpload $release): bool => $current === null || version_compare(self::bare((string) $release->version), self::bare($current), '>'))
                ->map(fn (ProductUpload $release): array => [
                    'version' => (string) $release->version,
                    'title' => $release->title,
                    'description' => $release->description,
                    'release_type' => $release->release_type,
                    'is_private' => (bool) $release->is_private,
                    'is_restricted' => (bool) $release->is_restricted, // must be installed before anything newer
                    'dependencies' => $release->dependencies,
                    'released_at' => $release->created_at?->toAtomString(),
                ])->sort(fn (array $a, array $b): int => version_compare(self::bare($b['version']), self::bare($a['version'])))->values()->all(); // highest version first

            $rows[] = [
                'product_id' => $id,
                'name' => $names[$id] ?? null,
                'installed' => $current,
                'latest' => $newer[0]['version'] ?? $current,
                'versions' => $newer,
            ];
        }

        return $rows;
    }

    /** Releases and installs are written with and without a leading "v" (v10.1.1, 3.0.5): compare the numbers. */
    private static function bare(string $version): string
    {
        return ltrim(trim($version), 'vV');
    }
}
