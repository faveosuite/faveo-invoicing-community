<?php

declare(strict_types=1);

namespace App\Http\Controllers\Product;

use App\Http\Controllers\Controller;
use App\Model\Payment\Period;
use App\Model\Payment\Plan;
use App\Model\Product\Entitlement;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\DateRules;
use App\Services\EntitlementService;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A product's pricing, edited as one plan: its billing options (one plans row each: Monthly,
 * Yearly, One Time, the free trial), their prices per currency, and its features, set once.
 *
 * Orders, subscriptions and renewals keep pointing at the plans rows, so each billing option is
 * still saved as its own plan: the same features on every one, each with its own add-on prices
 * and date rules. The free trial gets the included features only, with its own agent count.
 */
class ProductPricingController extends Controller // NOSONAR - large class, kept whole: splitting it is a change of its own
{
    private const string NOT_NEGATIVE = 'min:0';

    public function __construct(private readonly EntitlementService $service)
    {
    }

    /** The pricing editor's data. */
    public function show(int $productId): JsonResponse
    {
        return successResponse('', $this->pricing(Product::findOrFail($productId)));
    }

    /** Saves the billing options, their prices and the features in one go; returns the fresh pricing. */
    public function save(Request $request, int $productId): JsonResponse
    {
        $product = Product::findOrFail($productId);
        $data = $this->validated($request, $product);

        DB::transaction(function () use ($product, $data): void {
            $plans = Plan::where('product', $product->id)->get()->keyBy('id');
            $this->removeDropped($plans, collect($data['terms'])->pluck('id')->filter()->all());

            $periods = Period::all()->keyBy('id');
            $features = Entitlement::whereIn('id', array_column($data['features'], 'id'))->get()->keyBy('id');
            $allowTax = (int) ($plans->first()->allow_tax ?? 0);

            foreach ($data['terms'] as $index => $term) {
                $plan = $this->saveTerm($product, $plans->get($term['id'] ?? 0), $term, $periods, $allowTax, $data['currencies']);
                try {
                    $this->service->savePlanFeatures($plan, $this->featureRows($plan, $term, $index, $data['features'], $features));
                } catch (ValidationException $e) {
                    // Say which billing option the problem is on.
                    throw ValidationException::withMessages(['features' => $this->termName($plan).': '.\Illuminate\Support\Arr::first(\Illuminate\Support\Arr::flatten($e->errors()))]);
                }
            }
        });

        return successResponse(__('message.saved-successfully'), $this->pricing($product->fresh() ?? $product));
    }

    /** Pushes the saved features to the live orders on every billing option. */
    public function apply(int $productId): JsonResponse
    {
        $count = Plan::where('product', Product::findOrFail($productId)->id)->get()
            ->sum(fn (Plan $plan): int => $this->service->applyPlanToOrders($plan));

        return successResponse(__('message.entitlement_applied', ['count' => $count]));
    }

    /** Every product with what it sells, for the plans list. */
    public function products(Request $request): JsonResponse
    {
        $search = (string) $request->input('search-query', '');
        $onSale = fn ($plan) => $plan->where('status', 1)->where('is_trial', false); // a trial alone sells nothing
        $products = Product::with(['planRelation.planPrice', 'planRelation.periods', 'groupRelation:id,name'])
            ->when($search !== '', fn ($q) => $q->where('name', 'like', likePattern($search)))
            ->when($request->filled('group'), fn ($q) => $q->where('group', $request->input('group')))
            ->when($request->filled('currency'), fn ($q) => $q->whereHas('planRelation.planPrice', fn ($p) => $p->where('currency', $request->input('currency'))))
            ->when($request->input('sale') === 'on', fn ($q) => $q->whereHas('planRelation', $onSale))
            ->when($request->input('sale') === 'off', fn ($q) => $q->whereDoesntHave('planRelation', $onSale))
            ->orderBy('name')
            ->paginate((int) $request->input('limit', 25));

        $products->getCollection()->transform(fn (Product $p): array => [
            'id' => $p->id,
            'name' => $p->name,
            'group_id' => $p->group,
            'group' => $p->groupRelation?->name,
            'hidden' => (bool) $p->hidden,
            'terms' => $this->sorted($p->planRelation)->map(fn (Plan $plan): array => [
                'id' => $plan->id,
                'name' => $this->termName($plan),
                'is_trial' => $plan->is_trial,
                'status' => (bool) $plan->status,
            ])->values(),
            'currencies' => $p->planRelation->flatMap(fn (Plan $plan) => $plan->planPrice->pluck('currency'))->unique()->values(),
            'warnings' => count($this->warnings($p->planRelation, [])),
        ]);

        return successResponse('', $products);
    }

