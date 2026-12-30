<?php

declare(strict_types=1);

namespace App\Http\Controllers\Product;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Tenancy\CloudExtraActivities;
use App\License\Models\License;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Entitlement;
use App\Model\Product\EntitlementCategory;
use App\Model\Product\Grant;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\AgentCountService;
use App\Services\DateRules;
use App\Services\EntitlementSalesService;
use App\Services\EntitlementService;
use App\Services\SubscriptionRenewalService;
use Closure;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Logger;

/**
 * Admin: the shared feature list, the features each plan includes with their extra prices, and
 * per-order overrides.
 */
class EntitlementController extends Controller // NOSONAR - large class, kept whole: splitting it is a change of its own
{
    /** The longest a category name may be. */
    private const string CATEGORY_LENGTH = 'max:50';

    /** The longest a feature's label, or one of its options, may be. */
    private const string LABEL_LENGTH = 'max:100';

    public function __construct(private readonly EntitlementService $service)
    {
    }

    /** The feature list: one page of it for the admin table (with `limit`), or all of it. */
    public function index(Request $request): JsonResponse
    {
        EntitlementService::agents();

        // What is in use, read once for the whole list instead of 4 queries per row.
        $usedIds = DB::table('plan_entitlements')->distinct()->pluck('entitlement_id')
            ->merge(DB::table('order_entitlements')->distinct()->pluck('entitlement_id'))
            ->merge(Product::whereNotNull('unlocks_entitlement_id')->pluck('unlocks_entitlement_id'))
            ->map(intval(...))->flip();
        $usedCodes = Grant::query()->distinct()->pluck('code')->flip();

        $row = fn (Entitlement $item): array => [
            ...$item->only(['id', 'code', 'category', 'label', 'description', 'type', 'options', 'default_value', 'is_active']),
            'in_use' => $usedIds->has($item->id) || $usedCodes->has($item->code),
            'system' => EntitlementService::isAgents($item), // built in: agents, can't be removed
        ];

        if (! $request->has('limit')) {
            return successResponse('', ['entitlements' => Entitlement::query()->inCategoryOrder()->get()->map($row)]);
        }

        $search = trim((string) $request->input('search-query', ''));
        $sortField = $request->input('sort-field');
        $direction = $request->input('sort-order') === 'asc' ? 'asc' : 'desc';
        $category = trim((string) $request->input('category', ''));
        $type = (string) $request->input('type', '');
        $page = Entitlement::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('label', 'like', likePattern($search))
                ->orWhere('code', 'like', likePattern($search))
                ->orWhere('category', 'like', likePattern($search))))
            // One category, or "none" for the features without one
            ->when($category !== '', fn ($q) => $category === 'none' ? $q->whereNull('category') : $q->where('category', $category))
            ->when(in_array($type, Entitlement::TYPES, true), fn ($q) => $q->where('type', $type))
            ->when(in_array($sortField, ['label', 'type'], true),
                fn ($q) => $q->orderBy($sortField, $direction)->orderBy('id'),
                fn ($q) => $q->inCategoryOrder($sortField === 'category' ? $direction : 'asc'))
            ->paginate(min(100, max(1, (int) $request->input('limit', 10))));
        $page->getCollection()->transform($row);

        return successResponse('', $page);
    }

    /** The categories in their order, each with how many features use it. */
    public function categories(string $message = ''): JsonResponse
    {
        $counts = Entitlement::whereNotNull('category')->groupBy('category')->selectRaw('category, count(*) as n')->pluck('n', 'category')
            ->mapWithKeys(fn ($n, $name): array => [mb_strtolower((string) $name) => (int) $n]);

        return successResponse($message, ['categories' => EntitlementCategory::orderBy('sort')->orderBy('id')->get()
            ->map(fn (EntitlementCategory $c): array => ['id' => $c->id, 'name' => $c->name, 'features' => $counts[mb_strtolower($c->name)] ?? 0])]);
    }

    /** Adds a category at the end of the list. */
    public function storeCategory(Request $request): JsonResponse
    {
        EntitlementCategory::create(['name' => $this->categoryName($request), 'sort' => (int) EntitlementCategory::max('sort') + 1]);

        return $this->categories(__('message.entitlement_category_saved'));
    }

    /** Renames a category; its features move to the new name. */
    public function updateCategory(Request $request, int $categoryId): JsonResponse
    {
        $category = EntitlementCategory::findOrFail($categoryId);
        $name = $this->categoryName($request, $category->id);

        DB::transaction(function () use ($category, $name): void {
            Entitlement::where('category', $category->name)->update(['category' => $name]);
            $category->update(['name' => $name]);
        });

        return $this->categories(__('message.entitlement_category_saved'));
    }

    /** Deletes a category; its features keep no category. */
    public function destroyCategory(int $categoryId): JsonResponse
    {
        $category = EntitlementCategory::findOrFail($categoryId);

        DB::transaction(function () use ($category): void {
            Entitlement::where('category', $category->name)->update(['category' => null]);
            $category->delete();
        });

        return $this->categories(__('message.deleted-successfully'));
    }

    /** Puts the categories in the order sent; features are grouped in this order. */
    public function orderCategories(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer', 'distinct']])['ids'];

        DB::transaction(function () use ($ids): void {
            foreach (array_values($ids) as $i => $id) {
                EntitlementCategory::whereKey($id)->update(['sort' => $i + 1]);
            }
        });

        return $this->categories();
    }

    /** A category name, trimmed, not used by another category in any case. */
    private function categoryName(Request $request, ?int $except = null): string
    {
        $name = trim((string) $request->validate(['name' => ['required', 'string', self::CATEGORY_LENGTH]])['name']);
        $taken = EntitlementCategory::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($except, fn ($q) => $q->whereKeyNot($except))->exists();
        if ($name === '' || $taken) {
            throw ValidationException::withMessages(['name' => $name === '' ? __('message.entitlement_category_required') : __('message.entitlement_category_duplicate', ['name' => $name])]);
        }

        return $name;
    }

    /** Adds one feature. */
    public function store(Request $request): JsonResponse
    {
        return $this->saveFeature($request, new Entitlement(['sort' => (int) Entitlement::max('sort') + 1]));
    }

    /** Saves one feature; also restores or archives it through is_active. Other features are untouched. */
    public function update(Request $request, int $entitlementId): JsonResponse
    {
        return $this->saveFeature($request, Entitlement::findOrFail($entitlementId));
    }

    /** Deletes a feature, or archives it when plans or customers already use it. */
    public function destroy(int $entitlementId): JsonResponse
    {
        $item = Entitlement::findOrFail($entitlementId);

        if (EntitlementService::isAgents($item)) {
            return errorResponse(__('message.entitlement_agents_builtin'), 422);
        }

        if ($this->inUse($item)) {
            $item->update(['is_active' => false]);

            return successResponse(__('message.entitlement_archived_done'));
        }

        $item->delete();

        return successResponse(__('message.deleted-successfully'));
    }

    /**
     * Every active feature with how this plan offers it:
     *  - none:     not available on this plan
     *  - included: the plan price covers it (value = how much; a number left empty is unlimited);
     *              a price lets customers buy more
     *  - optional: not included, customers can buy it (price required)
     */
    public function planIndex(int $planId): JsonResponse
    {
        $plan = Plan::findOrFail($planId);
        $included = $plan->entitlements()->pluck('plan_entitlements.value', 'entitlements.id');
        EntitlementService::agents();

        $items = Entitlement::with(['prices' => fn ($q) => $q->where('plan_id', $plan->id)])
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $included->keys()))
            ->inCategoryOrder()->get()
            ->map(function (Entitlement $item) use ($included): array {
                $mode = match (true) {
                    $included->has($item->id) => 'included',
                    $item->prices->isNotEmpty() => 'optional',
                    default => 'none',
                };

                return [
                    ...$item->only(['id', 'code', 'category', 'label', 'description', 'type', 'options', 'default_value', 'is_active']),
                    'mode' => $mode,
                    'value' => $item->type === 'date' ? DateRules::decode($included->get($item->id)) : $included->get($item->id), // a date: how the plan ends it
                    'sellable' => in_array($item->type, ['boolean', 'number'], strict: true),
                    'prices' => $item->prices->mapWithKeys(fn ($p): array => [$p->currency => [
                        'unit_price' => (float) $p->unit_price,
                        'renew_price' => $p->renew_price === null ? null : (float) $p->renew_price,
                        'offer_percent' => $p->offer_percent === null ? null : (float) $p->offer_percent,
                    ]]),
                ];
            })->values();

        return successResponse('', [
            'entitlements' => $items,
            'currencies' => $plan->planPrice()->pluck('currency')->unique()->values(),
            'period' => $plan->periods()->value('name') ?? __('message.entitlement_billing_period'),
            'live_licenses' => $this->service->liveOrderCount($plan),
            // The product's other plans, to copy features from.
            'other_plans' => Plan::where('product', $plan->product)->whereKeyNot($plan->id)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Saves how the plan offers each feature (see planIndex), its value and its prices per currency. */
    public function planSave(Request $request, int $planId): JsonResponse
    {
        $plan = Plan::findOrFail($planId);
        $money = ['nullable', 'numeric', 'min:0', 'max:9999999999'];
        $rows = $request->validate([
            'entitlements' => ['present', 'array'],
            'entitlements.*.id' => ['required', 'integer', 'distinct', Rule::exists('entitlements', 'id')],
            'entitlements.*.mode' => ['required', Rule::in(['none', 'included', 'optional'])],
            'entitlements.*.value' => ['nullable'],
            'entitlements.*.prices' => ['sometimes', 'array'],
            'entitlements.*.prices.*.unit_price' => $money,
            'entitlements.*.prices.*.renew_price' => $money,
            'entitlements.*.prices.*.offer_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ])['entitlements'];

        $this->service->savePlanFeatures($plan, $rows);

        return successResponse(__('message.updated-successfully'));
    }

    /** Pushes the plan's current values to every live order already on it. */
    public function planApply(int $planId): JsonResponse
    {
        $count = $this->service->applyPlanToOrders(Plan::findOrFail($planId));

        return successResponse(__('message.entitlement_applied', ['count' => $count]));
    }

    /**
     * One order's rights, for its Features & dates section — with or without a license:
     *  - entitlements: what the order has (plan, bought extras, overrides), with where it comes from
     *  - available:    every other active feature, which an override can give
     *  - dates:        when the license ends (the subscription) and each date feature ends
     */
    public function orderIndex(int $orderId): JsonResponse
    {
        [$owner, $subscription] = $this->orderOwner($orderId);

        $items = array_map(fn (array $row): array => [
            ...$row['item']->only(['id', 'code', 'category', 'label', 'type', 'options', 'is_active']),
            'plan_value' => $row['plan'],
            'in_plan' => $row['in_plan'],
            'extra' => $row['extra'],
            'overridden' => $row['overridden'], // an override of unlimited has a null value
            'override' => $row['override'],
            'until' => $row['until'],
            'value' => $row['value'],
            'from_code' => $row['locked'],
        ], $this->service->rows($owner));

        $available = Entitlement::where('is_active', true)->whereNotIn('id', array_column($items, 'id'))
            ->where('type', '!=', 'date') // dates come from the plan
            ->orderBy('sort')->orderBy('id')->get(['id', 'code', 'category', 'label', 'type', 'options']);

        $current = $this->service->currentDates($owner);
        $licenseEnd = match (true) {
            $subscription !== null => $subscription->ends_at,
            $owner instanceof License => $owner->license_expire_date,
            default => null,
        };
        $dates = [['code' => 'license', 'label' => __('message.order_subscription'), 'ends_at' => EntitlementService::day($licenseEnd)]];
        foreach (Entitlement::where('type', 'date')->where('is_active', true)->orderBy('sort')->orderBy('id')->get(['code', 'label']) as $item) {
            if (array_key_exists($item->code, $current)) {
                $dates[] = ['code' => $item->code, 'label' => $item->label, 'ends_at' => $current[$item->code]];
            }
        }

        return successResponse('', [
            'entitlements' => $items,
            'available' => $available,
            'dates' => $dates,
            // The admin's category order, so the order page groups features as the Features page does
            'categories' => EntitlementCategory::orderBy('sort')->orderBy('id')->pluck('name'),
            'has_license' => $owner instanceof License,
        ]);
    }

    /** Sets when the license (code "license") or one date feature ends for this order; empty = never. */
    public function orderDate(Request $request, int $orderId, string $code): JsonResponse
    {
        [$owner, $subscription] = $this->orderOwner($orderId);
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;

        if ($code !== 'license' && ! Entitlement::where('code', $code)->where('type', 'date')->exists()) {
            throw ValidationException::withMessages(['date' => __('message.entitlement_invalid_value', ['key' => $code])]);
        }

        // Through the renewal service when the order has a subscription: it keeps the license (and the
        // columns old products read) in step. An old license without one is set directly.
        if ($subscription !== null) {
            resolve(SubscriptionRenewalService::class)->setDate($subscription, $code, $date);
        } elseif ($code === 'license' && $owner instanceof License) {
            $owner->update(['license_expire_date' => $date]);
        } else {
            $this->service->setDate($owner, $code, $date);
        }

        return successResponse(__('message.updated-successfully'));
    }

    /** Overrides one item for this order only, optionally until a date. A number can be set to unlimited (stored as null). */
    public function orderOverride(Request $request, int $orderId, int $entitlementId): JsonResponse
    {
        [$owner, , $order] = $this->orderOwner($orderId);
        $item = Entitlement::findOrFail($entitlementId);
        $data = $request->validate([
            'unlimited' => ['boolean'],
            'value' => [Rule::requiredIf(! $request->boolean('unlimited'))],
            'until' => ['nullable', 'date', 'after_or_equal:today'],
        ]);
        $unlimited = $request->boolean('unlimited');
        if ($item->type === 'date' || ($unlimited && $item->type !== 'number')) {
            throw $this->invalidValue($item);
        }

        if (EntitlementService::isAgents($item)) {
            return $this->overrideAgents($order, $owner, $item, $data, $unlimited);
        }

        $value = null; // unlimited
        if (! $unlimited) {
            $value = $item->normalize($data['value']);
            if (! is_string($value)) {
                throw $this->invalidValue($item);
            }
        }

        $until = isset($data['until']) ? date('Y-m-d', (int) strtotime((string) $data['until'])) : null;
        $this->service->setOverride($owner, $item, $value, $until);

        return successResponse(__('message.updated-successfully'));
    }

    /**
     * Overrides an order's agent count.
     *
     * @param  array<string, mixed>  $data  the checked request
     */
    private function overrideAgents(Order $order, License|Subscription $owner, Entitlement $item, array $data, bool $unlimited): JsonResponse
    {
        // The count goes into the license code's last four digits, which can't change back on a date.
        if (isset($data['until'])) {
            throw ValidationException::withMessages(['until' => __('message.entitlement_agents_no_until')]);
        }
        // 0 would read as 0000 (unlimited): unlimited is asked for on its own.
        $count = $unlimited ? null : filter_var($data['value'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9999]]);
        if ($count === false) {
            throw $this->invalidValue($item);
        }
        $value = $count === null ? null : (string) $count;

        return $this->applyAgentsOverride($order, $owner, fn () => $this->service->setOverride($owner, $item, $value, null), __('message.updated-successfully'));
    }

    private function invalidValue(Entitlement $item): ValidationException
    {
        return ValidationException::withMessages(['value' => __('message.entitlement_invalid_value', ['key' => $item->code])]);
    }

    /** Removes an order's override, so the plan value applies again. */
    public function orderReset(int $orderId, int $entitlementId): JsonResponse
    {
        [$owner, , $order] = $this->orderOwner($orderId);
        $item = Entitlement::findOrFail($entitlementId);
        if (EntitlementService::isAgents($item)) {
            return $this->applyAgentsOverride($order, $owner, fn () => $this->service->removeOverride($owner, $item), __('message.entitlement_reset_done'));
        }
        $this->service->removeOverride($owner, $item);

        return successResponse(__('message.entitlement_reset_done'));
    }

    /**
     * Applies an Agents override change, then writes the order's new count into its license code
     * (and cloud tenant). Undone when a cloud tenant has more agents in use than the new count, when
     * the count would be 0 on a plan with a count (0000 reads as unlimited), or when the write fails.
     */
    private function applyAgentsOverride(Order $order, License|Subscription $owner, Closure $change, string $done): JsonResponse
    {
        // Paying an open Agents purchase later would add agents the override hides.
        $pending = resolve(EntitlementSalesService::class)->openInvoiceNumber($order, EntitlementService::agents());
        if ($pending !== null) {
            return errorResponse(__('message.order_change_invoice_pending', ['number' => $pending]));
        }

        $agentCount = resolve(AgentCountService::class);
        $had = $agentCount->hasOverride($order);
        $before = $agentCount->override($order); // null with $had: unlimited
        $current = (int) substr((string) $order->serial_key, -4); // 0 = unlimited
        $change();
        $total = $agentCount->total($order);

        $failure = match (true) {
            $total === 0 && ! $agentCount->unlimited($order) && EntitlementService::includedAgents(Plan::find((int) Subscription::where('order_id', $order->id)->value('plan_id'))) !== null => __('message.entitlement_agents_none'),
            $total > 0 && ($current === 0 || $total < $current) => $this->reduceRefusal($order, $total),
            default => null,
        };
        if ($failure === null && $order->serial_key) { // no license code: nothing to write
            try {
                $agentCount->write($order, $total);
            } catch (Exception $exception) {
                Logger::exception($exception);
                $failure = __('message.change_agents_failed');
            }
        }

        if ($failure !== null) {
            $agents = EntitlementService::agents();
            if ($had) {
                $this->service->setOverride($owner, $agents, $before === null ? null : (string) $before, null);
            } else {
                $this->service->removeOverride($owner, $agents);
            }

            return errorResponse($failure);
        }

        return successResponse($done);
    }

    /**
     * Why a cloud order can't go down to $agents: its tenant can't be found to check, or has more
     * agents in use (cutting below that would strand them). Null when it can, or isn't cloud.
     */
    private function reduceRefusal(Order $order, int $agents): ?string
    {
        if (! in_array((int) $order->product, array_map(intval(...), cloudPopupProducts()), strict: true)) {
            return null;
        }
        $installationPath = $order->installedDomains()->first();
        if (! $installationPath) {
            return (string) __('message.installation_path_not_found');
        }

        return resolve(CloudExtraActivities::class)->checktheAgent($agents, $installationPath) ? (string) __('message.agent_reduce') : null;
    }

    /**
     * Whose grants an order's page edits: its license, or its subscription when the product issues
     * none (old orders may have a license without a subscription). 404 when the order has neither.
     *
     * @return array{0: License|Subscription, 1: Subscription|null, 2: Order}
     */
    private function orderOwner(int $orderId): array
    {
        $order = Order::findOrFail($orderId);
        $subscription = Subscription::where('order_id', $order->id)->first();
        $owner = License::where('license_order_number', $order->number)->first() ?? $subscription;
        if ($owner === null) {
            abort(404);
        }

        return [$owner, $subscription, $order];
    }

    /**
     * The rules for one feature. The code is permanent once used and a used feature can't change
     * type (products check the code); agents are built in: code, type and active are fixed.
     */
    private function saveFeature(Request $request, Entitlement $item): JsonResponse
    {
        $row = $request->validate([
            'code' => ['required', 'string', 'max:50', 'regex:/^[a-z][a-z0-9_]*$/', Rule::notIn(['license'])], // expires.license is the subscription end
            'category' => ['nullable', 'string', self::CATEGORY_LENGTH],
            'label' => ['required', 'string', self::LABEL_LENGTH],
            'description' => ['nullable', 'string', 'max:150'],
            'type' => ['required', Rule::in(Entitlement::TYPES)],
            'options' => ['nullable', 'array', 'required_if:type,select'],
            'options.*' => ['string', self::LABEL_LENGTH],
            'default_value' => ['nullable'],
            'is_active' => ['boolean'],
        ]);

        if ($item->exists && $this->inUse($item) && ($item->code !== $row['code'] || $item->type !== $row['type'])) {
            throw ValidationException::withMessages(['type' => __('message.entitlement_locked', ['key' => $item->code])]);
        }

        if ($row['code'] === EntitlementService::AGENTS || ($item->exists && EntitlementService::isAgents($item))) {
            $row = [...$row, 'code' => EntitlementService::AGENTS, 'type' => 'number', 'is_active' => true];
        }

        if (Entitlement::where('code', $row['code'])->when($item->exists, fn ($q) => $q->whereKeyNot($item->id))->exists()) {
            throw ValidationException::withMessages(['code' => __('message.entitlement_duplicate', ['key' => $row['code']])]);
        }

        $item->fill([
            'code' => $row['code'],
            'category' => filled($row['category'] ?? null) ? trim((string) $row['category']) : null,
            'label' => $row['label'],
            'description' => filled($row['description'] ?? null) ? trim((string) $row['description']) : null,
            'type' => $row['type'],
            'options' => $row['type'] === 'select' ? array_values(array_unique($row['options'] ?? [])) : null,
            'is_active' => $row['is_active'] ?? true,
        ]);

        $default = $item->normalize($row['default_value'] ?? null);
        if ($default === false) {
            throw ValidationException::withMessages(['default_value' => __('message.entitlement_invalid_value', ['key' => $row['code']])]);
        }
        if ($default === null && in_array($item->type, ['select', 'text'], strict: true)) { // a number left empty is unlimited
            throw ValidationException::withMessages(['default_value' => __('message.entitlement_default_required')]);
        }
        $item->default_value = $default;
        $item->save();

        return successResponse(__('message.saved-successfully'), ['id' => $item->id]);
    }

    private function inUse(Entitlement $item): bool
    {
        return DB::table('plan_entitlements')->where('entitlement_id', $item->id)->exists()
            || DB::table('order_entitlements')->where('entitlement_id', $item->id)->exists()
            || Product::where('unlocks_entitlement_id', $item->id)->exists()
            || Grant::where('code', $item->code)->exists();
    }
}
