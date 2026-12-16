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
 * @property string|null $gateway_reference
 * @property int $amount_minor
 * @property string $currency
 * @property string $credit_applied
 * @property string $status
 * @property string|null $status_reason
 * @property string|null $gateway_charge_id
 * @property string|null $idempotency_key billing engine charges only
 * @property int|null $payment_method_id
 * @property string|null $trigger auto|retry|customer|admin (billing engine charges only)
 * @property string|null $outcome a ChargeOutcome value, or expired
 * @property string|null $decline_code
 * @property bool $hard_decline
 * @property string|null $action_url
 * @property \Illuminate\Support\Carbon|null $action_expires_at
 * @property \Illuminate\Support\Carbon|null $next_retry_at
 * @property int $attempt_no
 * @property \Illuminate\Support\Carbon|null $resolved_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class PaymentAttempt extends Model
{
    public const STARTED = 'started';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const ABANDONED = 'abandoned';

    public const NEEDS_REVIEW = 'needs_review';

    public const REFUNDED = 'refunded';

    /** A billing engine charge on a saved method that has no final answer yet (never picked up by payments:reconcile). */
    public const COLLECTING = 'collecting';

    /** An approval link that ran out: the attempt no longer blocks the next charge. */
    public const EXPIRED = 'expired';

    protected $fillable = [
        'payable_type', 'payable_id', 'user_id', 'gateway', 'gateway_reference', 'amount_minor',
        'currency', 'credit_applied', 'status', 'status_reason', 'gateway_charge_id',
        'idempotency_key', 'payment_method_id', 'trigger', 'outcome', 'decline_code', 'hard_decline', 'action_url',
        'action_expires_at', 'next_retry_at', 'attempt_no', 'resolved_at',
    ];

    protected $attributes = ['status' => self::STARTED];

    protected $casts = ['amount_minor' => 'integer', 'payment_method_id' => 'integer', 'hard_decline' => 'boolean', 'attempt_no' => 'integer',
        'action_expires_at' => 'datetime', 'next_retry_at' => 'datetime', 'resolved_at' => 'datetime'];

    /** A billing engine charge that may still take money: no new charge for the same invoice may start. */
    public function blocksNewCharge(): bool
    {
        $outcome = $this->outcome !== null ? \App\Plugins\Payment\Dto\ChargeOutcome::tryFrom($this->outcome) : null;
        if ($this->trigger === null || $this->status !== self::COLLECTING) {
            return false;
        }
        if ($outcome === null) {
            return true; // sent (or being sent), no answer recorded yet
        }
        if ($outcome === \App\Plugins\Payment\Dto\ChargeOutcome::RequiresAction && $this->action_expires_at !== null && $this->action_expires_at->isPast()) {
            return false;
        }

        return $outcome->blocksNewCharge();
    }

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
