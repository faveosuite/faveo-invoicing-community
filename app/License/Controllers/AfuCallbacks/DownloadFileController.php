<?php

namespace App\License\Controllers\AfuCallbacks;

use App\Facades\Attach;
use App\License\Controllers\Traits\AfuCallbackHelpers;
use App\License\Helpers\LicenseValidator;
use App\License\Models\License;
use App\License\Services\ProductBundleStampingService;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use RuntimeException;

class DownloadFileController extends Controller
{
    use AfuCallbackHelpers;

    public function __construct(protected LicenseValidator $validator, protected ProductBundleStampingService $stampingService)
    {
    }

    /**
     * Download version file
     * POST /aus_callbacks/download_file.php  OR  POST /api/downloadFile.
     */
    public function downloadFile(Request $request): mixed
    {
        $product_id = $request->input('product_id');
        $product_key = $request->input('product_key');
        $version_number = $request->input('version_number');
        $user_local_path = $request->input('user_local_path');
        $script_signature = $request->input('script_signature');
        $ip = $this->validator->resolveIp($request);

        // Validate basic request
        if (! $this->validator->isValidAfuRequest($ip, $product_id, $product_key, $user_local_path, $script_signature)) {
            return $this->notificationResponse('notification_unknown_error', []);
        }

        // Check banned
        if ($this->validator->isBanned($ip)) {
            return $this->notificationResponse('notification_host_banned', []);
        }

        // Find product (original uses AND for both product_id and product_key)
        $product = Product::where('id', $product_id)
            ->where('product_key', $product_key)
            ->first();

        if (! $product) {
            return $this->notificationResponse('notification_product_not_found', []);
        }

        // Get specified version or latest active one
        if (! empty($version_number)) {
            $version = ProductUpload::where('product_id', $product->id)
                ->where('version', $version_number)
                ->first();
        } else {
            $version = ProductUpload::where('product_id', $product->id)
                ->active()
                ->orderBy('id', 'desc')
                ->first();
        }

        if (! $version) {
            $notifKey = empty($version_number)
                ? 'notification_product_no_versions'
                : 'notification_version_not_found';

            return $this->notificationResponse($notifKey, [], $product);
        }

        // Verify script signature
        if (! $this->validator->verifyAfuScriptSignature($script_signature, $product_id, $product_key)) {
            return $this->notificationResponse('notification_invalid_signature', [], $product, $version);
        }

        // Check version status
        if (! $version->status) {
            return $this->notificationResponse('notification_version_inactive', [], $product, $version);
        }

        // Check version expiration
        if ($this->validator->isPastDate($version->version_expire_date)) {
            return $this->notificationResponse('notification_version_expired', [], $product, $version);
        }

        $resolvedFile = $version->resolvedFile();
        $filePath = 'products/'.$resolvedFile;

        if (empty($resolvedFile) || ! Attach::exists($filePath)) {
            return $this->notificationResponse('notification_install_archive_not_found', [], $product, $version);
        }

        $version->increment('version_install_count');

        $this->logCallback($product->id, $version->id, 2, $ip, $user_local_path);

        $filename = basename($filePath);
        $signature = $this->generateSignature($product->id, $product_key);

        // Optional, like /api/licensedPlugins: identifies the customer so a File-mode order gets
        // its signed license embedded, same as every other download. Without it (older clients)
        // the build is still stamped, just in DATABASE mode.
        $license_code = (string) $request->input('license_code', '');
        $order = $license_code === '' ? null : License::where('license_code', License::currentCode($license_code))
            ->where('product_id', $product->id)
            ->where('license_status', 1)
            ->first()?->order;

        try {
            $response = $this->stampingService->downloadResponseFor($version, $product, $filePath, $order);
        } catch (RuntimeException) {
            return $this->notificationResponse('notification_install_archive_not_found', [], $product, $version);
        }

        $notificationText = $this->getNotificationText('notification_operation_ok', $product, $version);

        $response->headers->set('Content-Type', 'application/octet-stream');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');
        $response->headers->set('notification_case', 'notification_operation_ok');
        $response->headers->set('notification_text', $notificationText);
        $response->headers->set('notification_server_signature', $signature);

        return $response;
    }
}
