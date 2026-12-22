<?php

namespace App\License\Controllers\Admin\Views;

use App\Http\Controllers\Controller;
use App\License\Controllers\Admin\VersionsController;
use App\License\Controllers\Traits\PagesLoadedRows;
use App\License\Models\Installation;
use App\Model\Product\ProductUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VersionsViewController extends Controller
{
    use PagesLoadedRows;

    public function getVersionInfo(int $version_id): JsonResponse
    {
        $version = ProductUpload::with('product:id,name')->withCount(VersionsController::downloads())->findOrFail($version_id);

        return successResponse('', [
            ...VersionsController::present($version, VersionsController::sitesOn(collect([$version]))),
            'inactive_days' => Installation::inactiveDays(),
        ]);
    }

    /** The sites using this version now, one row per site. */
    public function getVersionInstallations(Request $request, int $version_id): JsonResponse
    {
        $version = ProductUpload::findOrFail($version_id);
        $sites = Installation::onePerPlace(Installation::with(['user:id,email', 'license:id,license_code'])
            ->where('product_id', $version->product_id)->where('version', $version->version)->get());

        return successResponse('', $this->page($request, $sites, ['installation_domain', 'installation_ip', 'license_code'], ['installation_domain', 'last_check_in'])
            ->through(fn (Installation $site): array => [
                ...$site->only(['id', 'installation_domain', 'installation_ip', 'license_code', 'last_check_in']),
                'license_id' => $site->license?->id,
                'client_id' => $site->user?->id,
                'client_email' => $site->user?->email,
                'activity' => $site->activity(),
            ]));
    }
}