    /** The product a plan belongs to, so links to an old plan page land on its product's pricing. */
    public function planProduct(int $planId): JsonResponse
    {
        return successResponse('', ['product_id' => (int) Plan::findOrFail($planId)->product]);
    }

    /**
     * Everything the pricing editor shows for one product.
     *
     * @return array<string, mixed>
     */
    private function pricing(Product $product): array
    {
        $plans = $this->sorted(Plan::with(['planPrice', 'periods'])->where('product', $product->id)->get());
        // plan id => [feature id => value]: what each option includes
        $values = DB::table('plan_entitlements')->whereIn('plan_id', $plans->modelKeys())->get()
            ->groupBy('plan_id')->map(fn ($rows) => $rows->pluck('value', 'entitlement_id'));
        $on = fn (Plan $plan): \Illuminate\Support\Collection => $values->get($plan->id) ?? collect();
        $prices = DB::table('entitlement_prices')->whereIn('plan_id', $plans->modelKeys())->get()->groupBy(['plan_id', 'entitlement_id']);
        $inUse = Subscription::whereIn('plan_id', $plans->modelKeys())->distinct()->pluck('plan_id')
            ->map(fn ($id): int => (int) $id)->all();

        // A feature is included when any paid option includes it; its value is the first such option's.
        // Each option's own setting is listed too, the trial's as well: it sets its own, as a customer
        // tries it before picking any plan. A feature only the trial gives still shows on the product.
        $paid = $plans->where('is_trial', false)->values();
        $included = collect();
        foreach ($paid->isEmpty() ? $plans->take(1) : $paid as $plan) {
            $included = $included->union($on($plan)); // union keeps the first option's value
        }
        $trialPlan = $plans->where('is_trial', true)->sortByDesc('status')->first(); // the one on offer first
        $onTrial = $trialPlan ? $on($trialPlan) : collect();
        $catalog = Entitlement::where(fn ($q) => $q->where('is_active', true)
            ->orWhereIn('id', DB::table('plan_entitlements')->whereIn('plan_id', $plans->modelKeys())->select('entitlement_id')))
            ->inCategoryOrder()->get();

        $amount = fn (mixed $value): ?float => $value === null ? null : (float) $value;
        $termPrices = fn (Plan $plan, int $entitlementId): array => ($prices[$plan->id][$entitlementId] ?? collect())
            ->mapWithKeys(fn ($p): array => [$p->currency => [
                'unit_price' => (float) $p->unit_price,
                'renew_price' => $amount($p->renew_price),
                'offer_percent' => $amount($p->offer_percent),
            ]])->all();

        $features = $catalog->where('type', '!=', 'date')
            ->map(fn (Entitlement $item): array => $this->featureData($item, $plans, $included, $onTrial, $termPrices, $on))->values();

        $dateFeatures = $catalog->where('type', 'date')->values();
        $dateIds = $dateFeatures->modelKeys();

        return [
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'group_id' => $product->group,
                'group' => $product->groupRelation?->name,
                'hidden' => (bool) $product->hidden,
                'is_cloud' => in_array($product->id, cloudPopupProducts()),
            ],
            'currencies' => $plans->flatMap(fn (Plan $p) => $p->planPrice->pluck('currency'))->unique()->values(),
            'periods' => $this->periods(),
            'terms' => $plans->map(fn (Plan $plan): array => [
                'id' => $plan->id,
                'name' => $this->termName($plan),
                'period_id' => $plan->is_trial ? null : $plan->periods->first()?->id,
                'days' => (int) $plan->days,
                'one_time' => $plan->isOneTime(),
                'is_trial' => $plan->is_trial,
                'status' => (bool) $plan->status,
                'in_use' => in_array($plan->id, $inUse, strict: true),
                'live_licenses' => $this->service->liveOrderCount($plan),
                'price_description' => $plan->planPrice->first()->price_description ?? '',
                'prices' => $plan->planPrice->mapWithKeys(fn ($p): array => [$p->currency => [
                    'add_price' => $p->add_price,
                    'renew_price' => $p->renew_price,
                    'offer_price' => $p->offer_price,
                ]]),
                'dates' => $dateFeatures->mapWithKeys(fn (Entitlement $item): array => [
                    $item->id => $on($plan)->has($item->id) ? DateRules::decode($on($plan)->get($item->id)) : null,
                ]),
            ])->values(),
            'features' => $features,
            'date_features' => $dateFeatures->map(fn (Entitlement $i): array => $i->only(['id', 'code', 'category', 'label', 'type', 'is_active']))->values(),
            // The paid options had different features before: saving makes them all like the first.
            'mixed' => $paid->map(fn (Plan $p): string => json_encode($on($p)->except($dateIds)->sortKeys()->all()) ?: '')->unique()->count() > 1,
            'warnings' => $this->warnings($plans, $features->all()),
        ];
    }

    /**
     * One feature as the editor shows it: how the product offers it, and what each billing option does with it.
     *
     * @param  Collection<int, Plan>  $plans
     * @param  \Illuminate\Support\Collection<int, mixed>  $included  what the paid options include: feature id => value
     * @param  \Illuminate\Support\Collection<int, mixed>  $onTrial  what the trial includes: feature id => value
     * @param  Closure(Plan, int): array<string, array<string, float|null>>  $termPrices  an option's prices for a feature id
     * @param  Closure(Plan): \Illuminate\Support\Collection<int, mixed>  $on  what an option includes
     * @return array<string, mixed>
     */
    private function featureData(Entitlement $item, Collection $plans, \Illuminate\Support\Collection $included, \Illuminate\Support\Collection $onTrial, Closure $termPrices, Closure $on): array
    {
        $sold = $plans->where('is_trial', false)->contains(fn (Plan $p): bool => $termPrices($p, $item->id) !== []);

        return [
            ...$item->only(['id', 'code', 'category', 'label', 'description', 'type', 'options', 'default_value', 'is_active']),
            'mode' => match (true) {
                $included->has($item->id) => 'included',
                $sold => 'optional',
                $onTrial->has($item->id) => 'included',
                default => 'none',
            },
            'value' => $included->has($item->id) ? $included->get($item->id) : $onTrial->get($item->id),
            'sellable' => in_array($item->type, ['boolean', 'number'], strict: true),
            // One entry per billing option, in the order of `terms`
            'prices' => $plans->map(fn (Plan $p): array => $p->is_trial ? [] : $termPrices($p, $item->id))->values(),
            // What each option does with it, in the order of `terms`, the trial too (it sells nothing: included or none)
            'terms' => $plans->map(fn (Plan $p): array => [
                'mode' => match (true) {
                    $on($p)->has($item->id) => 'included',
                    $termPrices($p, $item->id) !== [] => 'optional',
                    default => 'none',
                },
                'value' => $on($p)->get($item->id),
            ])->values(),
        ];
    }

    /**
     * What would trip a customer up: nothing for sale, an option without a price in one of the
     * product's currencies, an add-on with no price on an option it's sold with.
     *
     * @param  Collection<int, Plan>  $plans
     * @param  array<int, array<string, mixed>>  $features  as pricing() lists them; [] to skip add-on checks
     * @return list<string>
     */
    private function warnings(Collection $plans, array $features): array
    {
        $plans = $this->sorted($plans);
        $currencies = $plans->flatMap(fn (Plan $p) => $p->planPrice->pluck('currency'))->unique();
        $warnings = [];
        if ($plans->where('status', 1)->where('is_trial', false)->isEmpty()) {
            $warnings[] = __('message.pricing_warn_not_for_sale');
        }
        foreach ($plans as $index => $plan) {
            if (! $plan->status) {
                continue;
            }
            $missing = $currencies->diff($plan->planPrice->pluck('currency'));
            if ($missing->isNotEmpty()) {
                $warnings[] = __('message.pricing_warn_missing_price', ['term' => $this->termName($plan), 'currencies' => $missing->implode(', ')]);
            }
            foreach ($plan->is_trial ? [] : $features as $feature) {
                $priced = array_keys((array) ($feature['prices'][$index] ?? []));
                $mode = $feature['terms'][$index]['mode'] ?? $feature['mode'];
                if ($mode === 'optional' && $priced !== [] && ($gap = $currencies->diff($priced))->isNotEmpty()) {
                    $warnings[] = __('message.pricing_warn_addon_price', ['feature' => $feature['label'], 'term' => $this->termName($plan), 'currencies' => $gap->implode(', ')]);
                }
            }
        }

        return $warnings;
    }

    /**
     * @return array{currencies: list<string>, terms: list<array<string, mixed>>, features: list<array<string, mixed>>}
     */
    private function validated(Request $request, Product $product): array
    {
        $money = ['nullable', 'integer', self::NOT_NEGATIVE, 'max:10000000'];
        /** @var array{currencies: list<string>, terms: list<array<string, mixed>>, features: list<array<string, mixed>>} $data */
        $data = $request->validate([
            'currencies' => ['required', 'array', 'min:1'],
            'currencies.*' => ['required', 'string', 'distinct', Rule::exists('currencies', 'code')],
            'terms' => ['present', 'array'],
            'terms.*.id' => ['nullable', 'integer', Rule::exists('plans', 'id')->where('product', $product->id)],
            'terms.*.is_trial' => ['required', 'boolean'],
            'terms.*.period_id' => ['nullable', 'integer', Rule::exists('periods', 'id')],
            'terms.*.days' => ['nullable', 'integer', self::NOT_NEGATIVE, 'max:365'], // a trial that is on needs at least 1, checked below
            'terms.*.status' => ['required', 'boolean'],
            'terms.*.price_description' => ['nullable', 'string', 'max:255'],
            'terms.*.prices' => ['sometimes', 'array'],
            'terms.*.prices.*.add_price' => $money,
            'terms.*.prices.*.renew_price' => $money,
            'terms.*.prices.*.offer_price' => ['nullable', 'numeric', 'between:0,100'],
            'terms.*.dates' => ['sometimes', 'array'],
            'features' => ['present', 'array'],
            'features.*.id' => ['required', 'integer', 'distinct', Rule::exists('entitlements', 'id')],
            'features.*.mode' => ['required', Rule::in(['none', 'included', 'optional'])],
            'features.*.value' => ['nullable'],
            'features.*.prices' => ['sometimes', 'array'],
            // Per billing option, per currency: an add-on's price or an extra unit's
            'features.*.prices.*.*.unit_price' => ['nullable', 'numeric', self::NOT_NEGATIVE, 'max:10000000'],
            // Per billing option, in the order of `terms`: { mode, value }; absent = the feature's own mode and value
            'features.*.terms' => ['sometimes', 'array'],
            'features.*.terms.*.mode' => ['nullable', Rule::in(['none', 'included', 'optional'])],
            'features.*.terms.*.value' => ['nullable'],
        ], [
            // Readable messages instead of "terms.0.prices.USD.add_price must be an integer"
            'terms.*.prices.*.*.integer' => __('message.pricing_whole_number'),
            'terms.*.prices.*.*.min' => __('message.pricing_whole_number'),
            'terms.*.prices.*.*.max' => __('message.pricing_price_too_high'),
            'terms.*.prices.*.offer_price.between' => __('message.pricing_offer_range'),
            'terms.*.prices.*.offer_price.numeric' => __('message.pricing_offer_range'),
            'terms.*.days.*' => __('message.pricing_trial_days_range'),
            'features.*.prices.*.*.unit_price.*' => __('message.pricing_unit_price_range'),
        ]);

        $terms = $request->collect('terms');
        // Trials that are off stay for the customers who had them; only one can be offered.
        if ($terms->filter(fn ($t): bool => $t['is_trial'] && $t['status'])->count() > 1) {
            throw ValidationException::withMessages(['terms' => __('message.pricing_one_trial')]);
        }
        // Only options on sale must differ: an upgraded product may keep a retired plan on the same term, still in use.
        $periods = $terms->where('is_trial', false)->filter(fn ($t): bool => (bool) $t['status'])->pluck('period_id');
        if ($periods->filter()->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['terms' => __('message.pricing_duplicate_term')]);
        }
        // A new option needs its term; an old plan saved without one keeps its days.
        if ($terms->contains(fn ($t): bool => ! $t['is_trial'] && empty($t['period_id']) && empty($t['id']))) {
            throw ValidationException::withMessages(['terms' => __('message.pricing_term_required')]);
        }
        $this->checkFeatures($data, $this->missingPrices($terms, $data['currencies']));

        return $data;
    }

    /**
     * An option on sale needs a price in every currency (its renewal price defaults to it); a trial is free.
     * Every gap is said, each on its own price box.
     *
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $terms
     * @param  list<string>  $currencies
     * @return array<string, string>
     */
    private function missingPrices(\Illuminate\Support\Collection $terms, array $currencies): array
    {
        $errors = [];
        foreach ($terms as $i => $term) {
            if (! $term['status']) {
                continue;
            }
            if ($term['is_trial']) {
                if ((int) ($term['days'] ?? 0) < 1) {
                    $errors["terms.$i.days"] = __('message.pricing_trial_days_range');
                }

                continue;
            }
            foreach ($currencies as $currency) {
                if (($term['prices'][$currency]['add_price'] ?? null) === null) {
                    $errors["terms.$i.prices.$currency.add_price"] = __('message.pricing_price_required', ['term' => $this->termNameOf($term), 'currency' => $currency]);
                }
            }
        }

        return $errors;
    }

    /**
     * Everything about the features that would stop a save, said on the box it's about before anything
     * is written: a limit or value that doesn't fit its type, an add-on without a price in a currency,
     * a date rule that isn't whole. Keys follow the request (features.i.terms.j.value, …), so the page
     * can mark the box.
     *
     * @param  array{currencies: list<string>, terms: list<array<string, mixed>>, features: list<array<string, mixed>>}  $data
     * @param  array<string, string>  $errors  what was already found (missing prices), said together
     */
    private function checkFeatures(array $data, array $errors = []): void
    {
        $items = Entitlement::whereIn('id', array_column($data['features'], 'id'))->get()->keyBy('id');
        $agentsId = EntitlementService::agents()->id;
        foreach ($data['features'] as $i => $feature) {
            $item = $items->get($feature['id']);
            if (! $item || $item->type === 'date' || $feature['mode'] === 'none') {
                continue;
            }
            foreach ($data['terms'] as $j => $term) {
                $errors = [...$errors, ...$this->featureErrors($item, $i, $feature, $j, $term, $data['currencies'], $item->id === $agentsId)];
            }
        }
        foreach ($data['terms'] as $j => $term) {
            foreach ((array) ($term['dates'] ?? []) as $id => $rule) {
                if ($rule !== null && DateRules::normalize($rule) === false) {
                    $errors["terms.$j.dates.$id"] = __('message.pricing_bad_date', ['term' => $this->termNameOf($term)]);
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * What is wrong with feature $i on billing option $j: a value that doesn't fit, or an add-on without a price.
     *
     * @param  array<string, mixed>  $feature
     * @param  array<string, mixed>  $term
     * @param  list<string>  $currencies
     * @return array<string, string>
     */
    private function featureErrors(Entitlement $item, int|string $i, array $feature, int|string $j, array $term, array $currencies, bool $isAgents): array
    {
        $errors = [];
        $own = $feature['terms'][$j] ?? null;
        $mode = $own['mode'] ?? $feature['mode'];
        $value = $own !== null ? ($own['value'] ?? null) : ($feature['value'] ?? null);
        $name = $term['is_trial'] ? __('message.pricing_free_trial') : $this->termNameOf($term);
        if ($mode === 'included') {
            $clean = $item->normalize($value);
            if ($clean === false || ($isAgents && $clean !== null && (int) $clean > 9999)) {
                $errors["features.$i.terms.$j.value"] = __('message.pricing_bad_value', ['feature' => $item->label, 'term' => $name]);
            }
        }
        // An add-on on sale is bought in every currency, so each needs its price (the trial sells nothing)
        if ($mode === 'optional' && ! $term['is_trial'] && $term['status'] && ! $isAgents) {
            $priced = EntitlementService::pricesFrom((array) ($feature['prices'][$j] ?? []));
            $gap = array_values(array_diff($currencies, array_keys($priced)));
            if ($gap !== []) {
                $errors["features.$i.prices.$j.{$gap[0]}.unit_price"] = __('message.pricing_addon_price_required', ['feature' => $item->label, 'term' => $name, 'currencies' => implode(', ', $gap)]);
            }
        }

        return $errors;
    }

    /**
     * A billing option's name from the request: its period's, else its saved plan's.
     *
     * @param  array<string, mixed>  $term
     */
    private function termNameOf(array $term): string
    {
        if (! empty($term['period_id'])) {
            return (string) Period::whereKey((int) $term['period_id'])->value('name');
        }

        return (string) Plan::whereKey((int) ($term['id'] ?? 0))->value('name');
    }

    /**
     * Deletes the billing options the admin removed. One that orders still use stays: it can only
     * be taken off sale.
     *
     * @param  Collection<int, Plan>  $plans
     * @param  array<int, mixed>  $keptIds
     */
    private function removeDropped(Collection $plans, array $keptIds): void
    {
        $dropped = $plans->except($keptIds);
        if ($dropped->isEmpty()) {
            return;
        }
        $used = $dropped->filter(fn (Plan $p): bool => Subscription::where('plan_id', $p->id)->exists());
        if ($used->isNotEmpty()) {
            throw ValidationException::withMessages(['terms' => __('message.pricing_term_in_use', ['terms' => $used->map(fn (Plan $p): string => $this->termName($p))->implode(', ')])]);
        }
        $dropped->each(fn (Plan $p) => $p->delete());
    }

    /**
     * Creates or updates one billing option's plan row and its prices.
     *
     * @param  array<string, mixed>  $term
     * @param  \Illuminate\Support\Collection<int, Period>  $periods
     * @param  list<string>  $currencies
     */
    private function saveTerm(Product $product, ?Plan $plan, array $term, \Illuminate\Support\Collection $periods, int $allowTax, array $currencies): Plan
    {
        $period = $term['is_trial'] ? null : $periods->get($term['period_id']);
        $samePeriod = $plan instanceof Plan && $period && $plan->periods()->value('periods.id') === $period->id;
        $days = match (true) {
            $term['is_trial'] => isset($term['days']) ? (string) $term['days'] : $plan?->days,
            // A One Time plan's days are only its old updates window, and an old plan with no
            // term has only its days: keep what it had.
            $samePeriod, $period === null => $plan?->days,
            default => (string) $period->days,
        };

        $plan ??= new Plan(['product' => $product->id, 'allow_tax' => $allowTax]);
        if (! $plan->exists) {
            $plan->name = $product->name.' '.($period->name ?? $this->trialName());
        }
        $plan->fill(['days' => $days, 'status' => (int) $term['status'], 'is_trial' => (bool) $term['is_trial']])->save();
        $plan->periods()->sync($period ? [$period->id] : []);

        // Only the product's currencies, updated in place so their history stays readable.
        $plan->planPrice()->whereNotIn('currency', $currencies)->delete();
        foreach ($currencies as $currency) {
            $price = $term['prices'][$currency] ?? [];
            if ($term['is_trial']) {
                // Free. After it the client picks a paid option, at that option's price.
                $price = ['add_price' => 0, 'renew_price' => 0, 'offer_price' => null];
            } elseif (($price['add_price'] ?? null) === null) {
                $plan->planPrice()->where('currency', $currency)->delete(); // an option off sale may lack one

                continue;
            }
            $plan->planPrice()->updateOrCreate(['currency' => $currency], [
                'add_price' => $price['add_price'],
                'renew_price' => $price['renew_price'] ?? $price['add_price'],
                'offer_price' => ($price['offer_price'] ?? '') === '' ? null : $price['offer_price'],
                'price_description' => $term['price_description'] ?? null,
            ]);
        }

        return $plan;
    }

    /**
     * The rows savePlanFeatures takes for one billing option: the shared features with this
     * option's add-on prices, then its date rules. The trial gets the included ones only, each
     * with its trial value when one is set.
     *
     * @param  array<string, mixed>  $term
     * @param  list<array<string, mixed>>  $features
     * @param  \Illuminate\Support\Collection<int, Entitlement>  $items
     * @return list<array<string, mixed>>
     */
    private function featureRows(Plan $plan, array $term, int $index, array $features, \Illuminate\Support\Collection $items): array
    {
        $rows = [];
        foreach ($features as $feature) {
            $item = $items->get($feature['id']);
            if (! $item || $item->type === 'date') {
                continue;
            }
            $rows[] = $this->featureRow($item, $feature, $index, (bool) $term['is_trial']);
        }
        foreach ((array) ($term['dates'] ?? []) as $id => $rule) {
            $rows[] = ['id' => (int) $id, 'mode' => $rule ? 'included' : 'none', 'value' => $rule, 'prices' => []];
        }
        // Anything still on the plan the form didn't send goes: the form sends every feature it shows.
        $sent = array_column($rows, 'id');
        foreach ($plan->entitlements()->whereNotIn('entitlements.id', $sent)->pluck('entitlements.id') as $id) {
            $rows[] = ['id' => (int) $id, 'mode' => 'none', 'value' => null, 'prices' => []];
        }

        return $rows;
    }

    /**
     * One feature's row for one billing option ({@see featureRows()}).
     *
     * @param  array<string, mixed>  $feature
     * @return array<string, mixed>
     */
    private function featureRow(Entitlement $item, array $feature, int $index, bool $trial): array
    {
        // Each option, the trial too, may set the feature its own way; a feature taken off the product is off everywhere
        $own = $feature['mode'] !== 'none' ? ($feature['terms'][$index] ?? null) : null;
        $mode = $own['mode'] ?? $feature['mode'];
        // The trial sells nothing: an add-on isn't on it
        if ($trial && $mode === 'optional') {
            $mode = 'none';
        }
        $value = $own !== null ? ($own['value'] ?? null) : ($feature['value'] ?? null);

        return ['id' => $item->id, 'mode' => $mode, 'value' => $value, 'prices' => $trial ? [] : (array) ($feature['prices'][$index] ?? [])];
    }

    /**
     * Paid options shortest first, One Time after them, the trial last.
     *
     * @param  Collection<int, Plan>  $plans
     * @return Collection<int, Plan>
     */
    private function sorted(Collection $plans): Collection
    {
        return $plans->sortBy(fn (Plan $p): array => [
            (int) $p->is_trial,
            $p->isOneTime() ? 1 : 0,
            (int) $p->days,
        ])->values();
    }

    private function termName(Plan $plan): string
    {
        return $plan->is_trial ? $this->trialName() : $plan->periodLabel();
    }

    private function trialName(): string
    {
        return __('message.pricing_free_trial');
    }

    /** @return array<int, array{id: int, name: string, days: int, kind: string}> */
    private function periods(): array
    {
        return Period::orderByRaw('kind = ?', [Period::ONE_TIME])->orderByRaw('CAST(days AS UNSIGNED)')->get()
            ->map(fn (Period $p): array => ['id' => $p->id, 'name' => $p->name, 'days' => (int) $p->days, 'kind' => $p->kind])
            ->values()->all();
    }
}
