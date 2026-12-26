<?php

namespace App\Http\Controllers\Order;

use App\Enums\OrderAbility;
use App\Events\UserOrderDelete;
use App\Http\Controllers\License\LicensePermissionsController;
use App\Jobs\ReportExport;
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
use App\Services\Helpdesk\LicenceMask;
use App\Services\Helpdesk\RecordPresenter;
use App\User;
use Auth;
use Exception;
use Illuminate\Contracts\Routing\UrlGenerator;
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
        $this->middleware('auth');
        $this->middleware('admin');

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

            $includeSubscription = in_array('subscription', explode(',', (string) $request->input('include', '')), true);

            $paginated->getCollection()->transform(function (Order $order) use ($includeSubscription): array {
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
                    ->unique(fn ($log) => (string) $log->version_number)
                    ->values()
                    ->map(fn ($log) => [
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
                    // Recognisable but unusable: the full code is only on order/{id} for licence-rights callers.
                    'licence_code_masked' => LicenceMask::mask($order->serial_key),
                    ...($includeSubscription ? ['subscription' => self::presentSubscription($order)] : []),
                ];
            });

            return successResponse('', $paginated);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * The order's subscription as the Helpdesk API shows it, or null when it has none.
     *
     * @return array<string, mixed>|null
     */
    private static function presentSubscription(Order $order): ?array
    {
        return $order->subscription ? RecordPresenter::subscription($order->subscription) : null;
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

    public function getOrder(Request $request, int $id, LicenseService $licenseService): JsonResponse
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

        // Integrations without licence rights (and ?mask_licence=1) get only the masked code.
        $maskLicence = LicenceMask::shouldMask($request);
        $licenceCode = $order->serial_key;
        if ($maskLicence) {
            $order->makeHidden('serial_key');
        }

        return successResponse('', [
            'order' => $order,
            'license_details' => [
                'licence_code' => $maskLicence ? null : $licenceCode,
                'licence_code_masked' => LicenceMask::mask($licenceCode),
                'expiry_dates' => $expiryDates,
                // Last four digits of the license, 0 meaning unlimited — same
                // derivation the orders list column uses.
                'agents' => (int) substr((string) $order->serial_key, 12, 16),
                'installation_limit' => $license?->license_limit,
                'license_domain' => $license?->license_domain,
                'license_ip' => $license?->license_ip,
                'license_machine_id' => $license?->license_machine_id,
            ],
            // Lets the edit-license-details UI hide/disable date fields this
            // product's license type isn't permitted to change (see
            // SubscriptionRenewalService::setDate — the write side of the
            // same permission check).
            'permissions' => LicensePermissionsController::getPermissionsForProduct((int) $order->product),
            'is_subscribed' => $order->subscription?->is_subscribed,
            'auto_renew_state' => $order->subscription?->autoRenewState() ?? 'inactive',
            ...$this->renewFlags($order),
            'is_cloud' => in_array($order->getRawOriginal('product'), cloudPopupProducts()),
            'can_reissue' => Gate::allows(OrderAbility::Reissue, $order),
            'payment_log' => $paymentLog,
        ]);
    }

    public function getInstallationDetails(int $orderId): JsonResponse
    {
        try {
            $logs = Order::find($orderId)->installationLogs ?? collect();

            // Same rule as the orders list (Version column, Active / Inactive installation
            // filters): checked in within the last ACTIVE_INSTALL_DAYS days. now()->diffInDays()
            // is signed since Carbon 3, so a past date gave a negative number and every
            // installation, however old, showed as Active.
            $threshold = now()->subDays(OrderSearchController::ACTIVE_INSTALL_DAYS);

            $installationDetails = $logs->map(function ($log) use ($threshold): array {
                $lastActive = $log->installation_last_active_date;
                $isActive = $lastActive && $lastActive->greaterThanOrEqualTo($threshold);

                return [
                    'path' => $log->installation_domain,
                    'ip' => $log->installation_ip,
                    'version' => $log->version_number,
                    'status' => $isActive ? 'Active' : 'Inactive',
                    'last_active_date' => $lastActive,
                ];
            })->values()->all();

            // Always a list: successResponse() drops an empty "data", and API callers (the
            // Faveo Helpdesk app reads $.data) then got null instead of "no installations".
            return response()->json(['success' => true, 'data' => $installationDetails]);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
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
                ->reject(fn (Order $order) => (bool) $order->subscription?->is_deleted)
                ->flatMap(fn (Order $order) => $order->installedDomains()->map(fn ($domain) => [$domain, $order->id]))
                ->all();

            foreach ($tenants as [$domain, $orderId]) {
                event(new UserOrderDelete($domain, $orderId));
            }

            // Per model, so Order::delete() also removes its subscription, invoice links and license.
            $orders->each->delete();

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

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
                $invoice = $order->invoices()->latest()->first();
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
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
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

            $order = Order::with([
                'user:id,first_name,last_name,email',
                'invoices',
            ])->findOrFail($orderId);

            $invoiceIds = $order->invoices->pluck('id')->toArray();

            $payments = Payment::whereHas('invoices', fn ($q) => $q->whereIn('invoices.id', $invoiceIds))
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
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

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
