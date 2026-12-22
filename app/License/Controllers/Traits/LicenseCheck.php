<?php

namespace App\License\Controllers\Traits;

use App\License\Helpers\LicenseHelper;
use App\License\Models\Installation;
use App\License\Models\License;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * The one license check behind every product call (Activate, Verify, Updates): the request is
 * signed, the host isn't banned, the license is valid for this product and place, and the
 * install fits its limit. Activate then registers the installation; the others require it to
 * exist, so a copied install never registers itself through a daily check.
 *
 * Used with AflCallbackHelpers (reports, callbacks, notification responses).
 */
trait LicenseCheck
{
    /**
     * The refusal to send back, or what passed.
     *
     * @return JsonResponse|array{product: Product, license: License, ip: string, domain: string}
     */
    protected function checkLicense(Request $request, bool $activate): JsonResponse|array
    {
        $product_id = $request->input('product_id');
        $root_url = $request->input('root_url');
        $client_email = $request->input('client_email');
        $license_code = $request->input('license_code');
        $client_id = $request->input('client_id');
        $ip = $this->validator->resolveIp($request);

        // Validate basic request (IP, product_id, root_url, license_code/email)
        if (! $this->validator->isValidLicenseRequest($ip, $product_id, $root_url, $license_code, $client_email)) {
            return $this->notificationResponse('notification_unknown_error', []);
        }

        // Validate installation hash: hash('sha256', root_url + email + code)
        if (! $this->validator->validateInstallationHash($request->input('installation_hash'), $root_url, $client_email, $license_code)) {
            return $this->notificationResponse('notification_unknown_error', []);
        }

        if (! $this->validator->verifyScriptSignature($request->input('license_signature'), $product_id, $root_url, $client_email, $license_code)) {
            return $this->notificationResponse('notification_invalid_signature', []);
        }

        if ($this->validator->isBanned($ip)) {
            return $this->notificationResponse('notification_host_banned', []);
        }

        $product = $this->validator->validateProduct($product_id);
        if (! $product instanceof Product) {
            return $this->notificationResponse('notification_product_not_found', []);
        }

        $license = $this->validator->findLicense($license_code, $client_email, $product_id);
        if (! $license instanceof License) {
            return $this->notificationResponse($this->wrongCodeCase((string) $license_code, $product), [], $product);
        }

        // Status, expiry, IP and domain restrictions
        $validation = $this->validator->validateLicense($license, $product_id, $client_email, $ip, $root_url);
        if (! $validation['valid']) {
            return $this->notificationResponse($this->mapErrorToNotification($validation['error']), $validation['data'] ?? [], $product, $license);
        }

        $license = $validation['license'];
        $domain = $this->getInstallationDomain($root_url);

        $refusal = $this->placeRefusal($license, $product_id, $ip, $domain, $client_id, $activate);
        if ($refusal !== null) {
            return $this->notificationResponse($refusal, [], $product, $license);
        }

        return ['product' => $product, 'license' => $license, 'ip' => $ip, 'domain' => $domain];
    }

    /**
     * A code that exists but isn't for this product says why, instead of "not found": a plugin's code
     * typed in the helpdesk's box, or a helpdesk code whose license doesn't include this plugin.
     */
    private function wrongCodeCase(string $code, Product $product): string
    {
        $owner = $code === '' ? null : License::where('license_code', License::currentCode($code))->first();
        if (! $owner instanceof License) {
            return 'notification_license_not_found';
        }
        $ownerIsPlugin = Product::whereKey($owner->product_id)->value('product_type') === 'addon';
        $wantsPlugin = $product->product_type === 'addon';

        return match (true) {
            $ownerIsPlugin && ! $wantsPlugin => 'notification_plugin_code',
            ! $ownerIsPlugin && $wantsPlugin => 'notification_plugin_not_included',
            default => 'notification_license_not_found',
        };
    }

    /**
     * A plugin's own license (bought on its own order) may only attach to the same customer's
     * helpdesk: the helpdesk already installed on this website must belong to its customer.
     */
    protected function pluginForAnotherAccount(Product $product, License $license, string $domain): bool
    {
        if ($product->product_type !== 'addon' || (int) $license->getOriginal('product_id') !== (int) $product->id) {
            return false; // not a plugin, or the helpdesk's own code typed in the plugin's box
        }

        return Installation::where('installation_domain', $domain)
            ->where('installation_status', 1)
            ->where('product_id', '!=', $product->id)
            ->whereIn('license_code', License::where('user_id', '!=', $license->user_id)->select('license_code'))
            ->exists();
    }

    /**
     * Activating a plugin's own license here attaches it to the helpdesk on this website (see
     * EntitlementService::attachedPlugins): their records change, so their versions go up and a
     * cloud tenant is told.
     */
    protected function touchHelpdesksAt(Product $product, License $license, string $domain): void
    {
        if ($product->product_type !== 'addon') {
            return;
        }
        $codes = Installation::where('installation_domain', $domain)->where('product_id', '!=', $product->id)->pluck('license_code');
        License::whereIn('license_code', $codes)->where('license_code', '!=', $license->license_code)->where('user_id', $license->user_id)->get()
            ->each(fn (License $helpdesk) => resolve(EntitlementService::class)->changed($helpdesk));
    }

