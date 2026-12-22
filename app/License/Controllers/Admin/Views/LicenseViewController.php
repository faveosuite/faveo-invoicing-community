<?php

namespace App\License\Controllers\Admin\Views;

use App\Http\Controllers\Controller;
use App\License\Controllers\Traits\PagesLoadedRows;
use App\License\Helpers\LicenseHelper;
use App\License\Models\Installation;
use App\License\Models\InstallationLog;
use App\License\Models\License;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LicenseViewController extends Controller
{
    use PagesLoadedRows;

    public function getLicenseDetails(mixed $license_id): JsonResponse
    {
        $license = License::with(['product:id,name', 'user:id,email', 'order:id,number'])
            ->withUsage()
            ->find($license_id);

        if (! $license) {
            return errorResponse(__('license::lang.license_not_found'), 404);
        }

        /** @var License $license */
        $formatted = (object) [
            'id' => $license->id,
            'product_id' => $license->product_id,
            'client_id' => $license->user_id,
            'license_ip' => $license->license_ip,
            'license_code' => $license->license_code,
            'license_limit' => $license->license_limit,
            'license_expire_date' => $license->license_expire_date,
            'license_order_number' => $license->license_order_number,
            'license_domain' => $license->license_domain,
            'license_machine_id' => $license->license_machine_id,
            'license_date' => $license->license_date,
            'license_status' => $license->license_status,
            'license_expired' => $license->isExpired(),
            'product_title' => $license->product->name,
            'client_email' => $license->user?->email,
            'license_order_id' => $license->order?->id,
            'installation_counts' => License::placesUsed(collect([$license->license_code]))->get($license->license_code, 0),
            'inactive_days' => Installation::inactiveDays(),
            'latest_call_backs' => $license->latest_call_backs, // @phpstan-ignore property.notFound
            'call_backs_count' => $license->call_backs_count,
        ];

        return successResponse(__('license::lang.license_details'), (array) $formatted);
    }

    /** Where the license's own product is installed now, one row per place. */
    public function getLicenseInstallations(Request $request, int $license_id): JsonResponse
    {
        $license = License::findOrFail($license_id);
        $sites = Installation::onePerPlace(Installation::with(['license:id,license_code,product_id', 'product:id,name,product_type'])
            ->where('license_code', $license->license_code)->where('product_id', $license->product_id)->get());

        $page = $this->page($request, $sites, ['installation_domain', 'installation_ip', 'version'], ['installation_domain', 'installation_date', 'last_check_in']);
        $plugins = Installation::pluginsOf(collect($page->items()));

        return successResponse('', $page->through(fn (Installation $site): array => [
            ...$site->only(['id', 'installation_domain', 'installation_ip', 'installation_date', 'version', 'last_check_in']),
            'activity' => $site->activity(),
            'plugins_count' => $plugins[$site->id]->count(),
            'deletes_plugins' => $plugins[$site->id]->contains('license_code', $site->license_code),
        ]));
    }

    /** Places the license was used at before, and isn't installed at now. */
    public function getPastInstallations(Request $request, int $license_id): JsonResponse
    {
        $code = License::findOrFail($license_id)->license_code;
        $place = fn (Installation|InstallationLog $row): string => LicenseHelper::installationPlace($row->installation_domain, $row->installation_ip);
        $now = Installation::where('license_code', $code)->distinct()->get(['installation_domain', 'installation_ip'])->map($place)->flip();

        $past = InstallationLog::where('license_code', $code)->orderByDesc('installation_last_active_date')->get()
            ->reject(fn (InstallationLog $log): bool => $now->has($place($log)))
            ->unique($place);

        return successResponse('', $this->page($request, $past, ['installation_domain', 'installation_ip', 'version_number'], ['installation_domain', 'installation_last_active_date'])
            ->through(fn (InstallationLog $log): array => $log->only(['id', 'installation_domain', 'installation_ip', 'version_number', 'installation_last_active_date'])));
    }
}
