<?php

namespace App\Model\Product;

use App\BaseModel;
use App\Facades\Attach;
use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Models\LicenseCallback;
use App\License\Models\LicenseReport;
use App\Model\Configure\PluginCompatibleWithProducts;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Payment\PromoProductRelation;
use App\Model\Payment\TaxClass;
use App\Model\Payment\TaxProductRelation;
use App\Traits\SystemActivityLogsTrait;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Override;
use Spatie\Activitylog\Models\Activity;

/**
 * @property int $id
 * @property string $name
 * @property string $description
 * @property string $short_description
 * @property string $category
 * @property int $parent
 * @property int|null $group
 * @property string $welcome_email
 * @property int $require_domain
 * @property int|null $can_modify_quantity
 * @property int|null $show_product_quantity
 * @property int $tax_apply
 * @property int $deny_after_subscription
 * @property int $hidden
 * @property int $invoice_hidden
 * @property int $multiple_qty
 * @property string $auto_terminate
 * @property int $setup_order_placed
 * @property int $setup_first_payment
 * @property int $setup_accept_manually
 * @property int $no_auto_setup
 * @property string $shoping_cart_link
 * @property string $file
 * @property string $image
 * @property string $version
 * @property string $github_owner
 * @property string $github_repository
 * @property string $process_url
 * @property Collection<int, Subscription> $subscription
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $product_sku
 * @property int|null $perpetual_license
 * @property string $highlight
 * @property string $status
 * @property string $add_to_contact
 * @property string|null $product_type
 * @property string $product_description
 * @property string|null $product_url_homepage
 * @property string|null $product_url_download
 * @property string|null $product_envato_id
 * @property string|null $product_key
 * @property string|null $config_file_path
 * @property string|null $license_file_path
 * @property string|null $apl_salt
 * @property int $product_max_active_versions
 * @property string|null $product_path
 * @property string $whatsapp_integration
 * @property-read Collection<int, PromoProductRelation> $PromoRelation
 * @property-read int|null $promo_relation_count
 * @property-read Collection<int, Activity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property int|null $unlocks_entitlement_id
 * @property string|null $downloads_limited_by
 * @property bool $downloadable
 * @property bool $keep_old_downloads
 * @property bool $issues_license
 * @property-read Entitlement|null $unlocksEntitlement
 * @property-read Collection<int, Product> $compatiblePlugins
 * @property-read int|null $compatible_plugins_count
 * @property-read int|null $entitlements_count
 * @property-read ProductGroup|null $groupRelation
 * @property-read Collection<int, Installation> $installations
 * @property-read int|null $installations_count
 * @property-read ProductUpload|null $latestVersion
 * @property-read Collection<int, LicenseCallback> $licenseCallbacks
 * @property-read int|null $license_callbacks_count
 * @property-read Collection<int, LicenseReport> $licenseReports
 * @property-read int|null $license_reports_count
 * @property-read Collection<int, License> $licenses
 * @property-read int|null $licenses_count
 * @property-read Collection<int, Order> $order
 * @property-read int|null $order_count
 * @property-read Product|null $parentRelation
 * @property-read Collection<int, Plan> $planRelation
 * @property-read int|null $plan_relation_count
 * @property-read Collection<int, PluginCompatibleWithProducts> $pluginCompWith
 * @property-read int|null $plugin_comp_with_count
 * @property-read Collection<int, Price> $price
 * @property-read int|null $price_count
 * @property-read Collection<int, PluginCompatibleWithProducts> $productCompWith
 * @property-read int|null $product_comp_with_count
 * @property-read Collection<int, ProductUpload> $productUpload
 * @property-read int|null $product_upload_count
 * @property-read int|null $subscription_count
 * @property-read Collection<int, TaxProductRelation> $tax
 * @property-read int|null $tax_count
 * @property-read Collection<int, TaxClass> $taxes
 * @property-read int|null $taxes_count
 * @property-read Collection<int, ProductUpload> $versions
 * @property-read int|null $versions_count
 *
 * @method static \Database\Factories\Model\Product\ProductFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereAddToContact($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereAplSalt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereAutoTerminate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereCanModifyAgent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereCanModifyQuantity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereCategory($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereConfigFilePath($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereDenyAfterSubscription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereFile($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereGithubOwner($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereGithubRepository($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereGroup($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereHidden($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereHighlight($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereImage($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereInvoiceHidden($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereLicenseFilePath($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereMultipleQty($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereNoAutoSetup($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereParent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product wherePerpetualLicense($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProcessUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductEnvatoId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductMaxActiveVersions($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductPath($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductSku($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductUrlDownload($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductUrlHomepage($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereRequireDomain($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereSetupAcceptManually($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereSetupFirstPayment($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereSetupOrderPlaced($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereShopingCartLink($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereShortDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereShowAgent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereShowProductQuantity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereSubscription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereTaxApply($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereWelcomeEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereWhatsappIntegration($value)
 *
 * @mixin \Eloquent
 */
