<?php

namespace App\Model\Product;

use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Traits\SystemActivityLogsTrait;
use App\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;
use Spatie\Activitylog\Models\Activity;

/**
 * @property int $id
 * @property int $user_id
 * @property int $plan_id
 * @property int $order_id
 * @property int $quantity
 * @property string|null $update_ends_at
 * @property Carbon|null $ends_at
 * @property int $deny_after_subscription
 * @property string $version
 * @property int $product_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $support_ends_at
 * @property string|null $version_updated_at
 * @property int|null $is_subscribed
 * @property int $is_deleted
 * @property \App\Billing\Subscriptions\BillingStatus $billing_status
 * @property string $collection auto|manual
 * @property int|null $payment_method_id
 * @property \Carbon\CarbonImmutable|null $current_period_start
 * @property \Carbon\CarbonImmutable|null $current_period_end
 * @property int|null $billing_anchor_day
 * @property \Carbon\CarbonImmutable|null $cancel_at
 * @property Carbon|null $cancel_requested_at
 * @property string|null $cancel_reason
 * @property bool $dunning_exempt
 * @property Carbon|null $needs_attention_at
 * @property string|null $legacy_gateway_subscription_id "gateway:id" of a pre-engine auto-renewal still at the gateway
 * @property-read Collection<int, Activity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read Order|null $order
 * @property-read Plan|null $plan
 * @property-read Product $product
 * @property-read User|null $user
 *
 * @method static \Database\Factories\Model\Product\SubscriptionFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereAutoRenewStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereDenyAfterSubscription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereEndsAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereIsDeleted($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereIsSubscribed($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereOrderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription wherePlanId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereQuantity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereRzpSubscription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereSubscribeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereSupportEndsAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereUpdateEndsAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Subscription whereVersionUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Subscription extends Model
{
    /**
     * @use HasFactory<Factory>
     */
    use HasFactory;

    use SystemActivityLogsTrait;

    protected $table = 'subscriptions';

    protected $fillable = ['name', 'description', 'days', 'ends_at', 'update_ends_at',
        'user_id', 'plan_id', 'order_id', 'deny_after_subscription', 'version', 'product_id', 'support_ends_at', 'version_updated_at', 'is_subscribed', 'is_deleted',
        'billing_status', 'collection', 'payment_method_id', 'current_period_start', 'current_period_end', 'billing_anchor_day',
        'cancel_at', 'cancel_requested_at', 'cancel_reason', 'dunning_exempt', 'needs_attention_at', 'legacy_gateway_subscription_id'];

    protected string $logName = 'subscriptions';

    protected string $logNameColumn = 'Subscription';

    /**
     * @var array<mixed>
     */
    protected array $logAttributes = [
        'name', 'description', 'days', 'ends_at', 'update_ends_at',
        'user_id', 'plan_id', 'order_id', 'deny_after_subscription', 'version', 'product_id', 'support_ends_at', 'version_updated_at', 'is_subscribed', 'is_deleted',
    ];

    /**
     * @return array<mixed>
     */
    protected function getMappings(): array
    {
        return [
            'name' => ['Subscription Name', fn ($value) => $value],
            'description' => ['Description', fn ($value) => $value],
            'days' => ['Subscription Days', fn ($value) => $value],
            'ends_at' => ['Subscription End Date', fn ($value) => $value],
            'update_ends_at' => ['Update End Date', fn ($value) => $value],
            'user_id' => ['User', fn ($value) => User::find($value)?->name], // @phpstan-ignore property.notFound
            'plan_id' => ['Plan', fn ($value) => Plan::find($value)?->name], // @phpstan-ignore property.notFound
            'order_id' => ['Order', fn ($value) => $value ? Order::find($value)?->number : 'No Order'], // @phpstan-ignore property.notFound
            'deny_after_subscription' => ['Deny After Subscription', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'version' => ['Version', fn ($value) => $value],
            'product_id' => ['Product', fn ($value) => Product::find($value)?->name], // @phpstan-ignore property.notFound
            'support_ends_at' => ['Support End Date', fn ($value) => $value],
            'version_updated_at' => ['Version Updated At', fn ($value) => $value],
            'is_subscribed' => ['Is Subscribed', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'is_deleted' => ['Is Deleted', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
        ];
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function getLogUrl(mixed $id = null): ?string
    {
        return url('admin/orders/'.$this->order_id);
    }

    /** The date this subscription runs out: updates, else license, else support. */
    public function expiry(): ?Carbon
    {
        $date = $this->update_ends_at ?? $this->ends_at ?? $this->support_ends_at;

        return $date ? Carbon::parse($date) : null;
    }

    /**
     * Leaves out subscriptions whose renewal is past due: billing is still collecting from a paying
     * customer (reminders, retries), so they are not expired yet.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Subscription>  $query
     */
    public function scopeOutsideAutoRenewalGrace(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where(fn ($q) => $q->whereNull('subscriptions.billing_status')->orWhere('subscriptions.billing_status', '!=', 'past_due'));
    }

    /** Same rule as {@see scopeOutsideAutoRenewalGrace()}, for one subscription. */
    public function inAutoRenewalGrace(): bool
    {
        return $this->billing_status === \App\Billing\Subscriptions\BillingStatus::PastDue;
    }

    /**
     * Nothing to renew when license, updates and support never expire —
     * e.g. a one-time (lifetime) plan whose product has no expiring permissions.
     */
    /**
     * When the current paid term ends: the license expiry, or — on a one-time (lifetime) plan,
     * whose license never expires — the updates expiry, which is what a renewal extends there.
     */
    public function termEndsAt(): ?Carbon
    {
        return $this->ends_at ?? (filled($this->update_ends_at) ? Carbon::parse($this->update_ends_at) : null);
    }

    public function canRenew(): bool
    {
        return filled($this->ends_at) || filled($this->update_ends_at) || filled($this->support_ends_at);
    }

    // public function getEndsAtAttribute($value)
    // {
    //      $date1 = new DateTime($value);
    //     $tz = \Auth::user()->timezone()->first()->name;
    //     $date1->setTimezone(new DateTimeZone($tz));

    /** The saved card or mandate billing charges this subscription's renewals to. */
    public function paymentMethod(): ?\App\Billing\Payments\PaymentMethod
    {
        return $this->payment_method_id !== null ? \App\Billing\Payments\PaymentMethod::find($this->payment_method_id) : null;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'ends_at' => 'datetime',
            'billing_status' => \App\Billing\Subscriptions\BillingStatus::class,
            'current_period_start' => 'immutable_date',
            'current_period_end' => 'immutable_date',
            'cancel_at' => 'immutable_date',
            'cancel_requested_at' => 'datetime',
            'needs_attention_at' => 'datetime',
            'dunning_exempt' => 'boolean',
            'billing_anchor_day' => 'integer',
            'payment_method_id' => 'integer',
        ];
    }
}
