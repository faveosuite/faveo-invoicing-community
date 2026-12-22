<?php

namespace App\Http\Controllers\Product;

use App\Facades\Attach;
use App\Http\Controllers\Controller;
use App\Http\Requests\Product\GroupRequest;
use App\Model\Common\PricingTemplate;
use App\Model\Payment\Plan;
use App\Model\Product\ConfigurableOption;
use App\Model\Product\GroupFeatures;
use App\Model\Product\Product;
use App\Model\Product\ProductGroup;
use App\Services\Seo\SeoFileGenerator;
use DB;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class GroupController extends Controller
{
    /**
     * @var ProductGroup
     */
    public $group;

    /**
     * @var GroupFeatures
     */
    public $feature;

    /**
     * @var ConfigurableOption
     */
    public $config;

    public function __construct()
    {
        $group = new ProductGroup;
        $this->group = $group;

        $feature = new GroupFeatures;
        $this->feature = $feature;

        $config = new ConfigurableOption;
        $this->config = $config;
    }

    protected function getGroupUrl(mixed $url): void
    {
        $slug = url('/').'/group/'.Str::slug($url, '-');
        echo $slug;
    }

    //    This is for the client panel, change it to the client panel controllers, which does not have middleware admin.
    public function getProductGroups(Request $request): JsonResponse
    {
        $searchQuery = $request->input('search-query', '');
        $sortOrder = $request->input('sort-order', 'asc');
        $sortField = in_array($request->input('sort-field'), ['name', 'products_count'], true) ? $request->input('sort-field') : 'created_at';
        $limit = $request->input('limit', 10);

        $groups = ProductGroup::withCount('product as products_count')->when($searchQuery, function ($query) use ($searchQuery): void {
            $query->where('name', 'like', likePattern($searchQuery));
        })
            ->when($request->filled('store'), fn ($q) => $q->where('hidden', (int) ($request->input('store') === 'hidden')))
            ->when($request->input('products') === 'with', fn ($q) => $q->has('product'))
            ->when($request->input('products') === 'without', fn ($q) => $q->doesntHave('product'))
            ->orderBy($sortField, $sortOrder)
            ->paginate($limit);

        return successResponse('', $groups);
    }

    public function getGroup(string $groupId, Request $request): JsonResponse
    {
        try {
            $group = ProductGroup::with([
                'product:id,name,group',
            ])->findOrFail($groupId);

            $data = $group->toArray();
            $data['og_image'] = $group->og_image ? Attach::getUrlPath('images/'.$group->og_image) : null;

            return successResponse('', $data);
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function updateGroup(string $groupId, GroupRequest $request): JsonResponse
    {
        try {
            $group = ProductGroup::findOrFail($groupId);

            // Get all visible, non-contact products
            $products = $group->product()
                ->where('hidden', 0)
                ->where('add_to_contact', 0)
                ->get();

            // Check if all products have both monthly and yearly plans
            $allProductsHavePlans = $products->every(function ($product): bool {
                return Plan::where('product', $product->id)
                    ->whereIn('days', [30, 31])
                    ->exists() && Plan::where('product', $product->id)
                    ->whereIn('days', [365, 366])
                    ->exists();
            });

            // If enabling the group, ensure all products have plans
            if ($request->status == 1 && ! $products->isEmpty() && ! $allProductsHavePlans) {
                return errorResponse(__('message.all_products_monthly_yearly_plan'));
            }

            // Update group (og_image is an uploaded file, handled separately below)
            $data = $request->validated();
            unset($data['og_image']);
            if ($request->hasFile('og_image')) {
                $data['og_image'] = basename((string) Attach::put('images', $request->file('og_image'), null, true));
            }

            $group->update($data);

            // Update product statuses
            $productStatus = $request->status == 1 && $allProductsHavePlans ? 1 : 0;
            $group->product()->update(['status' => $productStatus]);

            $this->regenerateSeoFiles();

            return successResponse(__('message.updated-successfully'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function groupCreate(GroupRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();
            unset($data['og_image']);
            if ($request->hasFile('og_image')) {
                $data['og_image'] = basename((string) Attach::put('images', $request->file('og_image'), null, true));
            }

            // No template picker in the UI anymore (see GroupRequest) but the column is
            // NOT NULL + FK. TODO: once real per-template rendering exists, replace this
            // with whatever selection UI/logic that feature needs.
            $data['pricing_templates_id'] ??= PricingTemplate::query()->value('id');
            ProductGroup::create($data);

            $this->regenerateSeoFiles();

            return successResponse(__('message.saved-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function deleteBulkGroups(Request $request): JsonResponse
    {
        $ids = $request->input('select', []);

        if (empty($ids)) {
            return errorResponse(__('message.select-a-row'));
        }

        $inUse = ProductGroup::whereIn('id', $ids)->whereIn('id', Product::select('group'))->pluck('name');
        if ($inUse->isNotEmpty()) {
            return errorResponse(__('message.group_in_use', ['names' => $inUse->implode(', ')]));
        }

        try {
            DB::transaction(function () use ($ids): void {
                $groups = ProductGroup::whereIn('id', $ids)->get();

                foreach ($groups as $group) {
                    $group->delete();
                }
            });

            $this->regenerateSeoFiles();

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    private function regenerateSeoFiles(): void
    {
        try {
            resolve(SeoFileGenerator::class)->generateAll();
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
