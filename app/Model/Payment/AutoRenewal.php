<?php

declare(strict_types=1);

namespace App\Model\Payment;

use App\Enums\AutoRenewalStatus;
use App\Model\Order\Order;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * An order's auto-renewal: the gateway subscription that renews it, and its state.
 *
 * @property int $id
 * @property int $order_id
 * @property int $user_id
 * @property string $gateway
 * @property AutoRenewalStatus|null $status
 * @property string|null $gateway_customer_id
 * @property string|null $gateway_subscription_id
 * @property string|null $gateway_payment_method_id
 * @property string|null $gateway_price_ref
 * @property array<string, mixed>|null $quote
 * @property \Illuminate\Support\Carbon|null $current_period_end
 * @property string|null $action_url
 * @property string|null $payment_method_label
 * @property string|null $status_reason
 * @property \Illuminate\Support\Carbon|null $last_event_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property int|null $replaces_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class AutoRenewal extends Model
{
    protected $table = 'auto_renewals';

    protected $guarded = ['id', 'live_order_id', 'pending_replacement_order_id'];

    protected $casts = [
        'status' => AutoRenewalStatus::class,
        'quote' => 'array',
        'current_period_end' => 'datetime',
        'last_event_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<AutoRenewalEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(AutoRenewalEvent::class)->orderByDesc('id');
    }

    /** @return BelongsTo<AutoRenewal, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    /** @param Builder<AutoRenewal> $query */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn('status', [AutoRenewalStatus::Active->value, AutoRenewalStatus::ActionRequired->value, AutoRenewalStatus::PastDue->value]);
    }

    /** @param Builder<AutoRenewal> $query */
    public function scopeV2(Builder $query): void
    {
        $query->whereNotNull('status');
    }

    /** Whether a v2 auto-renewal is charging or being set up for this order (manual renewal would charge twice). */
    public static function liveV2For(int $orderId): bool
    {
        return static::where('order_id', $orderId)
            ->where(fn (Builder $q) => $q->live()->orWhere('status', AutoRenewalStatus::SettingUp->value))->exists();
    }

    public const LIVE_V2_MESSAGE = 'Auto-renewal is on. Turn it off before renewing by hand.';

    /** The order's live row, or its setting_up row that replaces nothing. */
    public static function liveFor(int $orderId): ?self
    {
        return static::where('live_order_id', $orderId)->first();
    }

    /** Keeps subscriptions.is_subscribed (read by reports and the reminder cron) in step with the order's rows. */
    public function mirrorToSubscription(): void
    {
        $subscribed = static::where('order_id', $this->order_id)
            ->whereIn('status', [AutoRenewalStatus::SettingUp->value, AutoRenewalStatus::Active->value, AutoRenewalStatus::ActionRequired->value, AutoRenewalStatus::PastDue->value])
            ->exists();

        DB::table('subscriptions')->where('order_id', $this->order_id)->update(['is_subscribed' => $subscribed ? 1 : 0]);
    }
}
