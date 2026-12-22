<?php

namespace App\License\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\License\Models\Installation;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class VersionsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search-query'));
        $order = $request->input('sort-order') === 'asc' ? 'asc' : 'desc';

        $versions = ProductUpload::with('product:id,name')->withCount(self::downloads());
        $this->filter($versions, $request);
        $versions->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
            ->where('version', 'like', likePattern($search))
            ->orWhereHas('product', fn (Builder $product) => $product->where('name', 'like', likePattern($search)))));

        match ($request->input('sort-field')) {
            'product_title' => $versions->orderBy(Product::select('name')->whereColumn('products.id', 'product_uploads.product_id'), $order),
            'downloads' => $versions->orderByRaw('greatest(version_install_count, downloads_count) '.$order),
            'release_type' => $versions->orderBy('release_type', $order),
            'version_date' => $versions->orderBy('created_at', $order),
            default => null,
        };
        $versions = $versions->orderByDesc('id')->paginate(min(100, max(1, (int) $request->input('limit', 10))));
        $sites = self::sitesOn($versions->getCollection());

        return successResponse('', $versions->through(fn (ProductUpload $version): array => self::present($version, $sites)));
    }

    /**
     * What the list and the version page show of a version.
     *
     * @param  Collection<string, int<0, max>>  $sites  see sitesOn()
     * @return array<string, mixed>
     */
    public static function present(ProductUpload $version, Collection $sites): array
    {
        return [
            'id' => $version->id,
            'product_id' => $version->product_id,
            'product_title' => $version->product->name,
            'version_number' => $version->version,
            'version_date' => $version->created_at,
            'active' => (bool) $version->status,
            'has_file' => ! in_array($version->file, ['', 'null'], true),
            'release_type' => $version->release_type === 'rc' ? 'pre_release' : $version->release_type,
            'private' => (bool) $version->is_private,
            'restricted' => (bool) $version->is_restricted,
            'installed_on' => $sites->get($version->product_id.'|'.$version->version, 0),
            // The counter outlives the log, which is cleaned up; downloads from the old license server are only in the log.
            'downloads' => max((int) $version->version_install_count, (int) $version->getAttribute('downloads_count')),
        ];
    }

    /**
     * How many sites use each of these versions now.
     *
     * @param  Collection<int, covariant ProductUpload>  $versions
     * @return Collection<string, int<0, max>> by "product id|version"; a version nobody uses is left out
     */
    public static function sitesOn(Collection $versions): Collection
    {
        return Installation::whereIn('product_id', $versions->pluck('product_id')->unique())
            ->whereIn('version', $versions->pluck('version')->unique())
            ->get(['id', 'product_id', 'version', 'license_code', 'installation_domain', 'installation_ip'])
            ->toBase()
            ->groupBy(fn (Installation $row): string => $row->product_id.'|'.$row->version)
            ->map(fn (Collection $rows): int => $rows->unique(fn (Installation $row): string => $row->placeKey())->count());
    }

    /**
     * Downloads in the log: 2 = file, 3 = upgrade (from the old license server).
     *
     * @return array<string, \Closure>
     */
    public static function downloads(): array
    {
        return ['callbacks as downloads_count' => fn (Builder $query) => $query->whereIn('callback_type', ['2', '3'])->where('callback_status', '1')];
    }

    /**
     * @param  Builder<ProductUpload>  $query
     */
    private function filter(Builder $query, Request $request): void
    {
        $query->when($request->input('product_id'), fn (Builder $q, mixed $id) => $q->where('product_id', $id))
            ->when($request->date('from'), fn (Builder $q, $from) => $q->where('created_at', '>=', $from->startOfDay()))
            ->when($request->date('till'), fn (Builder $q, $till) => $q->where('created_at', '<=', $till->endOfDay()));

        match ($type = $request->input('release_type')) {
            null, '' => null,
            'pre_release' => $query->whereIn('release_type', ['pre_release', 'rc']),
            default => $query->where('release_type', $type),
        };
        match ($request->input('visibility')) {
            'public' => $query->where('is_private', 0),
            'private' => $query->where('is_private', 1),
            default => null,
        };
    }
}
