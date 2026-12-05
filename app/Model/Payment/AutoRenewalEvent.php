<?php

declare(strict_types=1);

namespace App\Model\Payment;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One fact about an auto-renewal: a gateway event, or a manager/reconciler action.
 * (gateway, charge_key) is unique, so a repeated webhook is recorded once.
 *
 * @property int $id
 * @property int $auto_renewal_id
 * @property string $gateway
 * @property string $type
 * @property string $charge_key
 * @property int|null $amount_minor
 * @property string|null $currency
 * @property \Illuminate\Support\Carbon|null $period_end
 * @property string|null $reason
 * @property string $source
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class AutoRenewalEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['period_end' => 'datetime', 'amount_minor' => 'integer'];

    /** @return BelongsTo<AutoRenewal, $this> */
    public function autoRenewal(): BelongsTo
    {
        return $this->belongsTo(AutoRenewal::class);
    }
}
