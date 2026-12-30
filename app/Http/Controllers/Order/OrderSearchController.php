<?php

namespace App\Http\Controllers\Order;

use App\Http\Controllers\Controller;
use App\License\Models\Installation;
use App\Model\Order\Order;
use App\Model\Organization\Organization;
use App\Model\Product\Entitlement;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class OrderSearchController extends Controller
{
    /**
     * @return Builder<Order>
     */
    public function advanceOrderSearch(Request $request): Builder
    {
        $query = Order::with([
            'user' => function ($q): void {
                $q->withTrashed()
                    ->select('id', 'first_name', 'last_name', 'email', 'mobile', 'mobile_code', 'country', 'deleted_at');
            },
            'productRelation.groupRelation',
            'licensedInstallations',
            'subscription' => function ($q): void {
                $q->with(['plan', 'dateGrants']); // dateGrants: the term end of one-time orders
            },
        ]);

        $this->filterOrderNum($query, $request->filled('order_no_exact') ? $request->order_no_exact : $request->order_no);
        $this->filterProduct($query, $request->product_id);
        if ($request->filled('plan_id')) {
            $query->whereIn('id', Subscription::where('plan_id', (int) $request->input('plan_id'))->select('order_id'));
        }
        $this->filterDateRange($query, $request);
        $this->filterDomain($query, $request->domain);
        $this->filterInstallation($query, $request->act_ins);
        $this->filterVersion($query, $request->version);
        $this->filterAutoRenewal($query, $request->input('auto_renewal'), $request->input('auto_renewal_gateway'));
        $this->filterSubscription($query, $request);
        $this->filterFeature($query, $request);
        if (in_array($request->input('state'), Order::LIST_STATES, true)) {
            $query->inListState($request->input('state'));
        }
        if (in_array($request->input('kind'), ['self_hosted', 'cloud', 'service'], true)) {
            $query->ofKind($request->input('kind'));
        }
        if ($request->input('license_mode') === 'file') {
            $query->ofKind('self_hosted')->where('orders.license_mode', 'File');
        } elseif ($request->input('license_mode') === 'online') {
            $query->ofKind('self_hosted')->where(fn ($q) => $q->whereNull('orders.license_mode')->orWhere('orders.license_mode', '!=', 'File'));
        }
        if ($request->filled('country')) {
            $query->whereIn('client', \App\User::withTrashed()->where('country', (string) $request->input('country'))->select('id'));
        }
        if ($request->filled('client')) {
            $query->where('client', $request->client);
        }
        // Orders of every client in a (staff-only) organisation.
        if ($request->filled('organization_id')) {
            $query->whereIn('client', Organization::liveMemberIdsQuery((int) $request->organization_id));
        }

        return $query;
    }

    /**
     * By features: every one picked must match. feature_filter[code] is
     *  - 'yes' / 'no': has it or doesn't (on, more than 0 or unlimited, any value, a date not ended);
     *  - conditions, by the feature's type (the order must have it, and):
     *    number [min, max] · select [in: options] · text [contains] · date [from, till] (ends between).
     * Reads the saved copy (order_features, App\Services\OrderFeatures).
     *
     * @param  Builder<Order>  $query
     */
    private function filterFeature(Builder $query, Request $request): void
    {
        $wanted = $request->input('feature_filter');
        if (! is_array($wanted) || $wanted === []) {
            return;
        }

        $items = Entitlement::whereIn('code', array_slice(array_map('strval', array_keys($wanted)), 0, 20))->get();
        foreach ($items as $item) {
            $match = $wanted[$item->code];
            $having = DB::table('order_features')->where('code', $item->code)->select('order_id');
            if (! is_array($match) || $item->type !== 'date' || ! $this->endsBetween($having, $match)) {
                // Has it: a date that hasn't ended, or on / more than 0 / unlimited / any value.
                $item->type === 'date'
                    ? $having->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', today()->toDateString()))
                    : $having->where('has', true);
            }
            if (is_array($match)) {
                $this->featureConditions($having, (string) $item->type, $match);
            }

            $match === 'no' ? $query->whereNotIn('orders.id', $having) : $query->whereIn('orders.id', $having);
        }
    }

    /**
     * A date feature ending between two days (either may be left open). False when no day was given.
     *
     * @param  array<mixed>  $match
     */
    private function endsBetween(\Illuminate\Database\Query\Builder $having, array $match): bool
    {
        $day = fn ($value): ?string => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
        $from = $day($match['from'] ?? null);
        $till = $day($match['till'] ?? null);
        if (! $from && ! $till) {
            return false;
        }
        $having->whereNotNull('ends_at')
            ->when($from, fn ($q) => $q->where('ends_at', '>=', $from))
            ->when($till, fn ($q) => $q->where('ends_at', '<=', $till));

        return true;
    }

    /**
     * Number at least / at most (unlimited is more than any number), one of the choices, or text containing.
     *
     * @param  array<mixed>  $match
     */
    private function featureConditions(\Illuminate\Database\Query\Builder $having, string $type, array $match): void
    {
        $int = fn ($value): ?int => is_numeric($value) && (int) $value >= 0 ? (int) $value : null;
        match ($type) {
            'number' => $having
                ->when($int($match['min'] ?? null), fn ($q, $min) => $q->where(fn ($q) => $q->whereNull('number')->orWhere('number', '>=', $min)))
                ->when($int($match['max'] ?? null) !== null, fn ($q) => $q->whereNotNull('number')->where('number', '<=', $int($match['max']))),
            'select' => $having->when(
                array_values(array_filter((array) ($match['in'] ?? []), 'is_string')),
                fn ($q, $in) => $q->whereIn('value', $in)),
            'text' => $having->when(
                is_string($match['contains'] ?? null) && trim($match['contains']) !== '',
                fn ($q) => $q->where('value', 'like', '%'.addcslashes(trim($match['contains']), '%_\\').'%')),
            default => null,
        };
    }

    /**
     * When the term ends (between two days), a cancel the customer asked for, and trial plans.
     *
     * @param  Builder<Order>  $query
     */
    private function filterSubscription(Builder $query, Request $request): void
    {
        $subscriptions = fn () => Subscription::query()->select('order_id');
        $termEnd = Subscription::termEndSql();

        if ($request->filled('ends_from')) {
            $query->whereIn('orders.id', $subscriptions()->whereRaw($termEnd.' >= ?', [userDayStart($request->input('ends_from'))]));
        }
        if ($request->filled('ends_till')) {
            $query->whereIn('orders.id', $subscriptions()->whereRaw($termEnd.' <= ?', [userDayEnd($request->input('ends_till'))]));
        }
        if ($request->boolean('cancelling')) {
            $query->whereIn('orders.id', $subscriptions()->whereNotNull('cancel_at')->whereIn('billing_status', ['active', 'past_due']));
        }
        if ($request->boolean('trial')) {
            $query->whereIn('orders.id', $subscriptions()->whereIn('plan_id', \App\Model\Payment\Plan::where('is_trial', true)->select('id')));
        }
    }

    /**
     * By how the next renewal is collected ({@see Subscription::renewalMode()}: auto, paused or
     * manual), and by the gateway of the saved method it is charged to.
     *
     * @param  Builder<Order>  $query
     */
    private function filterAutoRenewal(Builder $query, mixed $mode, mixed $gateway): void
    {
        $subs = fn () => Subscription::query()->select('order_id');
        if (in_array($mode, ['auto', 'paused', 'manual'], true)) {
            $query->whereIn('id', $subs()->renewalMode($mode));
        }
        if (is_string($gateway) && $gateway !== '' && resolve(\App\Services\Payment\PaymentService::class)->manager()->has($gateway)) {
            $query->whereIn('id', $subs()->where('collection', 'auto')
                ->whereIn('payment_method_id', \App\Billing\Payments\PaymentMethod::where('gateway', strtolower($gateway))->select('id')));
        }
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function filterOrderNum(Builder $query, mixed $orderNo): void
    {
        if ($orderNo) {
            $query->where('number', $orderNo);
        }
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function filterProduct(Builder $query, mixed $productId): void
    {
        if (! $productId) {
            return;
        }

        if ($productId === 'paid') {
            $query->where('price_override', '>', 0);
        } elseif ($productId === 'unpaid') {
            $query->where('price_override', '=', 0);
        } else {
            $query->where('product', $productId);
        }
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function filterDateRange(Builder $query, Request $request): void
    {
        // Always the order date — the From/To the admin picks matches the Order Date column.
        $this->applyDateRange($query, 'orders.created_at', $request);
    }

    private function applyDateRange(\Illuminate\Contracts\Database\Query\Builder|Builder $query, string $column, Request $request): void
    {
        if ($request->from && $request->till) {
            $query->whereBetween($column, [
                userDayStart($request->from),
                userDayEnd($request->till),
            ]);
        } elseif ($request->from) {
            $query->where($column, '>=', userDayStart($request->from));
        } elseif ($request->till) {
            $query->where($column, '<=', userDayEnd($request->till));
        }
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function filterDomain(Builder $query, mixed $domain): void
    {
        if ($domain) {
            $domain = rtrim((string) $domain, '/');
            $query->whereHas('licensedInstallations', function (\Illuminate\Contracts\Database\Query\Builder $q) use ($domain): void {
                $q->where('installations.installation_domain', 'like', likePattern($domain));
            });
        }
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function filterInstallation(Builder $query, mixed $filter): void
    {
        // Same installation records the list's Status and Version columns are built from.
        $active = fn ($q) => $q->where('last_seen', '>=', Installation::activeSince())->where('allowed', 1);

        match ($filter) {
            'installed' => $query->whereIn('orders.number', $this->installedOrderNumbers()),
            'not_installed' => $query->whereNotIn('orders.number', $this->installedOrderNumbers()),
            'paid_ins' => $query->whereIn('orders.number', $this->installedOrderNumbers($active)),
            'paid_inactive_ins' => $query->whereIn('orders.number', $this->installedOrderNumbers())
                ->whereNotIn('orders.number', $this->installedOrderNumbers($active)),
            // Every slot taken: the list's Installs column, shown for self-hosted orders only.
            'all_used' => $query->ofKind('self_hosted')->whereIn('orders.number', \App\Services\OrderListPresenter::ordersWithAllInstallsUsed()),
            default => null,
        };
    }

    /**
     * Order numbers with at least one installation of the order's own product (optionally narrowed by
     * $scope on last_seen, allowed, version, product_id). A cloud order also counts by its history:
     * changing its agents removes the installation, while its site keeps running.
     * Fetched as a list: as a subquery, MySQL runs NOT IN / whereDoesntHave() once per order
     * here (orders.number is a number and licenses.license_order_number text, so the join can't use
     * its index) — minutes instead of milliseconds.
     * ponytail: one id per installed order in memory; give both columns one type if that grows large.
     *
     * @return list<string>
     */
    private function installedOrderNumbers(?\Closure $scope = null): array
    {
        $orders = fn () => DB::table('orders as o')->join('licenses as l', 'l.license_order_number', '=', 'o.number');
        $installs = $orders()
            ->join('installations as i', fn ($join) => $join->on('i.license_code', '=', 'l.license_code')->on('i.product_id', '=', 'o.product'))
            ->selectRaw('o.number, o.product as product_id, i.last_check_in as last_seen, i.installation_status as allowed, i.version');
        $cloud = $orders()
            ->join('installation_logs as g', 'g.license_code', '=', 'l.license_code')
            ->whereIn('o.product', cloudPopupProducts())
            ->selectRaw('o.number, o.product, g.installation_last_active_date, 1, g.version_number');

        return DB::query()->fromSub($installs->unionAll($cloud), 'seen')
            ->when($scope, $scope)
            ->distinct()
            ->pluck('number')
            ->all();
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function filterVersion(Builder $query, mixed $version): void
    {
        if (! $version) {
            return;
        }

        if (! in_array($version, ['Latest', 'Outdated'], strict: true)) {
            $query->whereIn('orders.number', $this->installedOrderNumbers(fn ($q) => $q->where('version', $version)));

            return;
        }

        // "Latest" = each product's most recently uploaded release, as everywhere else in the app.
        $latest = ProductUpload::latest()->get(['product_id', 'version'])->unique('product_id')->pluck('version', 'product_id');

        $onLatest = $this->installedOrderNumbers(function ($q) use ($latest): void {
            $q->where(function ($q) use ($latest): void {
                foreach ($latest as $productId => $latestVersion) {
                    $q->orWhere(fn ($q) => $q->where('product_id', $productId)->where('version', $latestVersion));
                }
            });
        });

        if ($version === 'Latest') {
            $latest->isEmpty() ? $query->whereRaw('0 = 1') : $query->whereIn('orders.number', $onLatest);

            return;
        }

        $query->whereIn('orders.number', $this->installedOrderNumbers(fn ($q) => $q->where('version', '!=', '')));
        if ($latest->isNotEmpty()) {
            $query->whereNotIn('orders.number', $onLatest);
        }
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function applyOrdersSearch(Builder $query, mixed $search): Builder
    {
        return $query->when($search, function ($q) use ($search): void {
            $q->where(function (\Illuminate\Contracts\Database\Query\Builder $q) use ($search): void {
                // Search in order-level columns
                $q->where('number', 'like', likePattern($search))
                    // The licence key, from the licenses table: orders.serial_key is stored encrypted.
                    ->orWhereIn('number', DB::table('licenses')->where('license_code', 'like', likePattern($search))->select('license_order_number'))

                    // Search in user-related fields
                    ->orWhereHas('user', function (\Illuminate\Contracts\Database\Query\Builder $uq) use ($search): void {
                        $uq->where('email', 'like', likePattern($search))
                            ->orWhere('mobile', 'like', likePattern($search))
                            ->orWhere('first_name', 'like', likePattern($search))
                            ->orWhere('last_name', 'like', likePattern($search))
                            ->orWhere('country', 'like', likePattern($search))
                            ->orWhere(DB::raw('CONCAT(first_name, " ", last_name)'), 'like', likePattern($search));
                    })

                    // Search in product relation (product name)
                    ->orWhereHas('productRelation', function (\Illuminate\Contracts\Database\Query\Builder $pq) use ($search): void {
                        $pq->where('name', 'like', likePattern($search));
                    })

                    // Search in subscription & plan
                    ->orWhereHas('subscription', function (\Illuminate\Contracts\Database\Query\Builder $sq) use ($search): void {
                        $sq->where('version', 'like', likePattern($search))
                            ->orWhere('updated_at', 'like', likePattern($search))
                            ->orWhereRaw(Subscription::termEndSql().' like ?', [likePattern($search)])
                            ->orWhereHas('plan', function (\Illuminate\Contracts\Database\Query\Builder $pq) use ($search): void {
                                $pq->where('name', 'like', likePattern($search));
                            });
                    });
            });
        });
    }
}
