<?php

namespace App\Model\Product;

use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Traits\SystemActivityLogsTrait;
use App\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Override;
use Spatie\Activitylog\Models\Activity;

/**
 * @property int $id
 * @property int $user_id
 * @property int $plan_id
 * @property int $order_id
 * @property int $quantity
 * @property Carbon|null $ends_at
 * @property int $deny_after_subscription
 * @property string $version
 * @property int $product_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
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

    protected $fillable = ['name', 'description', 'days', 'ends_at',
        'user_id', 'plan_id', 'order_id', 'deny_after_subscription', 'version', 'product_id', 'version_updated_at', 'is_subscribed', 'is_deleted',
        'billing_status', 'collection', 'payment_method_id', 'current_period_start', 'current_period_end', 'billing_anchor_day',
        'cancel_at', 'cancel_requested_at', 'cancel_reason', 'dunning_exempt', 'needs_attention_at', 'legacy_gateway_subscription_id'];

    protected string $logName = 'subscriptions';

    protected string $logNameColumn = 'Subscription';

    /**
     * @var array<mixed>
     */
    protected array $logAttributes = [
        'name', 'description', 'days', 'ends_at',
        'user_id', 'plan_id', 'order_id', 'deny_after_subscription', 'version', 'product_id', 'version_updated_at', 'is_subscribed', 'is_deleted',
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
            'user_id' => ['User', fn ($value) => User::find($value)?->name], // @phpstan-ignore property.notFound
            'plan_id' => ['Plan', fn ($value) => Plan::find($value)?->name], // @phpstan-ignore property.notFound
            'order_id' => ['Order', fn ($value) => $value ? Order::find($value)?->number : 'No Order'], // @phpstan-ignore property.notFound
            'deny_after_subscription' => ['Deny After Subscription', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'version' => ['Version', fn ($value) => $value],
            'product_id' => ['Product', fn ($value) => Product::find($value)?->name], // @phpstan-ignore property.notFound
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

    /** @return HasMany<Grant, $this> the order's date features (updates, support, or any the admin defined) */
    public function dateGrants(): HasMany
    {
        return $this->hasMany(Grant::class)->where('source', Grant::DATE);
    }

    /**
     * When each date feature ends, by code (null = never). A licensed order's grants sit on its license
     * too; that copy wins over an older one kept on the subscription alone.
     *
     * @return array<string, Carbon|null>
     */
    public function featureEnds(): array
    {
        $ends = [];
        foreach ($this->dateGrants->sortBy(fn (Grant $g): int => $g->license_id === null ? 1 : 0) as $grant) {
            if (! array_key_exists($grant->code, $ends)) {
                $ends[$grant->code] = $grant->ends_at;
            }
        }

        return $ends;
    }

    public function featureEnd(string $code): ?Carbon
    {
        return $this->featureEnds()[$code] ?? null;
    }

    /**
     * When the current paid term ends: the subscription end, or, on a one-time (lifetime) plan whose
     * subscription never ends, the last date feature to end (updates, support…), which a renewal extends.
     */
    public function termEndsAt(): ?Carbon
    {
        return $this->ends_at ?? collect($this->featureEnds())->filter()->max()?->copy()->endOfDay(); // a feature runs through its last day
    }

    /**
     * Same as termEndsAt(), as SQL over `subscriptions`, for lists and filters ('date' = Grant::DATE).
     *
     * @return literal-string
     */
    public static function termEndSql(): string
    {
        return "COALESCE(subscriptions.ends_at, (SELECT TIMESTAMP(MAX(g.ends_at), '23:59:59') FROM grants g WHERE g.subscription_id = subscriptions.id AND g.source = 'date'))";
    }

    /** Nothing to renew when the subscription and every date feature never end, e.g. a lifetime plan with lifetime updates. */
    public function canRenew(): bool
    {
        return filled($this->ends_at) || collect($this->featureEnds())->filter()->isNotEmpty();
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

    /** Renewals are charged automatically right now: the customer turned it on and no admin switch has paused it. */
    public function chargesAutomatically(): bool
    {
        return $this->collection === 'auto' && ! $this->autoCollectionPaused();
    }

    /**
     * How the next renewal is collected, as the admin order list shows it: 'auto' (charged to the
     * saved method), 'paused' (the customer chose auto, but an admin switch is off: pay links
     * meanwhile), 'manual' (the customer pays a link), or null when there is nothing to renew.
     *
     * @return 'auto'|'paused'|'manual'|null
     */
    public function renewalMode(): ?string
    {
        return match (true) {
            ! $this->canRenew() => null,
            $this->collection !== 'auto' => 'manual',
            $this->autoCollectionPaused() => 'paused',
            default => 'auto',
        };
    }

    /**
     * Same rule as renewalMode(), as a query: the switches are read once, then matched on the
     * gateway of each subscription's saved method (a missing method falls back to the main switch,
     * as autoCollectionPaused() does).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Subscription>  $query
     */
    public function scopeRenewalMode(\Illuminate\Database\Eloquent\Builder $query, string $mode): void
    {
        if ($mode === 'manual') {
            $query->where(fn ($q) => $q->whereNull('subscriptions.collection')->orWhere('subscriptions.collection', '!=', 'auto'));

            return;
        }

        $query->where('subscriptions.collection', 'auto');
        $mainSwitchOn = (bool) Setting::find(1)?->autorenewal_status;
        $offGateways = \App\Billing\Payments\PaymentMethod::query()->distinct()->pluck('gateway')
            ->reject(fn ($gateway): bool => StatusSetting::autoRenewalEnabledFor((string) $gateway))->values()->all();
        $offMethods = \App\Billing\Payments\PaymentMethod::whereIn('gateway', $offGateways)->select('id');

        match (true) {
            // With the main switch off, every gateway is off: all of them are paused.
            $mode === 'paused' => $mainSwitchOn ? $query->whereIn('subscriptions.payment_method_id', $offMethods) : null,
            $mode === 'auto' && $mainSwitchOn => $query->where(fn ($q) => $q->whereNull('subscriptions.payment_method_id')
                ->orWhereNotIn('subscriptions.payment_method_id', $offMethods)),
            default => $query->whereRaw('0 = 1'),
        };
    }

    /**
     * The customer chose auto-renewal, but the admin has it off (everywhere, or for the gateway of the saved
     * method). Renewals go out as pay links meanwhile; the customer's choice stays and charging resumes when
     * the switch is back on.
     */
    public function autoCollectionPaused(): bool
    {
        if ($this->collection !== 'auto') {
            return false;
        }
        $gateway = $this->paymentMethod()?->gateway;

        return $gateway !== null ? ! StatusSetting::autoRenewalEnabledFor($gateway) : ! (bool) Setting::find(1)?->autorenewal_status;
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
