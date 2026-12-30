<?php

namespace App\Model\Payment;

use App\BaseModel;
use App\Model\Product\Entitlement;
use App\Model\Product\Product;
use App\Services\EntitlementSalesService;
use App\Services\EntitlementService;
use App\Traits\SystemActivityLogsTrait;
use DB;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Override;
use Spatie\Activitylog\Models\Activity;

/**
 * @property int $id
 * @property string $name
 * @property int $product
 * @property int $allow_tax
 * @property string|null $days
 * @property int $status
 * @property bool $is_trial
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Activity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read Collection<int, Entitlement> $entitlements
 * @property-read int|null $entitlements_count
 * @property-read Collection<int, Period> $periods
 * @property-read int|null $periods_count
 * @property-read Collection<int, PlanPrice> $planPrice
 * @property-read int|null $plan_price_count
 * @property-read Product|null $productRelation
 *
 * @method static Builder<static>|Plan cloudPlanChangeOptions(Product $product)
 * @method static \Database\Factories\Model\Payment\PlanFactory factory($count = null, $state = [])
 * @method static Builder<static>|Plan newModelQuery()
 * @method static Builder<static>|Plan newQuery()
 * @method static Builder<static>|Plan query()
 * @method static Builder<static>|Plan whereAllowTax($value)
 * @method static Builder<static>|Plan whereCreatedAt($value)
 * @method static Builder<static>|Plan whereDays($value)
 * @method static Builder<static>|Plan whereId($value)
 * @method static Builder<static>|Plan whereName($value)
 * @method static Builder<static>|Plan whereProduct($value)
 * @method static Builder<static>|Plan whereStatus($value)
 * @method static Builder<static>|Plan whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Plan extends BaseModel
{
    /**
     * @use HasFactory<Factory>
     */
    use HasFactory;

    use SystemActivityLogsTrait;

    protected $table = 'plans';

    protected $fillable = ['name', 'product', 'allow_tax', 'days', 'status', 'is_trial'];

    protected $casts = ['is_trial' => 'boolean'];

    protected string $logName = 'plan';

    protected string $logNameColumn = 'name';

    /**
     * @var array<mixed>
     */
    protected array $logAttributes = [
        'name', 'product', 'allow_tax', 'days', 'status',
    ];

    /**
     * @var array<mixed>
     */
    protected array $logUrl = [
        'segments' => ['admin', 'products', 'plans', ':id', 'edit'],
    ];

    /**
     * @return array<mixed>
     */
    protected function getMappings(): array
    {
        return [
            'name' => ['Plan Name', fn ($value) => $value],
            'product' => ['Product', fn ($value) => Product::find($value)?->name], // @phpstan-ignore property.notFound
            'allow_tax' => ['Allow Tax', fn ($value): array|string => $value === 1 ? __('message.yes') : __('message.no')],
            'days' => ['Plan Days', fn ($value) => $value],
            'status' => ['Status', fn ($value): array|string => $value === 1 ? __('message.active') : __('message.inactive')],
        ];
    }

    /**
     * @return HasMany<PlanPrice, $this>
     */
    public function planPrice(): HasMany
    {
        return $this->hasMany(PlanPrice::class);
    }

    /**
     * Products offering a free trial now: an active trial plan, set on the pricing page. The one
     * place that decides whether a trial is on, for every way in (store card, menu, home page).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function activeTrial(Builder $query): void
    {
        $query->where('is_trial', true)->where('status', 1)
            ->whereHas('productRelation', fn ($q) => $q->where('hidden', '!=', 1));
    }

    /**
     * Plans a client may renew onto: the same product, active, not its free trial, with a
     * renewal price in the currency, and the same kind (one-time stays one-time, recurring
     * stays recurring). The renew popup lists these and the renew endpoint accepts only these.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function renewableFor(Builder $query, int $productId, bool $oneTime, string $currency): void
    {
        $query->where('product', $productId)
            ->where('status', 1)
            ->where('is_trial', false)
            ->when(
                $oneTime,
                fn ($q) => $q->whereHas('periods', fn ($p) => $p->where('kind', Period::ONE_TIME)),
                fn ($q) => $q->whereDoesntHave('periods', fn ($p) => $p->where('kind', Period::ONE_TIME)),
            )
            ->whereHas('planPrice', fn ($q) => $q->where('currency', $currency)->where('renew_price', '!=', '0'))
            // A plan charging for every agent needs an agent price in the currency, or agents are free.
            // One with unlimited agents (an empty Agents value) charges for none, so needs no price.
            ->where(fn ($q) => $q
                ->whereDoesntHave('entitlements', fn ($e) => $e->where('code', 'agents')->whereNotNull('plan_entitlements.value'))
                ->orWhereExists(fn ($e) => $e->from('entitlement_prices')
                    ->join('entitlements', 'entitlements.id', '=', 'entitlement_prices.entitlement_id')
                    ->where('entitlements.code', 'agents')
                    ->whereColumn('entitlement_prices.plan_id', 'plans.id')
                    ->where('entitlement_prices.currency', $currency)));
    }

    /**
     * Plans a cloud order on $product can switch to: another cloud product's plan, priced to
     * renew, and not a free trial. Extras (agents too) follow the order there by the plan-change
     * carry rule (EntitlementSalesService::carriedNumbers). The client's plan list and the
     * plan-change endpoints both read this, so only listed plans can be bought.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function cloudPlanChangeOptions(Builder $query, Product $product): void
    {
        $query->where('product', '!=', $product->id)
            ->whereHas('productRelation', fn (\Illuminate\Contracts\Database\Query\Builder $q) => $q->whereIn('id', cloudPopupProducts()))
            ->whereHas('planPrice', fn (\Illuminate\Contracts\Database\Query\Builder $q) => $q->where('renew_price', '!=', 0))
            ->where('is_trial', false);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function productRelation(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product', 'id');
    }

    /**
     * The plan as a buyer sees it in one currency: what it costs now (after the offer), what it
     * cost before, the offer, and what it renews at. The store's cards and the cart's plan picker
     * both read this, and the price is the one the cart charges (EntitlementSalesService).
     * $withFirstAgent (the store): a plan that includes no agents is sold with at least one, so its
     * price counts that one. The cart lists it as its own line.
     * Null when the plan has no price in the currency. Load `planPrice` and `periods` first.
     *
     * @return array{id: int, term: string, term_order: int, price_raw: float, price: string|null, original: string|null, offer_pct: int, renew: string|null, per_month: string|null, original_per_month: string|null, one_time: bool, free: bool, note: string|null}|null
     */
    public function offer(string $currency, bool $withFirstAgent = false): ?array
    {
        $row = $this->planPrice->firstWhere('currency', $currency);
        if (! $row) {
            return null;
        }
        $sales = resolve(EntitlementSalesService::class);
        $price = $sales->planPrice($row, 'purchase');
        $renew = $sales->planPrice($row, 'renewal');
        $list = (float) $row->add_price;
        if ($withFirstAgent && EntitlementService::includedAgents($this) === 0) {
            $agents = EntitlementService::agents();
            $price += (float) $agents->priceIn($currency, $this);
            $renew += (float) $agents->priceIn($currency, $this, 'renewal');
            $list += (float) $agents->priceIn($currency, $this, 'list');
        }
        $offerPct = (int) round((float) ($row->offer_price ?? 0));
        // A plan with no period and no days (a service sold per issue) is a one-time buy too
        $oneTime = $this->isOneTime();
        $free = $price == 0;
        $onOffer = $offerPct > 0 && ! $free;
        $months = intdiv((int) ($this->periods->first()->days ?? $this->days), 30);
        $money = fn (float $v): string => currencyFormat($v, $currency, includeSymbol: false);

        return [
            'id' => (int) $this->id,
            'term' => $this->periodLabel(),
            // Orders terms: shortest first, one-time last (its days are only the updates window)
            'term_order' => $oneTime ? PHP_INT_MAX : (int) ($this->periods->first()->days ?? $this->days),
            'price_raw' => $price,
            'price' => $free ? null : $money($price),
            'original' => $onOffer ? $money($list) : null,
            'original_raw' => $onOffer ? $list : null,
            'offer_pct' => $free ? 0 : $offerPct,
            'renew' => $this->renewsAtAnotherPrice($price, $renew) ? $money($renew) : null,
            // Longer terms also show what that comes to a month
            'per_month' => $perMonth = ! $oneTime && ! $free && $months > 1 ? $money($price / $months) : null,
            'original_per_month' => $perMonth !== null && $offerPct > 0 ? $money($list / $months) : null,
            'one_time' => $oneTime,
            'interval_months' => $this->intervalMonths(),
            'free' => $free,
            // The admin's note on this price ("Billed yearly"), shown under it on the store card
            'note' => $row->price_description ?: null,
        ];
    }

    /**
     * Whether to tell the buyer what it renews at: a one-time or free plan doesn't renew, and
     * "renews at" the price just paid says nothing. ponytail: within 1 unit counts as the
     * same, as admins round renewal prices (8,324 against 8,323.20 after a 10% offer).
     */
    private function renewsAtAnotherPrice(float $price, float $renew): bool
    {
        return ! $this->isOneTime() && $price != 0 && $renew != 0 && abs($renew - $price) >= 1;
    }

    /**
     * How long the plan runs, as the admin lists show it. The chosen period ("One Time") beats
     * the days, which on a one-time plan are only the updates window; else the days ("1 Month");
     * with neither (a service sold per issue) it is a one-time buy.
     * Load `periods` first when listing many plans.
     */
    /**
     * Bought once (its days are only the updates window). Read from the period's kind, never its
     * name; an old plan with no period is one-time when it has no days.
     */
    public function isOneTime(): bool
    {
        $period = $this->periods->first();

        return $period instanceof Period ? $period->kind === Period::ONE_TIME : (int) $this->days <= 0;
    }

    /** How many months each renewal covers, or null when the plan does not renew (a free trial ends). Old plans with no period follow their days. */
    public function intervalMonths(): ?int
    {
        if ($this->is_trial) {
            return null;
        }
        $period = $this->periods->first();

        return $period instanceof Period ? $period->intervalMonths() : \App\Billing\Subscriptions\BillingPeriod::intervalMonths((int) $this->days);
    }

    /** Whether the plan is billed again every period. */
    public function renews(): bool
    {
        return $this->intervalMonths() !== null;
    }

    public function periodLabel(): string
    {
        return $this->periods->first()->name ?? formatDays((int) $this->days) ?? 'One Time';
    }

    /**
     * @return BelongsToMany<Model, Model, Pivot, string>
     */
    public function periods(): BelongsToMany
    {
        return $this->belongstoMany(Period::class, 'plans_periods_relation')->withTimestamps(); // @phpstan-ignore return.type
    }

    /** The plan's billing period (periods.id); prices for extras are set per period. */
    public function periodId(): ?int
    {
        $id = $this->periods()->value('periods.id');

        return $id === null ? null : (int) $id;
    }

    #[Override]
    public function delete()
    {
        return DB::transaction(function () {
            $this->planPrice()->delete();
            $this->periods()->detach();

            return parent::delete();
        });
    }

    /**
     * The features this plan includes, with its value (pivot `value`, stored form; null = the
     * feature's default).
     *
     * @return BelongsToMany<Entitlement, $this, Pivot>
     */
    public function entitlements(): BelongsToMany
    {
        return $this->belongsToMany(Entitlement::class, 'plan_entitlements')->withPivot('value')->withTimestamps();
    }
}
