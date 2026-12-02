<?php

namespace App\License\Controllers\AflCallbacks;

use App\License\Controllers\Traits\AflCallbackHelpers;
use App\License\Controllers\Traits\LicenseCheck;
use App\License\Helpers\LicenseValidator;
use App\License\Models\Installation;
use App\License\Services\BannedHostService;
use App\License\Services\InstallationService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class LicenseInstallController extends Controller
{
    use AflCallbackHelpers;
    use LicenseCheck;

    public function __construct(protected LicenseValidator $validator, protected InstallationService $installationService, protected BannedHostService $bannedHostService)
    {
    }

    /**
     * Register license installation
     * POST /apl_callbacks/license_install.php  OR  POST /api/licenseInstall.
     */
    public function licenseInstall(Request $request): mixed
    {
        $check = $this->checkLicense($request, activate: true);
        if (! is_array($check)) {
            return $check;
        }
        ['product' => $product, 'license' => $license, 'ip' => $ip, 'domain' => $domain] = $check;

        if ($this->pluginForAnotherAccount($product, $license, $domain)) {
            $this->createReport($product->id, $license->user_id, $license->license_code, sprintf('Plugin license used on another customer\'s helpdesk (%s)', $domain));

            return $this->notificationResponse('notification_plugin_other_account', [], $product, $license);
        }

        // Activate = register (or refresh) this installation. Only a new one changes what the
        // helpdesk on this website may use, so only that tells it.
        $isNew = ! Installation::where('product_id', $request->input('product_id'))->where('license_code', $license->license_code)
            ->where('installation_domain', $domain)->exists();
        $this->installationService->register([
            'product_id' => $request->input('product_id'),
            'user_id' => $license->user_id ?: null,
            'license_code' => $license->license_code,
            'installation_ip' => $ip,
            'installation_domain' => $domain,
            'installation_hash' => $request->input('installation_hash'),
            'installation_status' => 1,
        ]);
        $this->recordCheckIn($request, $license, $ip);
        if ($isNew) {
            $this->touchHelpdesksAt($product, $license, $domain);
        }

        return $this->notificationResponse('notification_license_ok', $this->licenseOkData($license), $product, $license);
    }
}
