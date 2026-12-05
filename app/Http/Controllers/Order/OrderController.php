<?php

namespace App\Http\Controllers\Order;

use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use App\Enums\OrderAbility;
use App\Events\UserOrderDelete;
use App\Jobs\ReportExport;
use App\License\Models\Installation;
use App\License\Models\InstallationLog;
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
use App\Payment_log;
use App\Policies\OrderPolicy;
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

        $paymentLog = Payment_log::where('order', $order->number)
            ->where('payment_type', 'Payment method updated')
            ->orderBy('id', 'desc')
            ->first(['payment_method', 'date']);

        $license = $licenseService->findByCode($order->serial_key);

        $installs = $this->currentInstalls($order);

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
            'is_subscribed' => $order->subscription?->is_subscribed,
            'auto_renewal' => app(AutoRenewalManager::class)->summary($order),
            ...$this->renewFlags($order),
            'is_cloud' => in_array($order->getRawOriginal('product'), cloudPopupProducts()),
            'can_reissue' => Gate::allows(OrderAbility::Reissue, $order),
            'payment_log' => $paymentLog,
            'installations' => $installs,
        ]);
    }

    /**
     * The servers holding a slot right now: the live installs of the order's product, which
     * the install limit counts and reissue clears. Last seen and version come from the
     * install log for the same IP; most recently seen first.
     *
     * @return array<int, array{id: int, domain: string|null, ip: string|null, version: string|null, active: bool, last_active: \Illuminate\Support\Carbon|null}>
     */
    private function currentInstalls(Order $order): array
    {
        $code = (string) $order->serial_key;
        $logs = InstallationLog::where('license_code', $code)
            ->orderByDesc('installation_last_active_date')
            ->get(['installation_ip', 'version_number', 'installation_last_active_date']);

        return Installation::where('license_code', $code)
            ->where('product_id', $order->getRawOriginal('product'))
            ->get(['id', 'installation_domain', 'installation_ip', 'version'])
            ->map(function (Installation $install) use ($logs): array {
                $log = $logs->firstWhere('installation_ip', $install->installation_ip);

                return [
                    'id' => $install->id,
                    'domain' => $install->installation_domain,
                    'ip' => $install->installation_ip,
                    'version' => $log->version_number ?? $install->version,
                    'active' => $log?->isActive() ?? false,
                    'last_active' => $log?->installation_last_active_date,
                ];
            })
            ->sortByDesc('last_active')
            ->values()
            ->all();
    }

    /**
     * Frees one slot: removes the install, and the plugin installs on the same server,
     * so the license can be activated somewhere else. The install log stays as history.
     */
    public function unbindInstallation(int $orderId, int $installationId): JsonResponse
    {
        $order = Order::findOrFail($orderId);
        $install = Installation::where('id', $installationId)
            ->where('license_code', (string) $order->serial_key)
            ->first();

        if (! $install) {
            return errorResponse(__('message.record_not_found'), 404);
        }

        Installation::where('license_code', $install->license_code)
            ->where(fn ($q) => $q->where('id', $install->id)
                ->orWhere(fn ($plugins) => $plugins->where('installation_ip', $install->installation_ip)->where('product_id', '!=', $install->product_id)))
            ->delete();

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
                'renewal', 'inact_ins', 'version',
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
