<?php

namespace App\License\Models;

use App\Model\Order\Order;
use App\Model\Product\Grant;
use App\Model\Product\Product;
use App\Services\Cloud\CloudEvents;
use App\Services\EntitlementService;
use App\Services\LegacyDates;
use App\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property int $product_id
 * @property int|null $user_id
 * @property string $license_code
 * @property string|null $license_order_number
 * @property string|null $license_ip
 * @property string|null $license_machine_id
 * @property string|null $license_domain
 * @property bool $license_require_domain
 * @property int $license_limit
 * @property string|null $license_date
 * @property string|null $license_cancel_date
 * @property string|null $license_expire_date
 * @property string|null $license_expire_email_date
 * @property string|null $license_updates_date
 * @property string|null $license_updates_email_date
 * @property string|null $license_support_date
 * @property string|null $license_support_email_date
 * @property string|null $license_comments
 * @property int $license_status
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, LicenseCallback> $callbacks
 * @property-read int|null $callbacks_count
 * @property-read Collection<int, Installation> $installations
 * @property-read int|null $installations_count
 * @property-read Collection<int, LicenseOption> $licenseOptions
 * @property-read int|null $license_options_count
 * @property-read Collection<int, LicenseOption> $options
 * @property-read int|null $options_count
 * @property-read Order|null $order
 * @property-read Product $product
 * @property-read User|null $user
 *
 * @method static Builder<static>|License active()
 * @method static Builder<static>|License newModelQuery()
 * @method static Builder<static>|License newQuery()
 * @method static Builder<static>|License query()
 * @method static Builder<static>|License suspended()
 * @method static Builder<static>|License whereCreatedAt($value)
 * @method static Builder<static>|License whereId($value)
 * @method static Builder<static>|License whereLicenseCancelDate($value)
 * @method static Builder<static>|License whereLicenseCode($value)
 * @method static Builder<static>|License whereLicenseComments($value)
 * @method static Builder<static>|License whereLicenseDate($value)
 * @method static Builder<static>|License whereLicenseDomain($value)
 * @method static Builder<static>|License whereLicenseExpireDate($value)
 * @method static Builder<static>|License whereLicenseExpireEmailDate($value)
 * @method static Builder<static>|License whereLicenseIp($value)
 * @method static Builder<static>|License whereLicenseLimit($value)
 * @method static Builder<static>|License whereLicenseMachineId($value)
 * @method static Builder<static>|License whereLicenseOrderNumber($value)
 * @method static Builder<static>|License whereLicenseRequireDomain($value)
 * @method static Builder<static>|License whereLicenseStatus($value)
 * @method static Builder<static>|License whereLicenseSupportDate($value)
 * @method static Builder<static>|License whereLicenseSupportEmailDate($value)
 * @method static Builder<static>|License whereLicenseUpdatesDate($value)
 * @method static Builder<static>|License whereLicenseUpdatesEmailDate($value)
 * @method static Builder<static>|License whereProductId($value)
 * @method static Builder<static>|License whereUpdatedAt($value)
 * @method static Builder<static>|License whereUserId($value)
 *
 * @mixin \Eloquent
 */
class License extends Model
{
    protected $table = 'licenses';

    protected $fillable = [
        'product_id',
        'user_id',
        'license_code',
        'license_order_number',
        'license_ip',
        'license_machine_id',
        'license_domain',
        'license_require_domain',
        'license_limit',
        'license_date',
        'license_cancel_date',
        'license_expire_date',
        'license_expire_email_date',
        'license_updates_date',
        'license_updates_email_date',
        'license_support_date',
        'license_support_email_date',
        'license_comments',
        'license_status',
    ];

    #[Override]
    protected static function booted(): void
    {
        // The old update/support columns are still written in many places; their grants follow here.
        static::saved(function (License $license): void {
            $columns = array_column(LegacyDates::COLUMNS, 0);
            if ($license->wasRecentlyCreated || $license->wasChanged($columns)) {
                resolve(EntitlementService::class)->syncLegacyDates($license);
            }
            if ($license->wasChanged('license_status')) { // an update, never the first save
                resolve(CloudEvents::class)->statusChanged($license);
            }
            // The record carries all three (agents in the code's last four digits, expires.license,
            // status): a product only takes a record with a higher version, and a cloud tenant needs it pushed.
            if (! $license->wasRecentlyCreated && $license->wasChanged(['license_code', 'license_expire_date', 'license_status'])) {
                resolve(EntitlementService::class)->changed($license);
            }
        });
    }

    /**
     * @return HasMany<Grant, $this>
     */
    public function grants(): HasMany
    {
        return $this->hasMany(Grant::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * The order this license was issued against (licenses.license_order_number = orders.number).
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'license_order_number', 'number');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<Installation, $this>
     */
    public function installations(): HasMany
    {
        return $this->hasMany(Installation::class, 'license_code', 'license_code');
    }

    /**
     * @return HasMany<LicenseCallback, $this>
     */
    public function callbacks(): HasMany
    {
        return $this->hasMany(LicenseCallback::class, 'license_code', 'license_code');
    }

    /**
     * @return HasMany<LicenseOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(LicenseOption::class, 'option_group', 'id');
    }

    /**
     * @return HasMany<Model, Model>
     */
    public function licenseOptions(): HasMany
    {
        return $this->options(); // @phpstan-ignore return.type
    }

    public function isActive(): bool
    {
        return $this->license_status === 1;
    }

    public function isExpired(): bool
    {
        return ! empty($this->license_expire_date) && $this->license_expire_date < now()->toDateTimeString();
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function active(Builder $query): mixed
    {
        return $query->where('license_status', 1);
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function suspended(Builder $query): mixed
    {
        return $query->where('license_status', 2);
    }

    /**
     * Installation/callback counts for the license's own product only. Add-ons covered by
     * this license (license_plugins) install under the same code with their own product_id,
     * and the install limit is per product — so counting them would overstate the usage.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withUsage(Builder $query): mixed
    {
        $ownProduct = fn ($q) => $q->whereColumn($q->getModel()->getTable().'.product_id', 'licenses.product_id');

        return $query->withCount(['installations as installation_counts' => $ownProduct, 'callbacks as call_backs_count' => $ownProduct])
            ->withMax(['callbacks as latest_call_backs' => $ownProduct], 'callback_date_time');
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'license_require_domain' => 'boolean',
            'license_limit' => 'integer',
            'license_status' => 'integer',
            'version' => 'integer',
            'product_id' => 'integer',
            'user_id' => 'integer',
        ];
    }
}