class Product extends BaseModel
{
    /**
     * @use HasFactory<Factory>
     */
    use HasFactory;

    use SystemActivityLogsTrait;

    protected $table = 'products';

    /**
     * --------------------------------------------------------------------------
     * Model Attributes
     * --------------------------------------------------------------------------.
     *
     * @property int $id
     * @property string $name
     * @property string|null $description
     * @property int $status Product status:
     *                       1 = Active — monthly/yearly subscription toggle is shown in the store
     *                       0 = Inactive — product is visible in the store but monthly/yearly toggle is hidden
     *                       --------------------------------------------------------------------------
     */
    protected $fillable = ['id', 'name', 'description', 'short_description', 'group', 'file', 'image', 'require_domain', 'category',
        'can_modify_quantity', 'tax_apply', 'show_product_quantity', 'hidden',  'auto_terminate',
        'setup_order_placed', 'setup_first_payment', 'setup_accept_manually',
        'no_auto_setup', 'shoping_cart_link', 'process_url', 'github_owner',
        'github_repository',
        'deny_after_subscription', 'version', 'parent', 'subscription', 'product_sku', 'perpetual_license', 'product_description', 'invoice_hidden',
        'status', 'whatsapp_integration', 'apl_salt', 'product_key', 'product_type', 'config_file_path', 'license_file_path', 'product_path',
        'highlight', 'add_to_contact', 'downloads_limited_by', 'downloadable', 'keep_old_downloads', 'issues_license',
    ];

    protected string $logName = 'product';

    protected string $logNameColumn = 'name';

    /**
     * @var array<mixed>
     */
    protected array $logAttributes = [
        'name', 'group', 'file', 'image', 'require_domain', 'category',
        'can_modify_quantity', 'tax_apply', 'show_product_quantity', 'hidden',  'auto_terminate',
        'setup_order_placed', 'setup_first_payment', 'setup_accept_manually',
        'no_auto_setup', 'shoping_cart_link', 'process_url', 'github_owner',
        'github_repository',
        'deny_after_subscription', 'version', 'subscription', 'product_sku', 'perpetual_license', 'invoice_hidden', 'product_type', 'config_file_path', 'license_file_path', 'product_path',
    ];

    /**
     * @var array<mixed>
     */
    protected array $logUrl = [
        'segments' => ['admin', 'products', ':id', 'edit'],
    ];

