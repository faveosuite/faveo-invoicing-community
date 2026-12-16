<?php

namespace App\Http\Controllers\Order;

use App\Enums\OrderAbility;
use App\Events\UserOrderDelete;
use App\Jobs\ReportExport;
use App\License\Models\InstallationLog;
use App\License\Models\License;
use App\License\Services\LicenseService;
use App\Model\Mailjob\QueueService;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Payment\Plan;
use App\Model\Payment\Promotion;
use App\Model\Product\Price;
use App\Model\Product\Product;
use App\Model\Product\ProductGroup;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\Policies\OrderPolicy;
use App\Services\OrderEmails;
use App\User;
use Auth;
use Exception;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Logger;

class OrderController extends BaseOrderController
{
    // NOTE FROM AVINASH: utha le re deva
    // NOTE: don't lose hope.
    /**
     * @var Order
     */
    public $order;

    /**
     * @var User
     */
    public $user;

    /**
     * @var Promotion
     */
    public $promotion;

    /**
     * @var Product
     */
    public $product;

    /**
     * @var Subscription
     */
    public $subscription;

    /**
     * @var Invoice
     */
    public $invoice;

    /**
     * @var InvoiceItem
     */
    public $invoice_items;

    /**
     * @var Price
     */
    public $price;

    /**
     * @var Plan
     */
    public $plan;

    public function __construct()
    {
        $order = new Order;
        $this->order = $order;

        $user = new User;
        $this->user = $user;

        $promotion = new Promotion;
        $this->promotion = $promotion;

        $product = new Product;
        $this->product = $product;

        $subscription = new Subscription;
        $this->subscription = $subscription;

        $invoice = new Invoice;
        $this->invoice = $invoice;

        $invoice_items = new InvoiceItem;
        $this->invoice_items = $invoice_items;

        $plan = new Plan;
        $this->plan = $plan;

        $price = new Price;
        $this->price = $price;

        $product_upload = new ProductUpload;
        $this->product_upload = $product_upload; // @phpstan-ignore property.notFound
    }

