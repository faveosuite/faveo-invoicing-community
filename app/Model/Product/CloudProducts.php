<?php

namespace App\Model\Product;

use App\BaseModel;
use App\Traits\SystemActivityLogsTrait;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

/**
 * @property int $id
 * @property int $cloud_product
 * @property string $cloud_product_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Activity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read Product $product
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CloudProducts newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CloudProducts newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CloudProducts query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CloudProducts whereCloudProduct($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CloudProducts whereCloudProductKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CloudProducts whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CloudProducts whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CloudProducts whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class CloudProducts extends BaseModel
{
    use SystemActivityLogsTrait;

    protected $table = 'cloud_products';

    // BaseModel declares $fillable = ['api_key'], which takes precedence over an
    // empty $guarded — without this override, only 'api_key' is mass-assignable.
    protected $fillable = [];

    protected $guarded = [];

    protected string $logName = 'cloud';

    protected string $logNameColumn = 'cloud_product';

    /**
     * @var array<mixed>
     */
    protected array $logAttributes = [
        'cloud_product', 'cloud_product_key',
    ];

    /**
     * @var array<mixed>
     */
    protected array $logUrl = [
        'segments' => ['admin', 'settings', 'cloud-details'],
    ];

    /**
     * @return array<mixed>
     */
    protected function getMappings(): array
    {
        return [
            'cloud_product' => ['Product Name', fn ($value) => Product::find($value)?->name], // @phpstan-ignore property.notFound
            'cloud_product_key' => ['Product Key', fn ($value) => $value],
        ];
    }

    public function getLogNameColumn(): mixed
    {
        return Product::find($this->cloud_product)->name
            ?? $this->cloud_product;
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'cloud_product');
    }
}