    /**
     * @return array<mixed>
     */
    protected function getMappings(): array
    {
        return [
            'group' => ['Product Group', fn ($value) => $value ? ProductGroup::find($value)?->name : 'No Group'], // @phpstan-ignore property.notFound
            'file' => ['Product File', fn ($value) => $value],
            'image' => ['Product Image', fn ($value) => $value],
            'require_domain' => ['Require Domain', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'category' => ['Category', fn ($value) => $value],
            'can_modify_quantity' => ['Can Modify Quantity', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'tax_apply' => ['Tax Apply', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'show_product_quantity' => ['Show Product Quantity', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'hidden' => ['Hidden', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'auto_terminate' => ['Auto Terminate', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'setup_order_placed' => ['Setup on Order Placed', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'setup_first_payment' => ['Setup on First Payment', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'setup_accept_manually' => ['Setup Accept Manually', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'no_auto_setup' => ['No Auto Setup', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'shoping_cart_link' => ['Shopping Cart Link', fn ($value) => $value],
            'process_url' => ['Process URL', fn ($value) => $value],
            'github_owner' => ['GitHub Owner', fn ($value) => $value],
            'github_repository' => ['GitHub Repository', fn ($value) => $value],
            'deny_after_subscription' => ['Deny After Subscription', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'version' => ['Version', fn ($value) => $value],
            'subscription' => ['Subscription', fn ($value) => $value],
            'product_sku' => ['Product SKU', fn ($value) => $value],
            'perpetual_license' => ['Perpetual License', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'invoice_hidden' => ['Hide on Invoice', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'product_type' => ['Product Category', fn ($value): string => $value === 'addon' ? 'Addon' : 'Independent'],
            'config_file_path' => ['Config File Path', fn ($value) => $value],
            'license_file_path' => ['License File Path', fn ($value) => $value],
            'product_path' => ['Plugin Folder', fn ($value) => $value],
        ];
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function order(): HasMany
    {
        return $this->hasMany(Order::class, 'product');
    }

    /**
     * @return HasMany<Subscription, $this>
     */
    public function subscription(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * @return HasMany<Price, $this>
     */
    public function price(): HasMany
    {
        return $this->hasMany(Price::class);
    }

    /**
     * @return HasMany<PromoProductRelation, $this>
     */
    public function PromoRelation(): HasMany
    {
        return $this->hasMany(PromoProductRelation::class, 'product_id');
    }

    /**
     * @return HasMany<TaxProductRelation, $this>
     */
    public function tax(): HasMany
    {
        return $this->hasMany(TaxProductRelation::class, 'product_id');
    }

    /**
     * @return BelongsToMany<TaxClass, $this, Pivot>
     */
    public function taxes(): BelongsToMany
    {
        return $this->belongsToMany(
            TaxClass::class, // Related model
            TaxProductRelation::class, // Pivot table
            'product_id', // FK on pivot table to Product
            'tax_class_id' // FK on pivot table to TaxClass
        );
    }

    /**
     * @return HasMany<ProductUpload, $this>
     */
    public function productUpload(): HasMany
    {
        return $this->hasMany(ProductUpload::class, 'product_id');
    }

    #[Override]
    public function delete()
    {
        $this->tax()->delete();
        $this->price()->delete();
        $this->PromoRelation()->delete();
        CloudProducts::where('cloud_product', $this->id)->delete(); // first: it points at a plan
        // Plan::delete() takes prices and periods. Cart lines are left: the cart drops them itself and tells the client.
        $this->planRelation()->get()->each->delete();
        $this->productUpload()->delete(); // records only; the release files stay in storage

        return parent::delete();
    }

    /**
     * @return Attribute<mixed, mixed>
     */
    protected function image(): Attribute
    {
        return Attribute::get(fn (?string $value): string => self::imageUrl($value) ?? asset('images/image.png'));
    }

    /** The uploaded image's URL, or null when none is set or its file is missing (no placeholder). */
    public static function imageUrl(?string $file): ?string
    {
        if (! $file) {
            return null;
        }
        $path = 'common/images/'.$file;

        // The existence check can hit remote storage (about a second each); lists show many
        // products, so remember the answer for an hour. A new upload gets a new file name.
        // '' = missing, so a miss is remembered too (the cache skips null).
        // A storage error (bad keys, outage) shows the placeholder instead of breaking the page;
        // it is logged and not cached, so the image comes back once storage works again.
        try {
            $url = Cache::remember('product-image:'.$file, 3600, fn (): string => Attach::exists($path) ? (string) Attach::getUrlPath($path) : '');
        } catch (\League\Flysystem\FilesystemException $e) {
            report($e);

            return null;
        }

        return $url !== '' ? $url : null;
    }

    /**
     * The product this one sits under (0 = none).
     *
     * @return BelongsTo<Product, $this>
     */
    public function parentRelation(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'parent');
    }

    /**
     * @return HasMany<Plan, $this>
     */
    public function planRelation(): HasMany
    {
        $related = Plan::class;

        return $this->hasMany($related, 'product');
    }

    /**
     * @return BelongsTo<ProductGroup, $this>
     */
    public function groupRelation(): BelongsTo
    {
        return $this->belongsTo(ProductGroup::class, 'group', 'id');
    }

    /** Every add-on gets the feature that unlocks it, so plans can include or sell it. */
    #[Override]
    protected static function booted(): void
    {
        static::saved(function (Product $product): void {
            if ($product->product_type === 'addon' && $product->unlocks_entitlement_id === null) {
                \App\Services\EntitlementService::pluginFeature($product);
            }
        });
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'downloadable' => 'boolean',
            'keep_old_downloads' => 'boolean',
            'issues_license' => 'boolean',
        ];
    }

    /**
     * On a plugin product: the feature that unlocks it. A license may run and download the
     * plugin when it has this feature.
     *
     * @return BelongsTo<Entitlement, $this>
     */
    public function unlocksEntitlement(): BelongsTo
    {
        return $this->belongsTo(Entitlement::class, 'unlocks_entitlement_id');
    }

    /**
     * Where a customer buys this product: its group's store page, where every plan (trial,
     * monthly, one time) is listed with its price and they pick one. Built from this billing's
     * own address, so it follows a domain change and works on every installation.
     */
    public function storeUrl(): string
    {
        return url('store'.($this->group ? '/'.$this->group : ''));
    }

    public function plan(): mixed
    {
        return $this->planRelation()->first();
    }

    // Plugins compatible with this product (store display / license lookup)
    /**
     * @return BelongsToMany<Product, $this, Pivot>
     */
    public function compatiblePlugins(): BelongsToMany
    {
        return $this->belongsToMany(static::class, 'plugin_compatible_with_products', 'product_id', 'plugin_id'); // @phpstan-ignore return.type
    }

    /**
     * @return HasMany<PluginCompatibleWithProducts, $this>
     */
    public function productCompWith(): HasMany
    {
        return $this->hasMany(PluginCompatibleWithProducts::class, 'product_id');
    }

    // Define the relationship with Product (as plugin)
    /**
     * @return HasMany<PluginCompatibleWithProducts, $this>
     */
    public function pluginCompWith(): HasMany
    {
        return $this->hasMany(PluginCompatibleWithProducts::class, 'plugin_id');
    }

    /**
     * @return HasMany<ProductUpload, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(ProductUpload::class, 'product_id');
    }

    /**
     * @return HasOne<ProductUpload, $this>
     */
    public function latestVersion(): HasOne
    {
        return $this->hasOne(ProductUpload::class, 'product_id')->latest();
    }

    /**
     * @return HasMany<License, $this>
     */
    public function licenses(): HasMany
    {
        return $this->hasMany(License::class, 'product_id');
    }

    /**
     * @return HasMany<Installation, $this>
     */
    public function installations(): HasMany
    {
        return $this->hasMany(Installation::class, 'product_id');
    }

    /**
     * @return HasMany<LicenseReport, $this>
     */
    public function licenseReports(): HasMany
    {
        return $this->hasMany(LicenseReport::class, 'product_id');
    }

    /**
     * @return HasMany<LicenseCallback, $this>
     */
    public function licenseCallbacks(): HasMany
    {
        return $this->hasMany(LicenseCallback::class, 'product_id');
    }
}
