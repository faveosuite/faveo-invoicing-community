<?php

declare(strict_types=1);

namespace App\Model\Order;

use App\License\Models\License;
use App\Model\Product\Entitlement;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * An extra an order bought on top of its plan: `quantity` units at `unit_price` per billing
 * period. `renew_quantity` holds a reduction or cancellation that applies at the next renewal.
 *
 * @property int $id
 * @property int $order_id
 * @property int $entitlement_id
 * @property int $quantity
 * @property int|null $renew_quantity
 * @property string $unit_price
 * @property string $currency
 * @property int|null $period_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Entitlement $entitlement
 * @property-read Order $order
 *
 * @mixin \Eloquent
 */
class OrderEntitlement extends Model
{
    protected $fillable = ['order_id', 'entitlement_id', 'quantity', 'renew_quantity', 'unit_price', 'currency', 'period_id'];

    #[Override]
    protected static function booted(): void
    {
        // The order's grants follow what was bought: on its license, or on the subscription for a service.
        $sync = function (OrderEntitlement $extra): void {
            $number = Order::whereKey($extra->order_id)->value('number');
            $licenses = $number !== null ? License::where('license_order_number', (string) $number)->get() : collect();
            $owners = $licenses->isNotEmpty() ? $licenses : Subscription::where('order_id', $extra->order_id)->get();
            $owners->each(fn (License|Subscription $owner) => resolve(EntitlementService::class)->syncExtras($owner));
        };
        static::saved($sync);
        static::deleted($sync);
    }

    /**
     * @return BelongsTo<Entitlement, $this>
     */
    public function entitlement(): BelongsTo
    {
        return $this->belongsTo(Entitlement::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Units billed at the next renewal. */
    public function renewingQuantity(): int
    {
        return $this->renew_quantity ?? $this->quantity;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'entitlement_id' => 'integer',
            'quantity' => 'integer',
            'renew_quantity' => 'integer',
            'unit_price' => 'decimal:4',
            'period_id' => 'integer',
        ];
    }
}
