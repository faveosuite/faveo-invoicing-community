<?php

namespace App\Http\Controllers\Product;

use App\Facades\Attach;
use App\Http\Controllers\AutoUpdate\AutoUpdateController;
use App\Http\Controllers\Github\GithubApiController;
use App\License\Controllers\Admin\VersionsController;
use App\License\Services\ProductBundleStampingService;
use App\Model\Common\StatusSetting;
use App\Model\Payment\Currency;
use App\Model\Payment\Period;
use App\Model\Payment\Plan;
use App\Model\Payment\Tax;
use App\Model\Payment\TaxClass;
use App\Model\Payment\TaxProductRelation;
use App\Model\Product\Price;
use App\Model\Product\Product;
use App\Model\Product\ProductGroup;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\Services\ReleaseFiles;
use App\Traits\Product\AppliesBuildToProducts;
use App\Traits\Upload\ChunkUpload;
use DB;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductController extends BaseProductController
{
    use AppliesBuildToProducts;
    use ChunkUpload;

    /** A path inside the product package: no leading /, no .. segment, no backslash. */
    private const RELATIVE_PATH_RULE = 'regex:/^(?!\/)(?!.*\.\.)[^\\\\]+$/';

    /**
     * @var Product
     */
    public $product;

    /**
     * @var Price
     */
    public $price;

    /**
     * @var Subscription
     */
    public $subscription;

    /**
     * @var Currency
     */
    public $currency;

    /**
     * @var ProductGroup
     */
    public $group;

    /**
     * @var Plan
     */
    public $plan;

    /**
     * @var Tax
     */
    public $tax;

    /**
     * @var TaxProductRelation
     */
    public $tax_relation;

    /**
     * @var TaxClass
     */
    public $tax_class;

    /**
     * @var ProductUpload
     */
    public $product_upload;

    public function __construct(ProductBundleStampingService $stampingService)
    {
        parent::__construct($stampingService);

        $product = new Product;
        $this->product = $product;

        $price = new Price;
        $this->price = $price;

        $subscription = new Subscription;
        $this->subscription = $subscription;

        $currency = new Currency;
        $this->currency = $currency;

        $group = new ProductGroup;
        $this->group = $group;

        $plan = new Plan;
        $this->plan = $plan;

        $tax = new Tax;
        $this->tax = $tax;

        $period = new Period;
        $this->period = $period; // @phpstan-ignore property.notFound

        $tax_relation = new TaxProductRelation;
        $this->tax_relation = $tax_relation;

        $tax_class = new TaxClass;
        $this->tax_class = $tax_class;

        $product_upload = new ProductUpload;
        $this->product_upload = $product_upload;
    }

    public function getProductDropdown(Request $request): JsonResponse
    {
        $searchQuery = $request->input('search-query', '');
        $limit = $request->input('limit', 10);
        $page = $request->input('page', 1);

        $productsQuery = Product::where('invoice_hidden', 0)
            ->when($searchQuery, function ($query, string $searchQuery): void {
                $query->where('name', 'like', likePattern($searchQuery));
            })
            ->paginate($limit, ['*'], 'page', $page);

        $productsQuery->getCollection()->transform(fn ($item): array => ['id' => $item->id, 'name' => $item->name]);

        return successResponse('', $productsQuery);
    }

    public function getProductPlans(Request $request, int $productId): JsonResponse
    {
        $searchQuery = $request->input('search-query', '');
        $limit = $request->input('limit', 10);
        $request->input('page', 1);

        $plans = Plan::select('id', 'name')
            ->where('product', $productId)
            ->when($searchQuery, function ($query, string $searchQuery): void {
                $query->where('name', 'like', likePattern($searchQuery));
            })
            ->paginate($limit);

        return successResponse('', $plans);
    }

    public function getAllProducts(Request $request): JsonResponse
    {
        $searchQuery = $request->input('search-query', '');
        $sortOrder = in_array($request->input('sort-order'), ['asc', 'desc']) ? $request->input('sort-order') : 'asc';
        $limit = $request->input('limit', 10);

        $sortFieldMap = [
            'name' => 'products.name',
            'group' => 'products.group',
            'created_at' => 'products.created_at',
        ];
        $sortField = $sortFieldMap[$request->input('sort-field')] ?? 'products.created_at';

        $cloud = cloudPopupProducts();
        $kind = $request->input('kind');

        $products = Product::select('products.id', 'products.name', 'products.image', 'products.group', 'products.downloadable', 'products.hidden', 'products.issues_license', 'products.product_sku', 'products.created_at')
            ->with(['groupRelation'])
            ->when($searchQuery, function ($query, string $searchQuery): void {
                $query->where(function ($query) use ($searchQuery): void {
                    $query->where('products.name', 'like', likePattern($searchQuery))
                        ->orWhereHas('groupRelation', function ($q) use ($searchQuery): void {
                            $q->where('name', 'like', likePattern($searchQuery));
                        });
                });
            })
            ->when($request->filled('group'), fn ($q) => $q->where('products.group', $request->input('group')))
            ->when($request->filled('store'), fn ($q) => $q->where('products.hidden', (int) ($request->input('store') === 'hidden')))
            // The same rule as Order::kind()
            ->when($kind === 'cloud', fn ($q) => $q->whereIn('products.id', $cloud))
            ->when(in_array($kind, ['self_hosted', 'service'], true), fn ($q) => $q->whereNotIn('products.id', $cloud)->where('products.issues_license', $kind === 'self_hosted'))
            ->orderBy($sortField, $sortOrder)
            ->paginate($limit);

        $products->getCollection()->transform(function ($product) use ($cloud): array {
            $download_url = $product->downloadable ? url('product/download/'.$product->id) : null;

            return [
                'id' => $product->id,
                'name' => $product->name,
                'image' => $product->image,
                'group' => $product->groupRelation?->name,
                'kind' => in_array($product->id, $cloud) ? 'cloud' : ($product->issues_license ? 'self_hosted' : 'service'),
                'hidden' => (bool) $product->hidden,
                'product_sku' => $product->product_sku,
                'action' => [
                    'edit_url' => url('products/'.$product->id.'/edit'),
                    'download_url' => $download_url,
                ],
                'created_at' => $product->created_at,
            ];
        });

        return successResponse('', $products);
    }

    public function deleteBulkProducts(Request $request): JsonResponse
    {
        $ids = $request->input('product_ids', []);

        if (empty($ids)) {
            return errorResponse(__('message.select-a-row'));
        }

        $inUse = $this->productsInUse($ids);
        if ($inUse !== []) {
            return errorResponse(__('message.product_in_use', ['names' => implode('; ', $inUse)]));
        }

        try {
            DB::transaction(function () use ($ids): void {
                $products = Product::whereIn('id', $ids)->get();

                foreach ($products as $product) {
                    $product->delete();
                }
            });

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.errors_occurs_delete_product'));
        }
    }

    /**
     * The products that can't be deleted, each with what uses it: "Helpdesk Pro (2 orders, 3 invoices)".
     * Orders have no foreign key to the product and licenses are deleted with it, so the database
     * alone would let a sold product go and take its customers' licenses along.
     *
     * @param  array<mixed>  $ids
     * @return list<string>
     */
    private function productsInUse(array $ids): array
    {
        $count = fn (string $table, string $column, string $counted = 'id') => DB::table($table)->whereIn($column, $ids)
            ->distinct()->get([$column, $counted])->countBy($column);

        $uses = [
            'orders' => $count('orders', 'product'),
            'invoices' => $count('invoice_items', 'product_id', 'invoice_id'),
            'licenses' => $count('licenses', 'product_id'),
            'bundles' => $count('product_bundle_relations', 'product_id'),
        ];

        $inUse = [];
        foreach (Product::whereIn('id', $ids)->orderBy('name')->pluck('name', 'id') as $id => $name) {
            $reasons = [];
            foreach ($uses as $what => $totals) {
                if ($total = (int) $totals->get($id)) {
                    $reasons[] = trans_choice("message.product_in_use_{$what}", $total, ['count' => $total]);
                }
            }
            if ($reasons !== []) {
                $inUse[] = $name.' ('.implode(', ', $reasons).')';
            }
        }

        return $inUse;
    }

    /** What the Add Product page needs before there is a product: whether files can come from GitHub. */
    public function createOptions(): JsonResponse
    {
        return successResponse('', ['github_status' => (bool) StatusSetting::value('github_status')]);
    }

    public function getProduct(Request $request, int $productId): JsonResponse
    {
        try {
            $product = Product::with([
                'groupRelation:id,name',
                'taxes',
                'planRelation',
            ])->findOrFail($productId);

            $githubStatus = StatusSetting::value('github_status');

            return successResponse('', [
                'product' => $product,
                'github_status' => (bool) $githubStatus,
            ]);
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function productUploadCreate(Request $request, int $productId): JsonResponse
    {
        $product = Product::findOrFail($productId);

        $validated = $request->validate([
            'producttitle' => ['required', 'string', 'max:255'],
            'version' => ['required', 'string', 'max:50'],
            'filename' => ['required', 'string', 'max:255'],
            // 'required' also rejects an empty array — the installed product needs real
            // dependencies to run its pre-update checks.
            'dependencies' => ['required', 'array'],
            'description' => ['nullable', 'string'],
            'release_type' => ['required', Rule::in(ProductUpload::RELEASE_TYPES)],
        ], [
            'producttitle.required' => __('validation.product_validate.producttitle_required'),
            'version.required' => __('validation.product_validate.version_required'),
            'filename.required' => __('validation.product_validate.filename_required'),
            'dependencies.required' => __('validation.product_validate.dependencies_required'),
            'release_type' => __('validation.product_validate.release_type_required'),
        ]);

        try {
            DB::transaction(function () use ($validated, $request, $product): void {
                ProductUpload::createRelease($product, $validated['producttitle'], $validated['filename'], $validated['version'], $validated, $request->boolean('is_private'), $request->boolean('is_restricted'));
            });

            return successResponse(__('message.product_uploaded_successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Paginated list of a product's version uploads, for the DataTable on the
     * product edit page's "Versions" tab.
     */
    public function getProductUploads(int $productId, Request $request): JsonResponse
    {
        try {
            $limit = $request->input('limit', 10);
            $page = $request->input('page', 1);
            $sortOrder = $request->input('sort-order', 'desc') === 'asc' ? 'asc' : 'desc';
            $search = $request->input('search-query', '');

            // Newest = last added (highest id), same as the client's version popup. Sorting the
            // version text would put v9 above v10, so the Version column uses added order too.
            $columns = ['id' => 'id', 'version' => 'id', 'title' => 'title', 'release_type' => 'release_type', 'status' => 'status', 'created_at' => 'created_at', 'updated_at' => 'updated_at'];
            $sortField = $columns[$request->input('sort-field', '')] ?? 'id';

            $uploads = ProductUpload::where('product_id', $productId)
                ->when($search, function ($q, $search): void {
                    $q->where(function ($qq) use ($search): void {
                        $qq->where('title', 'like', likePattern($search))
                            ->orWhere('version', 'like', likePattern($search))
                            ->orWhere('release_type', 'like', likePattern($search));
                    });
                })
                ->orderBy($sortField, $sortOrder)
                ->orderBy('id', $sortOrder) // tie-break: equal timestamps/titles must not shuffle between pages
                ->paginate($limit, ['*'], 'page', $page);

            $uploads->getCollection()->transform(fn ($u): array => [
                'id' => $u->id,
                'title' => $u->title,
                'description' => $u->description,
                'version' => $u->version,
                'release_type' => $u->release_type,
                'file' => $u->file,
                'status' => $u->status,
                'created_at' => $u->created_at,
                'updated_at' => $u->updated_at,
            ]);

            return successResponse('', $uploads);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Single version upload, for the edit form.
     */
    public function getProductUpload(int $productUploadId): JsonResponse
    {
        try {
            $u = ProductUpload::findOrFail($productUploadId);

            return successResponse('', [
                'id' => $u->id,
                'product_id' => $u->product_id,
                'title' => $u->title,
                'description' => $u->description,
                'version' => $u->version,
                'file' => $u->file,
                'release_type' => $u->release_type,
                'is_private' => (bool) $u->is_private,
                'is_restricted' => (bool) $u->is_restricted,
                'dependencies' => ProductUpload::decodeDependencies($u->getRawOriginal('dependencies')),
            ]);
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Update a version's metadata. A replacement file is optional — see the
     * `filename` handling below for how it's routed.
     */
    public function updateProductUpload(int $productUploadId, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'version' => ['required', 'string', 'max:50'],
            // 'required' also rejects an empty array — the installed product needs real
            // dependencies to run its pre-update checks.
            'dependencies' => ['required', 'array'],
            'release_type' => ['required', Rule::in(ProductUpload::RELEASE_TYPES)],
        ], [
            'title.required' => __('validation.extend_product.title_required'),
            'version.required' => __('validation.extend_product.version_required'),
            'dependencies.required' => __('validation.extend_product.dependencies_required'),
        ]);

        try {
            $upload = ProductUpload::findOrFail($productUploadId);

            $payload = [
                'title' => $validated['title'],
                'description' => (string) $request->input('description'), // column is NOT NULL
                'version' => $validated['version'],
                'dependencies' => ProductUpload::encodeDependencies($validated['dependencies']),
                'is_private' => $request->boolean('is_private'),
                'is_restricted' => $request->boolean('is_restricted'),
                'release_type' => $validated['release_type'],
            ];

            if ($request->filled('filename')) {
                $payload['file'] = $request->input('filename');
            }

            $upload->update($payload);

            $productSku = $upload->product->product_sku ?? null;
            if ($productSku) {
                resolve(AutoUpdateController::class)
                    ->editVersion($validated['version'], $productSku);
            }

            return successResponse(__('message.product_updated_successfully'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * What deleting these versions means, for the confirm window: the sites still on them, how many zips
     * go, and the products that keep using a shared one.
     */
    public function versionDeleteInfo(Request $request): JsonResponse
    {
        $versions = ProductUpload::whereIn('id', (array) $request->input('select', []))->get();
        $files = $versions->pluck('file')->filter(ReleaseFiles::isFile(...))->unique();
        $shared = ProductUpload::with('product:id,name')->whereIn('file', $files)->whereKeyNot($versions->modelKeys())->get();

        return successResponse('', [
            'versions' => $versions->count(),
            'sites' => VersionsController::sitesOn($versions)
                ->only($versions->map(fn (ProductUpload $version): string => $version->product_id.'|'.$version->version))->sum(),
            'files_deleted' => $files->diff($shared->pluck('file'))->count(),
            'shared_with' => $shared->pluck('product.name')->filter()->unique()->sort()->values(),
        ]);
    }

    /**
     * Deletes one or more version uploads — used by both the single-row
     * delete button and the Versions tab's bulk-select delete
     * (VersionTableActions.vue / ProductEdit.vue's confirmBulkDeleteVersions),
     * which both already send { select: [ids] } to this same endpoint.
     */
    public function deleteBulkProductUploads(Request $request): JsonResponse
    {
        $ids = $request->input('select', []);

        if (empty($ids)) {
            return errorResponse(__('message.select-a-row'));
        }

        try {
            DB::transaction(function () use ($ids): void {
                ProductUpload::whereIn('id', $ids)->get()->each->delete();
            });

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Owner + repository must point at a repo the saved GitHub credentials can reach,
     * otherwise a typo is saved silently and the version lookup just comes back empty.
     */
    private function githubRepositoryRule(Request $request): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
            if (! $request->filled('github_owner') || blank($value)) {
                return;
            }

            try {
                $exists = resolve(GithubApiController::class)->repositoryExists((string) $request->input('github_owner'), (string) $value);
            } catch (Exception) {
                $exists = false; // no GitHub settings row yet
            }

            if (! $exists) {
                $fail(__('message.github_repository_invalid'));
            }
        };
    }

    public function productCreate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // Scoped to the group, not global — real catalog data has the same
            // product name intentionally reused across different groups (e.g.
            // "Helpdesk Enterprise" under Perpetual/Recurring/Cloud), just never
            // twice within the same group.
            'name' => ['required', Rule::unique('products', 'name')->where('group', $request->input('group'))],
            'product_type' => ['required', 'in:independent,addon'],
            'config_file_path' => ['nullable', 'string', 'max:255', self::RELATIVE_PATH_RULE],
            'license_file_path' => ['nullable', 'string', 'max:255', self::RELATIVE_PATH_RULE],
            'product_path' => ['nullable', 'string', 'max:100', 'alpha_dash:ascii'], // add-on's install folder on the client, e.g. Calendar
            'description' => ['required'],
            'product_description' => ['required'],
            'short_description' => ['nullable', 'string'],
            'image' => ['sometimes', 'mimes:jpeg,png,jpg', 'max:2048'],
            'product_sku' => ['required', 'unique:products,product_sku'],
            'group' => ['required', 'exists:product_groups,id'],
            // Saved only if listed here (validated-only save), so every editable column must be.
            'github_owner' => ['nullable', 'string', 'max:225'],
            // The date feature whose end stops new downloads; empty = no limit.
            'downloads_limited_by' => ['sometimes', 'nullable', 'string', Rule::exists('entitlements', 'code')->where('type', 'date')],
            'github_repository' => ['nullable', 'string', 'max:225', $this->githubRepositoryRule($request)],
            'version' => ['nullable', 'string', 'max:225'],
        ], [
            'group.exists' => __('validation.product_controller.group_required'),
            'product_sku.unique' => __('validation.product_sku_unique'),
            'name.unique' => __('validation.product_name_unique'),
            'config_file_path.regex' => __('validation.config_file_path_regex'),
            'license_file_path.regex' => __('validation.license_file_path_regex'),
        ]);

        // This app doesn't auto-convert empty strings to null (see Kernel.php)
        // — keep both paths as actual NULL rather than '' when left blank, so
        // "don't write one" (see ProductBundleStampingService) behaves correctly.
        $validated['config_file_path'] = empty($validated['config_file_path']) ? null : $validated['config_file_path'];
        $validated['license_file_path'] = empty($validated['license_file_path']) ? null : $validated['license_file_path'];
        $validated['product_path'] = empty($validated['product_path']) ? null : $validated['product_path'];
        // These columns are NOT NULL: a blank text field is ''.

        foreach (['github_owner', 'github_repository', 'version'] as $field) {
            if (array_key_exists($field, $validated)) {
                $validated[$field] = (string) $validated[$field];
            }
        }

        try {
            DB::transaction(function () use ($request, $validated): void {
                // Handle Image Upload
                if ($request->hasFile('image')) {
                    $validated['image'] = basename((string) Attach::put('common/images/', $request->file('image'), null, true));
                }

                $validated['highlight'] = $request->boolean('highlight');
                $validated['add_to_contact'] = $request->boolean('add_to_contact');
                $validated['can_modify_quantity'] = $request->boolean('can_modify_quantity');
                $validated['require_domain'] = $request->boolean('require_domain');
                $validated['hidden'] = $request->boolean('hidden');
                $validated['invoice_hidden'] = $request->boolean('invoice_hidden');
                $validated['whatsapp_integration'] = $request->boolean('whatsapp_integration');
                $validated['downloadable'] = $request->boolean('downloadable', default: true);
                $validated['keep_old_downloads'] = $request->boolean('keep_old_downloads', default: true);
                $validated['issues_license'] = $request->boolean('issues_license', default: true);
                // More than 1 per order is only for services: a licensed product's order makes one license
                $validated['can_modify_quantity'] = $validated['can_modify_quantity'] && ! $validated['issues_license'];

                // Filter only fillable fields
                $data = array_intersect_key($validated, array_flip((new Product)->getFillable()));

                // Tax status: Taxable (1) / None (0)
                $data['tax_apply'] = $request->boolean('tax_status') ? 1 : 0;

                // Shared secret an installed copy of this product echoes back on
                // every AFU/AFL callback (see ProductBundleStampingService, which
                // refuses to stamp a build with no key). Never comes from the
                // request — set here, same as the sibling apl_salt secret.
                $data['product_key'] = Str::random(16);

                // Create Product
                $product = Product::create($data);

                // A taxable product carries exactly one tax class.
                if ($data['tax_apply'] === 1 && $request->filled('tax_class_id')) {
                    TaxProductRelation::create([
                        'product_id' => $product->id,
                        'tax_class_id' => $request->input('tax_class_id'),
                    ]);
                }
            });

            return successResponse(__('message.saved-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function updateProduct(int $productId, Request $request): JsonResponse // NOSONAR - product update, kept as is for now
    {
        $validated = $request->validate([
            // Scoped to the group, not global — see productCreate for why.
            'name' => ['required', Rule::unique('products', 'name')->where('group', $request->input('group'))->ignore($productId)],
            'product_type' => ['required', 'in:independent,addon'],
            'config_file_path' => ['nullable', 'string', 'max:255', self::RELATIVE_PATH_RULE],
            'license_file_path' => ['nullable', 'string', 'max:255', self::RELATIVE_PATH_RULE],
            'product_path' => ['nullable', 'string', 'max:100', 'alpha_dash:ascii'], // add-on's install folder on the client, e.g. Calendar
            'description' => ['required'],
            'product_description' => ['required'],
            'short_description' => ['nullable', 'string'],
            'image' => ['sometimes', 'mimes:jpeg,png,jpg', 'max:2048'],
            'file' => ['sometimes', 'file', 'max:102400'], // NOSONAR — 100 MB limit is intentional for product file downloads
            'product_sku' => ['required', Rule::unique('products', 'product_sku')->ignore($productId)],
            'group' => ['required', 'exists:product_groups,id'],
            // Saved only if listed here (validated-only save), so every editable column must be.
            'github_owner' => ['nullable', 'string', 'max:225'],
            // The date feature whose end stops new downloads; empty = no limit.
            'downloads_limited_by' => ['sometimes', 'nullable', 'string', Rule::exists('entitlements', 'code')->where('type', 'date')],
            'github_repository' => ['nullable', 'string', 'max:225', $this->githubRepositoryRule($request)],
            'version' => ['nullable', 'string', 'max:225'],
        ], [
            'name.required' => __('validation.product_controller.name_required'),
            'name.unique' => __('validation.product_name_unique'),
            'description.required' => __('validation.product_controller.description_required'),
            'product_description.required' => __('validation.product_controller.product_description_required'),
            'image.mimes' => __('validation.product_controller.image_mimes'),
            'image.max' => __('validation.product_controller.image_max'),
            'product_sku.required' => __('validation.product_controller.product_sku_required'),
            'product_sku.unique' => __('validation.product_sku_unique'),
            'group.required' => __('validation.product_controller.group_required'),
            'group.exists' => __('validation.product_controller.group_required'),
            'config_file_path.regex' => __('validation.config_file_path_regex'),
            'license_file_path.regex' => __('validation.license_file_path_regex'),
        ]);

        // See productCreate — keep both paths as actual NULL rather than ''
        // when left blank.
        $validated['config_file_path'] = empty($validated['config_file_path']) ? null : $validated['config_file_path'];
        $validated['license_file_path'] = empty($validated['license_file_path']) ? null : $validated['license_file_path'];
        $validated['product_path'] = empty($validated['product_path']) ? null : $validated['product_path'];
        // These columns are NOT NULL: a blank text field is ''.

        foreach (['github_owner', 'github_repository', 'version'] as $field) {
            if (array_key_exists($field, $validated)) {
                $validated[$field] = (string) $validated[$field];
            }
        }

        try {
            DB::transaction(function () use ($validated, $request, $productId): void {
                $product = Product::findOrFail($productId);

                // Handle image upload
                if ($request->hasFile('image')) {
                    $validated['image'] = basename((string) Attach::put('common/images/', $request->file('image'), null, true));
                }

                // Cart-related flags
                $validated['highlight'] = $request->boolean('highlight');
                $validated['add_to_contact'] = $request->boolean('add_to_contact');
                $validated['can_modify_quantity'] = $request->boolean('can_modify_quantity');
                $validated['require_domain'] = $request->boolean('require_domain');
                $validated['hidden'] = $request->boolean('hidden');
                $validated['invoice_hidden'] = $request->boolean('invoice_hidden');
                $validated['whatsapp_integration'] = $request->boolean('whatsapp_integration');
                $validated['downloadable'] = $request->boolean('downloadable', default: true);
                $validated['keep_old_downloads'] = $request->boolean('keep_old_downloads', default: true);
                $validated['issues_license'] = $request->boolean('issues_license', default: true);
                // More than 1 per order is only for services: a licensed product's order makes one license
                $validated['can_modify_quantity'] = $validated['can_modify_quantity'] && ! $validated['issues_license'];

                // Update product with only fillable fields
                $fillableData = array_intersect_key($validated, array_flip($product->getFillable()));
                $fillableData['tax_apply'] = $request->boolean('tax_status') ? 1 : 0;
                $product->update($fillableData);

                // Reset to a single tax class (or none when not taxable).
                TaxProductRelation::where('product_id', $product->id)->delete();
                if ($fillableData['tax_apply'] === 1 && $request->filled('tax_class_id')) {
                    TaxProductRelation::create([
                        'product_id' => $product->id,
                        'tax_class_id' => $request->input('tax_class_id'),
                    ]);
                }

                // Update version from GitHub if provided
                if ($request->filled('github_owner') && $request->filled('github_repository')) {
                    $this->updateVersionFromGithub(
                        $product->id,
                        $request->input('github_owner'),
                        $request->input('github_repository')
                    );
                }
            });

            return successResponse(__('message.updated-successfully'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }
}
