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

class LicenseVerifyController extends Controller
{
    use AflCallbackHelpers;
    use LicenseCheck;

    public function __construct(protected LicenseValidator $validator, protected InstallationService $installationService, protected BannedHostService $bannedHostService)
    {
    }

    /**
     * Verify license for deployed product
     * POST /apl_callbacks/license_verify.php  OR  POST /api/licenseVerify.
     */
    public function licenseVerify(Request $request): mixed
    {
        $check = $this->checkLicense($request, activate: false);
        if (! is_array($check)) {
            return $check;
        }
        ['product' => $product, 'license' => $license, 'ip' => $ip, 'domain' => $domain] = $check;

        // Verify never registers: the installation must have been activated here.
        if (! $this->registeredInstallation($request, $license, $ip, $domain) instanceof Installation) {
            $this->createReport($request->input('product_id'), $license->user_id, $license->license_code, 'Installation does not exist or is inactive');

            return $this->notificationResponse('notification_installation_not_found', [], $product, $license);
        }
        $this->recordCheckIn($request, $license, $ip);

        return $this->notificationResponse('notification_license_ok', $this->licenseOkData($license), $product, $license);
    }
}
