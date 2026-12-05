<?php

declare(strict_types=1);

namespace App\Model\Payment;

use App\Plugins\Payment\Dto\PaymentResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One row per payment the customer started at a gateway (invoice or open payment),
 * so every charge the gateway reports can be traced back to what it was for.
 *
 * @property int $id
 * @property string $payable_type
 * @property int $payable_id
 * @property int|null $user_id
 * @property string $gateway
 * @property string $gateway_reference
 * @property int $amount_minor
 * @property string $currency
 * @property string $credit_applied
 * @property string $status
 * @property string|null $status_reason
 * @property string|null $gateway_charge_id
 */
class PaymentAttempt extends Model
{
    public const STARTED = 'started';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const ABANDONED = 'abandoned';

    public const NEEDS_REVIEW = 'needs_review';

    public const REFUNDED = 'refunded';

    protected $fillable = [
        'payable_type', 'payable_id', 'user_id', 'gateway', 'gateway_reference', 'amount_minor',
        'currency', 'credit_applied', 'status', 'status_reason', 'gateway_charge_id',
    ];

    protected $attributes = ['status' => self::STARTED];

    protected $casts = ['amount_minor' => 'integer'];

    /** @return MorphTo<Model, $this> */
    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    /** The attempt this gateway result belongs to: Stripe PaymentIntent id or Razorpay order id. */
    public static function matching(string $gateway, PaymentResult $result): ?self
    {
        $references = array_values(array_filter(
            [$result->reference, $result->raw['id'] ?? null, $result->raw['order_id'] ?? null, $result->raw['payment_intent'] ?? null],
            fn ($ref): bool => is_string($ref) && $ref !== '',
        ));

        return $references === []
            ? null
            : self::where('gateway', strtolower($gateway))->whereIn('gateway_reference', $references)->first();
    }
}