    /**
     * Why this place can't use the license (the notification to send), or null when it can.
     * Activating also needs room for one more installation.
     */
    private function placeRefusal(License $license, mixed $product_id, string $ip, string $domain, mixed $client_id, bool $activate): ?string
    {
        if ($this->blockedHere($license, $product_id, $ip, $domain)) {
            return 'notification_installation_blocked';
        }

        // Already installed here under another license or user
        $existing = Installation::where('product_id', $product_id)
            ->where('installation_ip', $ip)
            ->where('installation_domain', $domain)
            ->first();

        if ($existing && ($license->license_code != $existing->license_code || $this->validator->validateIntegerValue($client_id) && $client_id != $existing->user_id)) {
            return 'notification_domain_in_use';
        }

        if ($license->license_limit <= 0) {
            return null;
        }

        if ($activate) {
            $others = $this->places(Installation::where('product_id', $product_id)->where('license_code', $license->license_code))
                ->reject(fn (string $place): bool => $place === LicenseHelper::installationPlace($domain, $ip));

            if ($others->count() >= $license->license_limit) {
                return 'notification_license_limit';
            }
        }

        // Every install, also when the limit was lowered after they were made
        $all = $this->places(Installation::where('product_id', $product_id)
            ->where(fn ($query) => $query->where('user_id', $client_id)->whereNotNull('user_id')->orWhere('license_code', $license->license_code)));

        if ($all->count() > $license->license_limit) {
            return 'notification_license_limit';
        }

        return null;
    }

    /** An admin blocked this license here: activating again must not undo that. */
    private function blockedHere(License $license, mixed $product_id, string $ip, string $domain): bool
    {
        return (new Installation(['license_code' => $license->license_code, 'installation_domain' => $domain, 'installation_ip' => $ip]))
            ->samePlace()->where('product_id', $product_id)->where('installation_status', '!=', 1)->exists();
    }

    /**
     * The different places these installations are at.
     *
     * @param  Builder<Installation>  $installations
     * @return Collection<int, string>
     */
    private function places(Builder $installations): Collection
    {
        return $installations->toBase()->get(['installation_domain', 'installation_ip'])
            ->map(fn (object $row): string => LicenseHelper::installationPlace($row->installation_domain, $row->installation_ip))
            ->unique()->values();
    }

    /** The active installation this request comes from, or null (never activated here, or disabled). */
    protected function registeredInstallation(Request $request, License $license, string $ip, string $domain): ?Installation
    {
        $client_id = $request->input('client_id');

        return Installation::where('product_id', $request->input('product_id'))
            ->where(fn ($query) => $query->where('user_id', $client_id)->orWhere('license_code', $license->license_code))
            ->where(fn ($query) => $query->where('installation_ip', $ip)->orWhere('installation_disable_ip_verification', 1))
            ->where('installation_domain', $domain)
            ->where('installation_hash', $request->input('installation_hash'))
            ->where('installation_status', 1)
            ->first();
    }

    /**
     * Records the check-in: the callback, the installation log, and when it was and the version the
     * product runs (on the installation and the order's subscription, which used to need its own
     * update-latest-version call).
     */
    protected function recordCheckIn(Request $request, License $license, string $ip): void
    {
        $root_url = (string) $request->input('root_url');
        $version = trim((string) $request->input('version_number'));
        // A plugin checking in on the helpdesk's licence reports the plugin's version, not the order's.
        $isPlugin = (int) $license->getOriginal('product_id') !== (int) $request->input('product_id');

        $this->createCallback($request->input('product_id'), $license->user_id, $license->license_code, $ip, $root_url, 1);
        $this->installationService->updateLogs([
            'license_code' => $license->license_code,
            'root_url' => $root_url,
            'version_number' => $isPlugin ? null : $version,
            'installation_ip' => $ip,
        ]);

        Installation::where('license_code', $license->license_code)->where('product_id', $request->input('product_id'))
            ->where('installation_domain', $this->getInstallationDomain($root_url))
            ->where(fn ($query) => $query->where('installation_ip', $ip)->orWhere('installation_disable_ip_verification', 1))
            ->update(['last_check_in' => now()] + ($version === '' ? [] : ['version' => $version]));

        if ($version === '' || $isPlugin) {
            return;
        }

        // The order's version only moves forward (version_compare: 4.10 is newer than 4.9).
        $subscriptionId = resolve(EntitlementService::class)->subscriptionIdOf($license);
        $current = $subscriptionId !== null ? (string) Subscription::whereKey($subscriptionId)->value('version') : '';
        if ($subscriptionId !== null && ($current === '' || version_compare(ltrim($version, 'vV'), ltrim($current, 'vV'), '>'))) {
            Subscription::whereKey($subscriptionId)->update(['version' => $version, 'version_updated_at' => (string) Date::now()]);
        }
    }

    /**
     * What a license-ok answer carries: the license columns old clients read, and the signed record.
     *
     * @return array<string, mixed>
     */
    protected function licenseOkData(License $license): array
    {
        return [
            'license_code' => $license->license_code,
            'product_id' => $license->product_id,
            'license_status' => $license->license_status,
            'license_expire_date' => $license->license_expire_date,
            'license_domain' => $license->license_domain,
            'license_ip' => $license->license_ip,
            ...$this->signedEntitlements($license),
        ];
    }
}
