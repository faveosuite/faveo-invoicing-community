<?php

namespace App\License\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\License\Helpers\LicenseHelper;
use App\License\Models\Installation;
use App\License\Models\License;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InstallationController extends Controller
{
    public function __construct()
    {
        $this->ip_address = request()->server('REMOTE_ADDR'); // @phpstan-ignore property.notFound
    }

    public function installationUpdate(Request $request): JsonResponse
    {
        $id = $request->input('id');
        /** @var Installation|null $installation */
        $installation = Installation::with('product:id,name')->find($id);

        if (! $installation || ! LicenseHelper::validateIntegerValue($id)) {
            return errorResponse(__('license::lang.invalid'), 400);
        }

        if ($request->input('delete_record') == 1) {
            $removed = $this->deleteInstallation($installation);

            return response()->json([
                'api_action_success' => 1,
                'api_error_detected' => 0,
                'action_success' => $removed > 0 ? 1 : 0,
                'error_detected' => $removed > 0 ? 0 : 1,
                'page_message' => $removed > 0 ? sprintf('Deleted %s installation(s).', $removed) : 'Invalid record or database error.',
            ]);
        }

        if (! filter_var($request->input('installation_ip'), FILTER_VALIDATE_IP) || ! LicenseHelper::validateIntegerValue($request->input('installation_status'), 0, 2)) {
            return response()->json([
                'api_action_success' => 1,
                'api_error_detected' => 0,
                'action_success' => 0,
                'error_detected' => 1,
                'page_message' => 'Installation could not be updated because of this reason: Invalid IP address or status.',
            ]);
        }

        $before = $installation->only(['installation_ip', 'installation_disable_ip_verification', 'installation_status']);
        // Blocking is about the place: repeats of it follow, or it would stay blocked (or open) by them.
        $installation->samePlace()->where('product_id', $installation->product_id)->update(['installation_status' => $request->input('installation_status')]);
        $installation->update([
            'installation_ip' => $request->input('installation_ip'),
            'installation_disable_ip_verification' => $request->input('installation_disable_ip'),
            'installation_status' => $request->input('installation_status'),
        ]);

        $name = $installation->product->name;
        $pageMessage = sprintf('%s installation on %s (%s) updated.', e($name), e($installation->installation_domain), e($installation->installation_ip));
        LicenseHelper::logAdminAction('updated', 'Installation '.$this->describe($installation).' updated', [
            'old' => array_intersect_key($before, $installation->getChanges()),
            'attributes' => array_intersect_key($installation->getChanges(), $before),
        ]);

        return response()->json([
            'api_action_success' => 1,
            'api_error_detected' => 0,
            'action_success' => 1,
            'error_detected' => 0,
            'page_message' => $pageMessage,
        ]);
    }

    /** The main product goes with the plugins at the same place; a plugin goes alone. */
    private function deleteInstallation(Installation $installation): int
    {
        // Without its license we can't tell what belongs together: it goes alone.
        $alone = $installation->isPlugin() || ! $installation->license;

        return $this->remove($installation->samePlace()
            ->when($alone, fn ($query) => $query->where('product_id', $installation->product_id))
            ->with(['product:id,name', 'license'])->get());
    }

    /**
     * Deletes them and says in the Activity Log which ones they were.
     *
     * @param  Collection<int, Installation>  $installations
     */
    private function remove(Collection $installations): int
    {
        foreach ($installations as $installation) {
            $installation->delete();
            LicenseHelper::logAdminAction('deleted', 'Installation '.$this->describe($installation).' deleted');
        }

        return $installations->count();
    }

    /** "Helpdesk on support.abc.com (1.2.3.4), license ABCD, order 1234". */
    private function describe(Installation $installation): string
    {
        return sprintf('%s on %s (%s), %s', $installation->product?->name, $installation->installation_domain, $installation->installation_ip, // @phpstan-ignore nullsafe.neverNull
            LicenseHelper::licenseName($installation->license_code, $installation->license?->license_order_number));
    }

    /** One row per installed product; the plugins installed with it are counted on its row, or listed on request. */
    public function show(Request $request): JsonResponse
    {
        $sortField = $request->input('sort-field', $request->input('sort_field'));
        $sortField = in_array($sortField, ['id', 'installation_domain', 'installation_date', 'version', 'product_title'], strict: true) ? $sortField : 'last_check_in';
        $sortOrder = strtolower((string) $request->input('sort-order', $request->input('sort_order', 'desc'))) === 'asc' ? 'asc' : 'desc';

        $installations = Installation::query()
            ->with(['product:id,name,product_type', 'user:id,email', 'license:id,license_code,product_id,license_order_number', 'license.order:id,number']);
        $this->filter($installations, $request);
        $this->search($installations, trim((string) $request->input('search-query', $request->input('search_query', ''))));

        $installations = $installations
            ->orderBy($sortField === 'product_title' ? Product::select('name')->whereColumn('products.id', 'installations.product_id') : $sortField, $sortOrder)
            ->orderByDesc('id')
            ->paginate($request->input('limit', $request->input('perPage', 10)), ['*'], 'page', $request->input('page', 1));

        $plugins = Installation::pluginsOf($installations->getCollection());

        return successResponse(__('license::lang.Install_show'), $installations->through(fn (Installation $installation): array => [
            'id' => $installation->id,
            'product_id' => $installation->product_id,
            'client_id' => $installation->user_id,
            'license_code' => $installation->license_code,
            'installation_ip' => $installation->installation_ip,
            'installation_domain' => $installation->installation_domain,
            'installation_date' => $installation->installation_date,
            'installation_status' => $installation->installation_status,
            'activity' => $installation->activity(),
            'last_check_in' => $installation->last_check_in,
            'version' => $installation->version,
            'plugins_count' => $plugins[$installation->id]->count(),
            'deletes_plugins' => $plugins[$installation->id]->contains('license_code', $installation->license_code),
            'product_title' => $installation->product->name,
            'client_email' => $installation->user?->email,
            'license_id' => $installation->license?->id,
            'order_id' => $installation->license?->order?->id,
            'order_number' => $installation->license?->license_order_number,
        ]));
    }

    /**
     * @param  EloquentBuilder<Installation>  $query
     */
    private function filter(EloquentBuilder $query, Request $request): void
    {
        // Plugins stay out unless asked for; picking a product shows it even when it is a plugin.
        if (! $request->boolean('plugins') && ! $request->filled('product_id')) {
            $query->whereDoesntHave('license', fn (Builder $license) => $license->whereColumn('licenses.product_id', '!=', 'installations.product_id'));
        }

        $query->when($request->input('product_id'), fn ($q, $id) => $q->where('product_id', $id))
            ->when($request->date('from'), fn ($q, $from) => $q->where('last_check_in', '>=', $from->startOfDay()))
            ->when($request->date('till'), fn ($q, $till) => $q->where('last_check_in', '<=', $till->endOfDay()));

        // The same rules as Installation::activity()
        match ($request->input('activity')) {
            'blocked' => $query->where('installation_status', '!=', 1),
            'active' => $query->where('installation_status', 1)->where('last_check_in', '>=', Installation::activeSince()),
            'inactive' => $query->where('installation_status', 1)
                ->where(fn ($q) => $q->whereNull('last_check_in')->orWhere('last_check_in', '<', Installation::activeSince())),
            default => null,
        };

        match ($version = $request->input('version')) {
            null, '' => null,
            'Latest' => $query->where($this->onLatestVersion(...)),
            'Outdated' => $query->where('version', '!=', '')->whereNot($this->onLatestVersion(...)),
            default => $query->where('version', $version),
        };
    }

    /**
     * "Latest" = the product's most recently uploaded release, as in the order list.
     *
     * @param  EloquentBuilder<Installation>  $query
     */
    private function onLatestVersion(EloquentBuilder $query): void
    {
        $query->whereRaw('0 = 1'); // no releases uploaded: nothing is on the latest
        foreach (ProductUpload::latest()->get(['product_id', 'version'])->unique('product_id') as $release) {
            $query->orWhere(fn ($q) => $q->where('product_id', $release->product_id)->where('version', $release->version));
        }
    }

    /**
     * @param  EloquentBuilder<Installation>  $query
     */
    private function search(EloquentBuilder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $like = likePattern($search);
        $query->where(fn (Builder $q) => $q
            ->whereHas('user', fn (Builder $user) => $user->where('email', 'like', $like))
            ->orWhereHas('product', fn (Builder $product) => $product->where('name', 'like', $like))
            ->orWhereHas('license', fn (Builder $license) => $license->where('license_order_number', 'like', $like))
            ->orWhere('license_code', 'like', likePattern(str_replace('-', '', $search)))
            ->orWhere('installation_ip', 'like', $like)
            ->orWhere('version', 'like', $like)
            ->orWhere('installation_domain', 'like', $like));
    }

    public function installationAdd(Request $request): JsonResponse
    {
        $license = License::where('license_code', $request->input('license_code'))->first();
        if (! $license) {
            return errorResponse(__('license::lang.invalid_licnese'), 404);
        }

        $installation = Installation::create([
            'license_code' => $license->license_code,
            'product_id' => $license->product_id,
            'user_id' => $license->user_id,
            'installation_ip' => request()->server('REMOTE_ADDR') ?: $request->ip(),
            'installation_domain' => $request->input('installation_domain'),
            'installation_date' => $request->input('installation_date') ?: now(),
            'installation_status' => $request->input('installation_status'),
            'installation_hash' => $request->input('installation_hash'),
        ]);

        return successResponse(__('license::lang.install_added'), $installation, 200);
    }

    public function edit(mixed $id): JsonResponse
    {
        $installation = Installation::findOrFail($id);

        return successResponse('', ['installation' => $installation], 200);
    }

    public function removeUnwantedInstallations(Request $request): mixed
    {
        return Installation::where('installation_domain', $request->installation_path)->delete();
    }

    public function updateTheLicenseCode(Request $request): mixed
    {
        return Installation::where('license_code', $request->old_license_code)->delete();
    }

    public function deleteInstallations(Request $request): JsonResponse
    {
        $installation = Installation::find((int) $request->input('id'));
        if ($installation) {
            $this->deleteInstallation($installation);
        }

        return successResponse(__('license::lang.installation_delete'));
    }
}