    public function getOrders(Request $request): JsonResponse
    {
        try {
            $searchQuery = $request->input('search-query', '');
            $sortOrder = $request->input('sort-order', 'desc');
            $sortField = $request->input('sort-field', 'created_at');
            $limit = $request->input('limit', 10);

            $allowedSorts = [
                'created_at', 'number', 'order_status', 'update_ends_at',
                'client', 'email', 'mobile', 'country', 'product_name', 'group', 'plan',
            ];
            if (! in_array($sortField, $allowedSorts, strict: true)) {
                $sortField = 'created_at';
            }

            $orderSearch = new OrderSearchController;
            $query = $orderSearch->advanceOrderSearch($request);
            $query = $orderSearch->applyOrdersSearch($query, $searchQuery);

            // These columns aren't on `orders` itself — the list is eager-loaded (`with`),
            // not joined, so sort each via a correlated subquery instead.
            $relatedSort = match ($sortField) {
                // Displayed expiry is subscription->ends_at (see the transform below) — must sort the same column.
                'update_ends_at' => Subscription::select('ends_at')->whereColumn('subscriptions.order_id', 'orders.id')->limit(1),
                // withTrashed: the list shows soft-deleted customers too, so they must sort by their
                // name, not as blanks. TRIM: many names have stray spaces the list trims on display.
                'client' => User::withTrashed()->selectRaw("TRIM(CONCAT(TRIM(first_name), ' ', TRIM(last_name)))")->whereColumn('users.id', 'orders.client')->limit(1),
                'email' => User::withTrashed()->select('email')->whereColumn('users.id', 'orders.client')->limit(1),
                'mobile' => User::withTrashed()->select('mobile')->whereColumn('users.id', 'orders.client')->limit(1),
                'country' => User::withTrashed()->select('country')->whereColumn('users.id', 'orders.client')->limit(1),
                'product_name' => Product::select('name')->whereColumn('products.id', 'orders.product')->limit(1),
                'group' => ProductGroup::select('product_groups.name')
                    ->join('products', 'products.group', '=', 'product_groups.id')
                    ->whereColumn('products.id', 'orders.product')->limit(1),
                'plan' => Plan::select('plans.name')
                    ->join('subscriptions', 'subscriptions.plan_id', '=', 'plans.id')
                    ->whereColumn('subscriptions.order_id', 'orders.id')->limit(1),
                default => null,
            };

            if ($relatedSort) {
                $query->orderBy($relatedSort, $sortOrder);
            } else {
                $query->orderBy($sortField, $sortOrder);
            }

            $paginated = $query->paginate($limit);

            $paginated->getCollection()->transform(function (Order $order): array {
                $user = $order->user;
                if ($user && $user->country) {
                    $name = getCountryByCode($user->country) ?? $user->country;
                    $user->setRawAttributes(array_merge($user->getAttributes(), ['country' => $name]), sync: true);
                }

                $threshold = now()->subDays(OrderSearchController::ACTIVE_INSTALL_DAYS);
                // Installs that never reported a version (cloud license installs) still count —
                // the installation filters do — so they show as "—" rather than vanishing.
                $versions = $order->installationLogs
                    ->sortByDesc('installation_last_active_date')
                    ->unique(fn ($log): string => (string) $log->version_number)
                    ->values()
                    ->map(fn (InstallationLog $log): array => [
                        'version' => $log->version_number ?: '—',
                        'active' => $log->installation_last_active_date && $log->installation_last_active_date >= $threshold,
                    ])
                    ->all();

                $licenseAgents = substr((string) $order->serial_key, 12, 16) === '0000'
                    ? 'Unlimited'
                    : intval(substr((string) $order->serial_key, 12, 16), 10);

                return [
                    'id' => $order->id,
                    'number' => $order->number,
                    'order_status' => ucfirst((string) $order->order_status),
                    'product_name' => $order->productRelation?->name,
                    'product_id' => $order->product,
                    'group' => $order->productRelation?->groupRelation?->name,
                    'group_id' => $order->productRelation?->group,
                    'plan' => $order->subscription?->plan?->name,
                    'plan_id' => $order->subscription?->plan?->id,
                    'versions' => $versions,
                    'agents' => $licenseAgents,
                    'installed' => $order->installationLogs->isNotEmpty(),
                    'order_date' => $order->created_at,
                    'update_ends_at' => strtotime((string) $order->subscription?->ends_at) > 1 ? $order->subscription?->ends_at : null,
                    'subscription_updated_at' => $order->subscription?->updated_at,
                    'subscription_id' => $order->subscription?->id,
                    // ponytail: one invoice query per row — fine at page sizes; batch it if lists grow.
                    ...$this->renewFlags($order),
                    'user' => $user,
                ];
            });

            return successResponse('', $paginated);
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * The admin Renew button (OrderPolicy::adminRenew): hidden when the order isn't renewable,
     * shown disabled with the reason while it's blocked (deleted instance, unpaid invoice).
     *
     * @return array{can_renew: bool, renew_blocked_reason: string|null}
     */
    private function renewFlags(Order $order): array
    {
        $renew = Gate::inspect(OrderAbility::AdminRenew, $order);
        $blocked = $renew->code() === OrderPolicy::RENEW_BLOCKED;

        return [
            'can_renew' => $renew->allowed() || $blocked,
            'renew_blocked_reason' => $blocked ? (string) $renew->message() : null,
        ];
    }

    public function getOrder(int $id, LicenseService $licenseService): JsonResponse
    {
        $order = $this->order
            ->with([
                'user:id,first_name,last_name,email,mobile,mobile_code,address,country',
                'user.countryRelation:country_code_char2,country_name',
                'subscription.plan:id,name',
                'productRelation:id,name',
            ])
            ->findOrFail($id);

        if (! $order->user || $order->user->trashed()) {
            return errorResponse(__('message.user_suspended_restore_to_view'), 403);
        }

        $subscription = $order->subscription;

        $expiryDates = [
            'subscription_end' => $subscription && strtotime((string) $subscription->ends_at) > 1 ? getExpiryLabel((string) $subscription->ends_at) : null,
            'update_end' => $subscription && strtotime((string) $subscription->update_ends_at) > 1 ? getExpiryLabel((string) $subscription->update_ends_at) : null,
            'support_end' => $subscription && strtotime((string) $subscription->support_ends_at) > 1 ? getExpiryLabel((string) $subscription->support_ends_at) : null,
        ];

        $license = $licenseService->findByCode($order->serial_key);

        $installs = $order->currentInstalls();

        return successResponse('', [
            'order' => $order,
            'license_details' => [
                'licence_code' => $order->serial_key,
                'expiry_dates' => $expiryDates,
                'installation_limit' => $license?->license_limit,
                'license_domain' => $license?->license_domain,
                'license_ip' => $license?->license_ip,
                'license_machine_id' => $license?->license_machine_id,
            ],
            'has_license' => $license !== null,
            'state' => $order->state(),
            'kind' => $kind = $order->kind(),
            // The product issues licenses, yet this order has none: broken data, not a service.
            'license_missing' => $kind !== 'service' && ! License::where('license_order_number', $order->number)->exists(),
            'cloud_domain' => $kind === 'cloud' ? $order->installedDomains()->first() : null,
            'is_subscribed' => $order->subscription?->is_subscribed,
            'renewal' => ($sub = \App\Model\Product\Subscription::where('order_id', $order->id)->first())?->current_period_end !== null
                ? resolve(\App\Http\Controllers\Front\BillingSubscriptionController::class)->summary($sub) + ['dunning_exempt' => (bool) $sub->dunning_exempt, 'needs_attention_at' => $sub->needs_attention_at?->toDateTimeString()]
                : null,
            ...$this->renewFlags($order),
            'is_cloud' => in_array($order->getRawOriginal('product'), cloudPopupProducts()),
            'can_reissue' => Gate::allows(OrderAbility::Reissue, $order),
            'installations' => $installs,
            'billing' => $this->billingSummary($order),
        ]);
    }

    /**
     * What is still owed on the order's open invoices.
     *
     * @return array{unpaid: string|null, unpaid_count: int}
     */
    private function billingSummary(Order $order): array
    {
        $invoices = $order->invoices()->get(['invoices.id', 'invoices.grand_total', 'invoices.currency', 'invoices.status']);
        // ponytail: one currency per order (the first invoice's); split by currency if orders ever mix them
        $currency = (string) ($invoices->first()->currency ?? '');
        $open = $invoices->filter(fn (Invoice $i): bool => in_array(strtolower((string) $i->status), ['pending', 'partially paid'], true) && $i->outstanding() > 0);

        return [
            'unpaid' => $open->isEmpty() ? null : currencyFormat($open->sum(fn (Invoice $i): float => $i->outstanding()), $currency),
            'unpaid_count' => $open->count(),
        ];
    }

    /**
     * Frees one slot: removes the install, and the plugin installs on the same server,
     * so the license can be activated somewhere else. The install log stays as history.
     */
    public function unbindInstallation(int $orderId, int $installationId): JsonResponse
    {
        $install = Order::findOrFail($orderId)->removeInstall($installationId);
        if (! $install) {
            return errorResponse(__('message.record_not_found'), 404);
        }

        return successResponse(__('message.order_install_unbound', ['host' => $install->installation_domain ?: $install->installation_ip]));
    }

    /** Every server that ever checked in for this order, most recently seen first, paged. */
    public function getInstallationDetails(Request $request, int $orderId): JsonResponse
    {
        $order = Order::find($orderId);
        if (! $order) {
            return successResponse('', ['data' => [], 'total' => 0]);
        }

        $logs = $order->installationLogs()
            ->orderByDesc('installation_logs.installation_last_active_date')
            ->paginate((int) $request->input('limit', 10))
            ->through(fn (InstallationLog $log): array => [
                'domain' => $log->installation_domain,
                'ip' => $log->installation_ip,
                'version' => $log->version_number,
                'active' => $log->isActive(),
                'last_active' => $log->installation_last_active_date,
            ]);

        return successResponse('', $logs);
    }

    public function deleteBulkOrders(Request $request): JsonResponse
    {
        try {
            $ids = $request->input('order_ids', []);

            if (empty($ids)) {
                return errorResponse(__('message.select-a-row'));
            }

            $orders = $this->order->whereIn('id', $ids)->get();

            // Only cloud orders have a tenant to tear down — and not ones already torn down.
            $tenants = $orders->whereIn('product', cloudPopupProducts())
                ->reject(fn (Order $order): bool => (bool) $order->subscription?->is_deleted)
                ->flatMap(fn (Order $order) => $order->installedDomains()->map(fn ($domain): array => [$domain, $order->id]))
                ->all();

            foreach ($tenants as [$domain, $orderId]) {
                event(new UserOrderDelete($domain, $orderId));
            }

            // Per model, so Order::delete() also removes its subscription, invoice links and license.
            $orders->each->delete();
            $orders->each(fn (Order $order): bool => OrderEmails::send('order_cancelled', $order));

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function plan(int $invoice_item_id): int
    {
        try {
            $planid = 0;
            $item = $this->invoice_items->find($invoice_item_id);
            if ($item) {
                return (int) $item->plan_id;
            }

            return $planid;
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    public function checkInvoiceStatusByOrderId(int $orderid): string
    {
        try {
            $status = 'pending';
            $order = $this->order->find($orderid);
            if ($order) {
                $invoice = $order->planInvoices()->latest('invoices.id')->first();
                if ($invoice && $invoice->status == 'Success') {
                    $status = 'success';
                }
            }

            return $status;
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    public function subscription(int $orderid): ?Subscription
    {
        return $this->subscription->where('order_id', $orderid)->first();
    }

    public function expiry(int $orderid): ?string
    {
        $sub = $this->subscription($orderid);
        if ($sub instanceof Subscription) {
            return $sub->update_ends_at;
        }

        return '';
    }

    public function renew(int $orderid): UrlGenerator|string
    {
        return url('my-orders');
    }

    public function exportOrders(Request $request): JsonResponse
    {
        try {
            ini_set('memory_limit', '-1');

            $selectedColumns = $request->input('selected_columns', []);

            $searchParams = $request->only([
                'order_no', 'product_id', 'expiry', 'expiryTill', 'from', 'till',
                'sub_from', 'sub_till', 'ins_not_ins', 'domain', 'p_un', 'act_ins',
                'renewal', 'inact_ins', 'version', 'auto_renewal', 'auto_renewal_gateway',
            ]);

            /** @var User $authUser */
            $authUser = Auth::user();
            $email = $authUser->email;

            /** @var QueueService $driver */
            $driver = QueueService::where('status', '1')->firstOrFail();

            if ($driver->name === 'Sync') {
                return errorResponse(__('message.cannot_sync_queue_driver'));
            }

            resolve('queue')->setDefaultDriver($driver->short_name);

            dispatch(new ReportExport('orders', $selectedColumns, $searchParams, $email))
                ->onQueue('reports');

            return successResponse(__('message.system_generating_report'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function getPaymentByOrderId(Request $request, int $orderId): JsonResponse
    {
        try {
            $searchQuery = $request->input('search-query', '');
            $sortOrder = $request->input('sort-order', 'asc');
            $sortField = $request->input('sort-field', 'created_at');
            $limit = $request->input('limit', 10);

            $order = Order::with('user:id,first_name,last_name,email')->findOrFail($orderId);

            $invoiceIds = $order->invoices()->pluck('invoices.id')->toArray();

            $payments = Payment::whereHas('invoices', fn (Builder $q) => $q->whereIn('invoices.id', $invoiceIds))
                ->with('invoices:id,number,currency')
                ->select(['id', 'currency', 'user_id', 'amount', 'payment_method', 'payment_status', 'created_at'])
                ->when($searchQuery, function ($query) use ($searchQuery): void {
                    $query->where(function ($q) use ($searchQuery): void {
                        $q->where('payment_method', 'like', likePattern($searchQuery))
                            ->orWhere('payment_status', 'like', likePattern($searchQuery))
                            ->orWhere('amount', 'like', likePattern($searchQuery))
                            ->orWhereHas('invoices', function ($inv) use ($searchQuery): void {
                                $inv->where('number', 'like', likePattern($searchQuery));
                            });
                    });
                })
                ->orderBy($sortField, $sortOrder)
                ->paginate($limit);

            $payments->getCollection()->transform(fn ($payment): array => [
                'id' => $payment->id,
                'invoice_number' => $payment->invoices->pluck('number')->implode(', '),
                // id + number per invoice so the table can link each one; a payment
                // can be allocated across more than one invoice.
                'invoices' => $payment->invoices->map(fn ($invoice): array => [
                    'id' => (int) $invoice->id,
                    'number' => (string) $invoice->number,
                ])->values()->all(),
                'user_id' => $payment->user_id,
                'amount' => currencyFormat($payment->amount, $payment->currency ?: $payment->invoices->first()?->currency),
                'payment_method' => $payment->payment_method,
                'payment_status' => $payment->payment_status,
                'created_at' => $payment->created_at,
            ]);

            return successResponse('', $payments);
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function getOrderInvoices(Request $request, int $orderId): JsonResponse
    {
        $request->input('search-query', '');
        $sortOrder = $request->input('sort-order') === 'desc' ? 'desc' : 'asc';
        $allowedSorts = ['date' => 'date', 'number' => 'number', 'amount' => 'grand_total', 'status' => 'status'];
        $sortField = $allowedSorts[$request->input('sort-field')] ?? 'created_at';
        $limit = $request->input('limit', 10);

        $order = Order::with('user:id,first_name,last_name,email')->findOrFail($orderId);

        $invoices = $order->invoices()
            ->with(['invoiceItem:id,invoice_id,product_name'])
            ->orderByField($sortField, $sortOrder)
            ->paginate($limit);

        $invoices->getCollection()->transform(fn ($invoice): array => [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'amount' => currencyFormat($invoice->grand_total, $invoice->currency),
            'status' => $invoice->status,
            'date' => $invoice->date,
            'type' => $invoice->type,
            'products' => $invoice->invoiceItem->pluck('product_name')->toArray(),
        ]);

        return successResponse('', $invoices);
    }
}
