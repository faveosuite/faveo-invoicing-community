<?php

namespace App\License\Controllers\Admin\Views;

use App\Http\Controllers\Controller;
use App\License\Models\Installation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class InstallationViewController extends Controller
{
    public function getInstallation(mixed $id): JsonResponse
    {
        /** @var Installation|null $installation */
        $installation = Installation::with(['product:id,name,product_type', 'user:id,email', 'license:id,license_code,product_id,license_order_number', 'license.order:id,number'])
            ->find($id);

        if (! $installation) {
            return errorResponse(__('license::lang.not_found'), 404);
        }

        $plugins = Installation::pluginsOf(collect([$installation]))[$installation->id];
        $main = $installation->mainInstallation();

        return successResponse(__('license::lang.installation_details'), [
            'id' => $installation->id,
            'product_id' => $installation->product_id,
            'client_id' => $installation->user_id,
            'license_code' => $installation->license_code,
            'installation_ip' => $installation->installation_ip,
            'installation_domain' => $installation->installation_domain,
            'installation_date' => $installation->installation_date,
            'installation_status' => $installation->installation_status,
            'installation_disable_ip_verification' => $installation->installation_disable_ip_verification,
            'product_title' => $installation->product->name,
            'client_email' => $installation->user?->email,
            'license_id' => $installation->license?->id,
            'license_order_number' => $installation->license?->license_order_number,
            'license_order_id' => $installation->license?->order?->id,
            'version' => $installation->version,
            'activity' => $installation->activity(),
            'last_check_in' => $installation->last_check_in,
            'plugins_count' => $plugins->count(),
            'deletes_plugins' => $plugins->contains('license_code', $installation->license_code),
            'inactive_days' => Installation::inactiveDays(),
            'is_plugin' => $installation->isPlugin() || $installation->isAddon(),
            'installed_with' => $main ? ['id' => $main->id, 'name' => $main->product->name] : null,
        ]);
    }

    /** The plugins installed with it, by name. */
    public function getInstallationPlugins(Request $request, mixed $id): JsonResponse
    {
        /** @var Installation $installation */
        $installation = Installation::with(['license:id,license_code,product_id', 'product:id,name,product_type'])->findOrFail($id);
        $search = trim((string) $request->input('search-query', ''));
        $plugins = Installation::pluginsOf(collect([$installation]))[$installation->id]
            ->filter(fn (Installation $plugin): bool => $search === '' || str_contains(strtolower($plugin->product->name.' '.$plugin->version), strtolower($search)))
            ->sortBy(fn (Installation $plugin): string => strtolower($plugin->product->name));

        $perPage = max(1, (int) $request->input('limit', 10));
        $page = max(1, (int) $request->input('page', 1));

        return successResponse('', new LengthAwarePaginator($plugins->forPage($page, $perPage)->map(fn (Installation $plugin): array => [
            'id' => $plugin->id,
            'name' => $plugin->product->name,
            'version' => $plugin->version,
            'last_check_in' => $plugin->last_check_in,
            'activity' => $plugin->activity(),
            // Its own license when it was bought apart: deleting the product leaves it.
            'own_license' => $plugin->license_code === $installation->license_code ? null : ['id' => $plugin->license?->id, 'code' => $plugin->license_code],
        ])->values(), $plugins->count(), $perPage, $page));
    }
}
