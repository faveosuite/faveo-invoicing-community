<?php

declare(strict_types=1);

namespace App\Billing\Payments;

use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A card or mandate a gateway keeps for a customer.
 *
 * @property int $id
 * @property int $user_id
 * @property string $gateway lower-case gateway name
 * @property string $type card|upi|emandate
 * @property string $gateway_customer_ref
 * @property string $gateway_method_ref
 * @property string|null $brand
 * @property string|null $last4
 * @property int|null $exp_month
 * @property int|null $exp_year
 * @property string|null $mandate_ref
 * @property int|null $mandate_max_minor
 * @property string|null $mandate_currency
 * @property string|null $mandate_status active|pending|paused|revoked|expired
 * @property CarbonImmutable|null $mandate_expires_at
 * @property string|null $fingerprint
 * @property bool $off_session_capable
 * @property string $status active|invalid|removed
 * @property bool $is_default
 * @property-read User|null $user
 */
class PaymentMethod extends Model
{
    public const string ACTIVE = 'active';

    public const string INVALID = 'invalid';

    public const string REMOVED = 'removed';

    protected $table = 'payment_methods';

    protected $fillable = ['user_id', 'gateway', 'type', 'gateway_customer_ref', 'gateway_method_ref', 'brand', 'last4', 'exp_month', 'exp_year',
        'mandate_ref', 'mandate_max_minor', 'mandate_currency', 'mandate_status', 'mandate_expires_at', 'off_session_capable', 'fingerprint', 'status', 'is_default'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'exp_month' => 'integer',
            'exp_year' => 'integer',
            'mandate_max_minor' => 'integer',
            'mandate_expires_at' => 'immutable_date',
            'off_session_capable' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Whether billing may charge this method for $amountMinor in $currency without the customer. */
    public function isUsableFor(string $currency, int $amountMinor): bool
    {
        if ($this->status !== self::ACTIVE || ! $this->off_session_capable) {
            return false;
        }
        if ($this->mandate_status !== null && $this->mandate_status !== 'active') {
            return false;
        }
        if ($this->mandate_currency !== null && strtoupper($this->mandate_currency) !== strtoupper($currency)) {
            return false;
        }

        return $this->mandate_max_minor === null || $amountMinor <= $this->mandate_max_minor;
    }

    /** The day after which this method can no longer be charged (card expiry or mandate end), if known. */
    public function usableUntil(): ?CarbonImmutable
    {
        if ($this->mandate_expires_at !== null) {
            return $this->mandate_expires_at;
        }
        if ($this->exp_year !== null && $this->exp_month !== null) {
            return CarbonImmutable::create($this->exp_year, $this->exp_month, 1)?->endOfMonth()->startOfDay();
        }

        return null;
    }

    /** "Visa •••• 4242", "UPI mandate", "HDFC e-mandate". */
    public function label(): string
    {
        $brand = $this->brand !== null ? ucfirst($this->brand) : null;

        return match (true) {
            $this->last4 !== null => trim(($brand ?? 'Card').' •••• '.$this->last4),
            $this->type === 'upi' => 'UPI mandate',
            $this->type === 'emandate' => trim(($brand ?? 'Bank').' e-mandate'),
            default => $brand ?? ucfirst($this->type),
        };
    }
}
