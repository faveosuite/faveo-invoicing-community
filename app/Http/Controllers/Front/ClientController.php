<?php

namespace App\Http\Controllers\Front;

use App\Enums\OrderAbility;
use App\Http\Controllers\Github\GithubApiController;
use App\Http\Controllers\User\AdvanceSearchController;
use App\License\Models\License;
use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\Model\Order\CreditTransaction;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Entitlement;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\Services\EntitlementSalesService;
use App\Services\EntitlementService;
use App\User;
use App\WhatsappIntegration;
use Auth;
use Exception;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Logger;

class ClientController extends BaseClientController
{

    /**
     * @var User
     */
    public $user;

    /**
     * @var Invoice
     */
    public $invoice;

    /**
     * @var Order
     */
    public $order;

    /**
     * @var Subscription
     */
    public $subscription;

    /**
     * @var Payment
     */
    public $payment;

    public function __construct()
    {
        $user = new User;
        $this->user = $user;

        $invoice = new Invoice;
        $this->invoice = $invoice;

        $order = new Order;
        $this->order = $order;

        $subscription = new Subscription;
        $this->subscription = $subscription;

        $payment = new Payment;
        $this->payment = $payment;
    }

    /**
     *  Get all the invoices in data table.
     *
     *
     * @throws Exception
     */
    /** What an invoice is for (Invoice::type), in the order the filter lists them. */
    private const INVOICE_TYPES = ['purchase', 'renewal', 'upgrade_downgrade', 'agent_alteration', 'entitlement_purchase'];

    /**
     * Invoice::type in SQL: metadata.type when set, else is_renewed decides renewal / purchase.
     */
    private function whereInvoiceType(Builder $query, string $type): void
    {
        $query->where(function (Builder $q) use ($type): void {
            $q->where('metadata->type', $type);
            if (in_array($type, ['purchase', 'renewal'], strict: true)) {
                $q->orWhere(fn (Builder $q) => $q->whereNull('metadata->type')->where('is_renewed', $type === 'renewal' ? 1 : 0));
            }
        });
    }

    /**
     * Searches what the table shows: invoice no, order no, and the Paid/Unpaid label.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Invoice>  $query
     */
    private function searchInvoices(\Illuminate\Database\Eloquent\Builder $query, string $search): void
    {
        if ($search === '' || $search === '0') {
            return;
        }

        $label = strtolower($search);
        $query->where(function (Builder $q) use ($search, $label): void {
            $q->where('number', 'like', likePattern($search))
                ->orWhereHas('orders', fn (Builder $o) => $o->where('number', 'like', likePattern($search)))
                ->when(str_starts_with('paid', $label), fn (Builder $q) => $q->orWhere('status', 'success'))
                ->when(str_starts_with('unpaid', $label), fn (Builder $q) => $q->orWhereNotIn('status', ['success', 'void']))
                ->when(str_starts_with('cancelled', $label), fn (Builder $q) => $q->orWhere('status', 'void'));
        });
    }

    public function getInvoices(Request $request): JsonResponse
    {
        // type and product take one value or several (multi-select filters)
        $request->merge([
            'type' => array_values(array_filter((array) $request->input('type', []))),
            'product' => array_values(array_filter((array) $request->input('product', []))),
        ]);
        $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'type' => ['array'],
            'type.*' => ['in:'.implode(',', self::INVOICE_TYPES)],
            'product' => ['array'],
            'product.*' => ['integer'],
            'order' => ['nullable', 'integer'],
            'amount_min' => ['nullable', 'numeric', 'min:0'],
            'amount_max' => ['nullable', 'numeric', 'min:0'],
        ]);
        $query = Invoice::with([
            'orders:id,number,product',
            'invoiceItem:id,invoice_id,product_name,product_id',
            'allocations.payment:id,payment_status',
        ])
            ->select('id', 'number', 'date', 'grand_total', 'billing_pay', 'status', 'currency', 'is_renewed', 'metadata')
            ->where('user_id', Auth::id())
            ->when($request->input('type'), fn (Builder $q, array $types) => $q->where(function (Builder $w) use ($types): void {
                foreach ($types as $type) {
                    $w->orWhere(fn (Builder $one) => $this->whereInvoiceType($one, $type));
                }
            }));

        $this->searchInvoices($query, trim((string) $request->input('search-query', '')));

        // The filter panel
        $query->when($request->date('date_from'), fn (Builder $q, $from) => $q->where('date', '>=', $from->startOfDay()))
            ->when($request->date('date_to'), fn (Builder $q, $to) => $q->where('date', '<=', $to->endOfDay()))
            ->when($request->input('product'), fn (Builder $q, array $ids) => $q->whereHas('invoiceItem', fn (Builder $i) => $i->whereIn('product_id', $ids)))
            ->when($request->integer('order'), fn (Builder $q, int $id) => $q->whereHas('orders', fn (Builder $o) => $o->where('orders.id', $id)))
            // grand_total is a text column: compare it as a number, not as text ("50" > "100")
            ->when($request->filled('amount_min'), fn (Builder $q) => $q->whereRaw('cast(grand_total as decimal(15,2)) >= ?', [(float) $request->input('amount_min')]))
            ->when($request->filled('amount_max'), fn (Builder $q) => $q->whereRaw('cast(grand_total as decimal(15,2)) <= ?', [(float) $request->input('amount_max')]));

        // Partly paid: not settled, but something is in (credit applied or a successful payment)
        $partly = fn (Builder $q) => $q->whereNotIn('status', ['success', 'void'])->where(function (\Illuminate\Database\Eloquent\Builder $w): void {
            $w->where('billing_pay', '>', 0);
            $w->orWhereHas('allocations', function (\Illuminate\Database\Eloquent\Builder $a): void {
                $a->where('amount', '>', 0);
                $a->whereHas('payment', fn (Builder $p) => $p->where('payment_status', 'success'));
            });
        });

        // Tab counts: search and the panel apply, the tab itself does not
        $counts = [
            'all' => (clone $query)->count(),
            'unpaid' => (clone $query)->whereNotIn('status', ['success', 'void'])->count(),
            'partly' => $partly(clone $query)->count(),
            'paid' => (clone $query)->where('status', 'success')->count(),
        ];

        // The tabs; the dashboard's older ?status=pending link still works.
        $status = strtolower((string) $request->input('status', ''));
        if (in_array($status, ['pending', 'success', 'partially paid'], strict: true)) {
            $query->where('status', $status);
        }
        match ($status) {
            'paid' => $query->where('status', 'success'),
            'unpaid' => $query->whereNotIn('status', ['success', 'void']),
            'partly' => $partly($query),
            default => null,
        };

        $allowed = ['number' => 'number', 'date' => 'date', 'grand_total' => 'grand_total'];
        $sortCol = $allowed[$request->input('sort-field', 'date')] ?? 'date';
        $sortDir = $request->input('sort-order', 'desc') === 'asc' ? 'asc' : 'desc';
        $query->orderByField($sortCol, $sortDir);

        $paginated = $query->paginate(max(1, min(100, (int) $request->input('limit', 10))));

        $paginated->getCollection()->transform(function ($invoice): array {
            // The allocated amounts, not the payments' own totals — one payment
            // can be spread over several invoices.
            $paymentTotal = $invoice->allocations
                ->filter(fn ($a): bool => $a->payment?->payment_status === 'success')
                ->sum(fn ($a): float => (float) $a->amount);
            $paid = floatval($invoice->billing_pay ?? 0) + floatval($paymentTotal);
            $balance = max(0, floatval($invoice->grand_total) - $paid);
            $isPaid = strtolower($invoice->status ?? '') === 'success';
            $isCancelled = $invoice->isVoid(); // nothing to pay any more

            return [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'date' => $invoice->date,
                'type' => $invoice->type,
                // What was billed, by name as saved, each with the order it belongs to (matched by
                // product; none yet on an unpaid purchase). The list shows the first, the tooltip all.
                'items' => $invoice->invoiceItem->filter(fn ($i): bool => (bool) $i->product_name)->unique('product_name')
                    ->map(fn ($i): array => [
                        'name' => $i->product_name,
                        'order' => $invoice->orders->first(fn ($o): bool => $i->product_id && (int) $o->getRawOriginal('product') === (int) $i->product_id)?->number,
                    ])->values(),
                'orders' => $invoice->orders->map(fn ($o): array => ['id' => $o->id, 'number' => $o->number])->values(),
                'grand_total' => currencyFormat($invoice->grand_total, $invoice->currency),
                'paid' => currencyFormat($paid, $invoice->currency),
                'balance' => currencyFormat($balance, $invoice->currency),
                'is_partly_paid' => ! $isPaid && ! $isCancelled && $paid > 0 && $balance > 0, // the "Partly paid" pill
                'status' => match (true) {
                    $isPaid => 'Paid',
                    $isCancelled => 'Cancelled',
                    default => 'Unpaid',
                },
                'refund_status' => $isPaid ? $invoice->refundStatus() : null, // pill replaces "Paid"
                'show_pay' => ! $isPaid && ! $isCancelled && floatval($invoice->grand_total) > 0,
                'show_delete' => ! $isPaid && ($invoice->orders->isEmpty() || $invoice->isExtrasPurchase()),
            ];
        });

        // The filter panel's choices: only the client's own products and orders
        $mine = InvoiceItem::whereIn('invoice_id', Invoice::where('user_id', Auth::id())->select('id'));
        $products = Product::whereIn('id', $mine->select('product_id'))->orderBy('name')->get(['id', 'name']);
        $orders = Order::with('productRelation:id,name')->where('client', Auth::id())->latest()->get(['id', 'number', 'product'])
            ->map(fn (Order $o): array => ['id' => $o->id, 'name' => '#'.$o->number.($o->productRelation ? ' · '.$o->productRelation->name : '')]);

        return successResponse('', [...$paginated->toArray(), 'counts' => $counts, 'products' => $products, 'orders' => $orders]);
    }

    /**
     * Client's credit balance, summed across all currencies, and the history
     * behind it read straight from the ledger. The old `credit_activity` table
     * is no longer consulted: it stopped gaining rows when credit moved to the
     * ledger, so it left the client staring at a balance with no explanation.
     */
    public function getCreditBalance(): JsonResponse
    {
        try {
            $user = Auth::user();
            if (! $user instanceof User) {
                return errorResponse(__('message.unauthorized_action'), 401);
            }

            $balance = new AdvanceSearchController()->getExtraAmt($user->id);

            $transactions = CreditTransaction::where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id') // same-second rows would otherwise order arbitrarily
                ->limit(50)
                ->get();

            $invoiceNumbers = Invoice::whereIn('id', $transactions->pluck('invoice_id')->filter())
                ->pluck('number', 'id');

            return successResponse('', [
                'balance' => currencyFormat($balance, getCurrencyForClient($user->country), includeSymbol: true),
                'activity' => $transactions->map(fn ($transaction): array => [
                    'text' => $this->creditActivityText($transaction, $invoiceNumbers[$transaction->invoice_id] ?? null),
                    'created_at' => $transaction->created_at,
                ])->values(),
            ]);
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.something_bad'));
        }
    }

    /**
     * One ledger row as a sentence for the client. Plain text on purpose — the
     * note half of it is written by an admin, and this is rendered in the
     * client's browser.
     */
    private function creditActivityText(CreditTransaction $transaction, ?string $invoiceNumber): string
    {
        $amount = currencyFormat(abs((float) $transaction->amount), $transaction->currency, includeSymbol: true);

        $text = $transaction->type === CreditTransaction::TYPE_APPLIED_TO_INVOICE
            ? __('message.credit_history_applied', ['amount' => $amount, 'number' => $invoiceNumber ?? '—'])
            : __('message.credit_history_added', ['amount' => $amount]);

        return $transaction->note ? $text.' '.$transaction->note : $text;
    }

    /**
     * The order's date features with their labels, in the catalog's order: code, label, ends_at
     * (Y-m-d, null = never). From the license when there is one, else the subscription. Dates that
     * end with the subscription are left out: the subscription's end already says it.
     *
     * @return list<array{code: string, label: string, ends_at: string|null}>
     */
    private function orderDates(?License $license, ?Subscription $subscription): array
    {
        $service = resolve(EntitlementService::class);
        $ends = match (true) {
            $license !== null => $service->dates($license),
            $subscription !== null => $service->currentDates($subscription),
            default => [],
        };

        $termEnd = $subscription?->termEndsAt();
        $dates = [];
        foreach (Entitlement::where('type', 'date')->whereIn('code', array_keys($ends))->orderBy('sort')->orderBy('id')->get(['code', 'label']) as $item) {
            $end = $ends[$item->code];
            if ($end === null ? $termEnd === null : $termEnd?->isSameDay($end)) {
                continue;
            }
            $dates[] = ['code' => $item->code, 'label' => $item->label, 'ends_at' => $end];
        }

        return $dates;
    }

    /**
     * Single order's full detail (license, autorenew, WhatsApp, deploy info,
     * etc.) — split out from getClientOrder() below, which is list-only.
     */
    public function getClientOrderDetail(string $id): JsonResponse
    {
        $order = $this->getClientPanelOrdersData()->where('id', $id)->first();
        if (! $order) {
            return errorResponse(__('message.no_records_found'), 404);
        }

        $latestInvoice = $order->planInvoices->first();
        $user = Auth::user();
        if (! $user instanceof User) {
            return errorResponse(__('message.unauthorized_action'), 401);
        }

        $license = License::where('license_order_number', $order->number)->first(['id', 'license_order_number', 'license_domain', 'license_ip', 'license_machine_id', 'license_code', 'product_id', 'license_limit']);

        // A plan/agent change terminates the old order and creates a new one
        // (see terminated_order_upgrade, written by CloudExtraActivities).
        // Surface that link both ways so the client isn't left looking at a
        // dead order with no explanation, or a new one they don't remember
        // creating themselves.
        $replacementOrderId = \DB::table('terminated_order_upgrade')->where('terminated_order_id', $order->id)->value('upgraded_order_id');
        $predecessorOrderId = \DB::table('terminated_order_upgrade')->where('upgraded_order_id', $order->id)->value('terminated_order_id');
        $replacementOrder = $replacementOrderId ? Order::where('client', $order->client)->find((int) $replacementOrderId) : null;
        $predecessorOrder = $predecessorOrderId ? Order::where('client', $order->client)->find((int) $predecessorOrderId) : null;

        return successResponse('', [
            'id' => $order->id,
            'number' => $order->number,
            'product_name' => $order->productRelation?->name,
            'product_id' => $order->productRelation?->id,
            // The product's own image for the page header; null = none, so the page shows its kind icon.
            'product_image' => Product::imageUrl(Product::whereKey($order->getRawOriginal('product'))->value('image')),
            'version' => $order->subscription?->version,
            'status' => $order->order_status,
            'state' => $order->state(),
            'order_date' => $order->created_at,
            // When the subscription ends (null = never), with the same fallback renewals use.
            'license_ends_at' => $order->subscription?->termEndsAt(),
            'kind' => $kind = $order->kind(),
            // A service order still carries a random serial_key; it is no license, so don't show it.
            'serial_key' => $kind === 'service' ? null : $order->serial_key,
            'license_missing' => $kind !== 'service' && $license === null,
            'license_mode' => $order->license_mode,
            'license_domain' => $license?->license_domain,
            'license_ip' => $license?->license_ip,
            'license_machine_id' => $license?->license_machine_id,
            'entitlements' => ($owner = $license ?? $order->subscription) instanceof \App\License\Models\License || $owner instanceof \App\Model\Product\Subscription ? resolve(EntitlementService::class)->forDisplay($owner) : [], // a service order: its subscription's
            // The plan's date features (Updates, Support…) and when each ends (null = never).
            'dates' => $this->orderDates($license, $order->subscription),
            // Where it's installed now (what the limit counts): the same list the admin page shows.
            'installations' => $installs = $order->currentInstalls(),
            'installations_count' => count($installs),
            // How many servers the license allows (0 = unlimited; null = no license).
            'install_limit' => $license?->license_limit,
            // The order's invoices (original + renewals), for the Billing menu count.
            'invoices_count' => $order->invoices()->count(),
            'has_extras' => $order->order_status !== 'Terminated' && resolve(EntitlementSalesService::class)->forOrder($order) !== [],
            'invoice_id' => $latestInvoice?->id,
            'invoice_number' => $latestInvoice?->number,
            'sub_id' => $order->subscription?->id,
            // The license's count, 0 = unlimited; null before the order has a license.
            'agents' => $order->serial_key ? (int) substr((string) $order->serial_key, -4) : null,
            'current_plan' => $order->subscription?->plan?->name,
            'client_id' => $order->client,
            'is_cloud' => in_array($order->productRelation?->id, cloudPopupProducts()),
            // Instance deleted from the order list — the order stays, its cloud settings don't apply.
            'is_cloud_deleted' => (bool) $order->subscription?->is_deleted,
            'is_subscribed' => (bool) $order->subscription?->is_subscribed,
            'renewal' => $this->renewalSummary($order),
            'can_renew' => Gate::allows(OrderAbility::Renew, $order),
            'can_deploy' => Gate::allows(OrderAbility::Deploy, $order),
            'can_manage_cloud' => Gate::allows(OrderAbility::ManageCloud, $order),
            'can_reissue' => Gate::allows(OrderAbility::Reissue, $order),
            'can_download' => Gate::allows(OrderAbility::Download, $order),
            'can_use_license_file' => Gate::allows(OrderAbility::UseLicenseFile, $order),
            'autorenewal_enabled' => $this->autoRenewalOffered($user),
            'whatsapp_enabled' => (bool) $order->productRelation?->whatsapp_integration,
            'whatsapp_signup_enabled' => (bool) StatusSetting::value('whatsapp_status'),
            'whatsapp_app_id' => WhatsappIntegration::first()?->app_id,
            'whatsapp_config_id' => WhatsappIntegration::first()?->config_id,
            'has_deployable_uploads' => ProductUpload::where('product_id', $order->productRelation?->id)
                ->where('is_private', 0)
                ->whereNotNull('file')
                ->where('file', '!=', '')
                ->exists(),
            'manual_install_guide_url' => Setting::where('id', 1)->value('help_docs_url'),
            'replacement_order' => $replacementOrder ? ['id' => $replacementOrder->id, 'number' => $replacementOrder->number] : null,
            'predecessor_order' => $predecessorOrder ? ['id' => $predecessorOrder->id, 'number' => $predecessorOrder->number] : null,
        ]);
    }

    /**
     * Orders that are live: not terminated and not expired (the "Active" tab).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Order>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Order>
     */
    private function activeOrders(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('order_status', '!=', 'Terminated')->whereNotIn('id', Order::query()->expired()->select('id'));
    }

    /**
     * Paginated order list for the client's My Orders page.
     */
    public function getClientOrder(Request $request): JsonResponse
    {
        // product takes one value or several (multi-select filter)
        $request->merge(['product' => array_values(array_filter((array) $request->input('product', [])))]);
        $request->validate([
            'product' => ['array'],
            'product.*' => ['integer'],
            'ends_within' => ['nullable', 'in:30,60,90,never'],
            'ends_from' => ['nullable', 'date'],
            'ends_to' => ['nullable', 'date'],
            'ordered_from' => ['nullable', 'date'],
            'ordered_to' => ['nullable', 'date'],
            'auto_renew' => ['nullable', 'in:on,off'],
        ]);
        $query = $this->getClientPanelOrdersData();

        $search = trim((string) $request->input('search-query', ''));

        if ($search !== '' && $search !== '0') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('number', 'like', likePattern($search))
                    ->orWhereHas('productRelation', fn (Builder $pq) => $pq->where('name', 'like', likePattern($search)));
            });
        }

        // Dashboard's "Order Renewals" widget links here with this flag — same
        // criteria as its own count in clientDetails().
        if ($request->boolean('renewal')) {
            $query->needsRenewal();
        }

        // The list's type filter: the same split as Order::kind().
        $cloud = cloudPopupProducts();
        match ($request->input('kind')) {
            'cloud' => $query->whereIn('product', $cloud),
            'service' => $query->whereNotIn('product', $cloud)->whereHas('productRelation', fn (Builder $p) => $p->where(fn (Builder $w) => $w->where('issues_license', 0)->orWhereNull('issues_license'))),
            'self_hosted' => $query->whereNotIn('product', $cloud)->whereHas('productRelation', fn (Builder $p) => $p->where('issues_license', '!=', 0)),
            default => null,
        };

        // The filter panel
        // The term end the list shows (Subscription::termEndsAt)
        $termEnd = Subscription::termEndSql();
        $query->when($request->input('product'), fn (Builder $q, array $ids) => $q->whereIn('product', $ids))
            ->when($request->integer('ends_within'), fn (Builder $q, int $days) => $q->whereHas('subscription', fn (Builder $s) => $s->whereRaw("$termEnd between ? and ?", [now(), now()->addDays($days)])))
            ->when($request->input('ends_within') === 'never', fn (Builder $q) => $q->whereDoesntHave('subscription', fn (Builder $s) => $s->whereRaw("$termEnd is not null")))
            ->when($request->date('ends_from'), fn (Builder $q, $from) => $q->whereHas('subscription', fn (Builder $s) => $s->whereRaw("$termEnd >= ?", [$from->startOfDay()])))
            ->when($request->date('ends_to'), fn (Builder $q, $to) => $q->whereHas('subscription', fn (Builder $s) => $s->whereRaw("$termEnd <= ?", [$to->endOfDay()])))
            ->when($request->date('ordered_from'), fn (Builder $q, $from) => $q->where('created_at', '>=', $from->startOfDay()))
            ->when($request->date('ordered_to'), fn (Builder $q, $to) => $q->where('created_at', '<=', $to->endOfDay()))
            ->when($request->input('auto_renew') === 'on', fn (Builder $q) => $q->whereHas('subscription', fn (Builder $s) => $s->where('collection', 'auto')))
            ->when($request->input('auto_renew') === 'off', fn (Builder $q) => $q->whereDoesntHave('subscription', fn (Builder $s) => $s->where('collection', 'auto')));

        // Tab counts: every filter above applies, the tab itself does not
        $counts = [
            'all' => (clone $query)->count(),
            'active' => $this->activeOrders(clone $query)->count(),
            'expired' => (clone $query)->expired()->count(),
        ];

        // The tabs: the same Active / Expired the order page shows.
        match ($request->input('state')) {
            'expired' => $query->expired(),
            'active' => $this->activeOrders($query),
            default => null,
        };

        $sortField = $request->input('sort-field', 'order_date');
        $sortDir = $request->input('sort-order', 'desc') === 'asc' ? 'asc' : 'desc';

        match ($sortField) {
            'number' => $query->orderBy('number', $sortDir),
            'product_name' => $query->orderBy(
                Product::select('name')->whereColumn('id', 'orders.product'),
                $sortDir
            ),
            // "Never ends" (no date) goes last either way, not first when sorting soonest-first
            'license_ends_at', 'ends_at' => $query->orderByRaw("(select $termEnd from subscriptions where subscriptions.order_id = orders.id limit 1) is null")
                ->orderByRaw("(select $termEnd from subscriptions where subscriptions.order_id = orders.id limit 1) $sortDir"),
            default => $query->orderBy('created_at', $sortDir),
        };

        $paginated = $query->paginate(max(1, min(100, (int) $request->input('limit', 10))));

        $user = Auth::user();
        $autoRenewal = $user instanceof User && $this->autoRenewalOffered($user);
        $paginated->getCollection()->transform(function ($order) use ($autoRenewal): array {
            $latestInvoice = $order->planInvoices->first();
            $licenseEndsAt = (string) $order->subscription?->ends_at;

            return [
                'id' => $order->id,
                'number' => $order->number,
                'product_name' => $order->productRelation?->name,
                'version' => $order->subscription?->version,
                'status' => $order->order_status,
                'state' => $order->state(),
                'kind' => $order->kind(),
                'product_image' => Product::imageUrl($order->productRelation?->image),
                // When the paid term ends (null = never), as the order page shows it.
                'ends_at' => $order->subscription?->termEndsAt(),
                'order_date' => $order->created_at,
                'license_ends_at' => $order->subscription?->ends_at,
                // The license's count, 0 = unlimited; null before the order has a license.
                'agents' => $order->serial_key ? (int) substr((string) $order->serial_key, -4) : null,
                'current_plan' => $order->subscription?->plan?->name,
                'product_id' => $order->productRelation?->id,
                'client_id' => $order->client,
                'invoice_number' => $latestInvoice?->number,
                'sub_id' => $order->subscription?->id,
                'autorenewal_enabled' => $autoRenewal, // Renew offers to turn it on
                'is_cloud_deleted' => (bool) $order->subscription?->is_deleted,
                'is_terminated' => $order->order_status === 'Terminated',
                // Action buttons — decided by OrderPolicy, which the endpoints enforce too.
                'can_renew' => Gate::allows(OrderAbility::Renew, $order),
                'can_download' => Gate::allows(OrderAbility::Download, $order),
                'can_delete_cloud' => Gate::allows(OrderAbility::DeleteCloud, $order),
                // Same label the admin order page badges expiry dates with.
                'expiry_status' => strtotime($licenseEndsAt) > 1 ? getExpiryLabel($licenseEndsAt)['status'] : null,
            ];
        });

        // The filter panel's product list: only products this client has ordered
        $products = Product::whereIn('id', Order::where('client', Auth::id())->select('product'))->orderBy('name')->get(['id', 'name']);

        return successResponse('', [...$paginated->toArray(), 'counts' => $counts, 'products' => $products]);
    }

    /**
     * Cloud settings data for the client order view (Vue cloud-settings tab).
     * Returns the current domain, agent count, plan, expiry and the plan list
     * used by the change-domain / change-agents / upgrade-downgrade modals.
     */
    public function getCloudSettings(int $orderId): JsonResponse
    {
        try {
            $user = Auth::user();
            if (! $user instanceof User) {
                return errorResponse(__('message.unauthorized_action'), 401);
            }

            $order = $this->getClientPanelOrdersData()->where('id', $orderId)->first();
            $product = $order?->productRelation;

            if (! $order || ! $product) {
                return errorResponse(__('message.no_records_found'));
            }

            $access = Gate::inspect(OrderAbility::ManageCloud, $order);
            if ($access->denied()) {
                return deniedResponse($access);
            }

            $subscription = $order->subscription;

            $installation_path = $order->installedDomains()->first();

            $planIdOld = $subscription?->plan_id;
            $oldPlan = Plan::find($planIdOld, ['name', 'is_trial']);
            $planName = $oldPlan?->name;

            // Plans available for upgrade/downgrade (other cloud products' plans, free excluded).
            $plans = $this->planPriceProductRelation($product);
            $planIds = array_keys($plans);
            $plans = $this->planDetails($planIds, $user->country, $plans, $product);
            $planOptions = [];
            foreach ($plans as $pid => $pname) {
                $planOptions[] = ['id' => $pid, 'name' => $pname];
            }

            return successResponse('', [
                'order_id' => $order->id,
                'product_id' => $product->id,
                'sub_id' => $subscription?->id,
                'serial_key' => $order->serial_key,
                'installation_path' => $installation_path,
                'current_plan_id' => $planIdOld,
                'current_plan_name' => $planName,
                'is_free_plan' => (bool) $oldPlan?->is_trial,
                'plan_expiry' => $subscription?->ends_at,
                'plans' => $planOptions,
            ]);
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.something_bad'));
        }
    }

    public function renewPopupVue(Request $request, int $productid): JsonResponse
    {
        try {
            $user = Auth::user();
            if (! $user instanceof User) {
                return errorResponse(__('message.unauthorized_action'), 401);
            }

            $currency = getCurrencyForClient($user->country);

            // A recurring order can't renew onto a one-time (lifetime) plan; a one-time
            // order still needs its own plan here to renew updates/support.
            $order = Order::where('client', $user->id)->find($request->integer('order'));
            $isOneTime = (bool) $order?->subscription?->plan?->isOneTime();

            $plans = Plan::query()->renewableFor($productid, $isOneTime, $currency)
                ->with([
                    'planPrice' => fn ($q) => $q->where('currency', $currency)
                        ->where('renew_price', '!=', '0')])
                ->get()
                ->filter(fn ($plan) => $plan->planPrice->isNotEmpty());

            // Names only: the renew window prices the chosen plan line by line
            $planOptions = $plans->map(fn ($plan): array => ['id' => $plan->id, 'name' => $plan->name])->values();

            return successResponse('', [
                'plans' => $planOptions,
                'user_id' => $user->id,
            ]);
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function getInvoicesByOrderId(Request $request, mixed $orderid, mixed $userid, mixed $admin = null): JsonResponse
    {
        try {
            if (! authorizeOwnership((int) $userid, allowAdmin: true)) {
                return errorResponse(__('message.unauthorized_action'), 403);
            }

            $order = Order::where('id', $orderid)->where('client', $userid)->firstOrFail();

            $invoiceIds = $order->invoices()->pluck('invoices.id');

            $allowed = ['number', 'date'];
            $sortCol = in_array($request->input('sort-field'), $allowed, strict: true) ? $request->input('sort-field') : 'date';
            $sortDir = $request->input('sort-order', 'desc') === 'asc' ? 'asc' : 'desc';

            $paginated = Invoice::whereIn('id', $invoiceIds)
                ->select('id', 'number', 'date', 'grand_total', 'currency', 'status', 'is_renewed', 'metadata')
                ->orderBy($sortCol, $sortDir)
                ->paginate(10);

            $paginated->getCollection()->transform(fn ($model): array => [
                'id' => $model->id,
                'number' => $model->number,
                'date' => $model->date,
                'grand_total' => currencyFormat($model->grand_total, $model->currency),
                'status' => $model->status,
                'is_renewed' => (bool) $model->is_renewed,
                'type' => $model->type,
            ]);

            return successResponse('', $paginated);
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Get list of all the versions from Filesystem.
     */
    public function getVersionList(Request $request, int $orderid): JsonResponse
    {
        try {
            $order = Order::with([
                'productRelation:id,github_owner,github_repository,product_type,downloadable,keep_old_downloads',
                'subscription:id,order_id,plan_id,product_id,ends_at,is_deleted,billing_status', // OrderPolicy and the order's state read these
            ])->where('id', $orderid)->where('client', Auth::id())->first();

            if (! $order) {
                return errorResponse(__('message.unauthorized_action'), 403);
            }

            $product = $order->productRelation;
            if (! $product instanceof Product) {
                return errorResponse(__('message.product_relation_not_found'), 404);
            }

            $access = Gate::inspect(OrderAbility::Download, $order);
            if ($access->denied()) {
                return deniedResponse($access);
            }

            if ($product->github_owner && $product->github_repository) {
                return $this->githubVersions($request, $order, $product);
            }

            return $this->uploadVersions($request, $order, $product);
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'), 500);
        }
    }

    /**
     * Release notes are shown as HTML in the client panel: keep the formatting, drop scripts
     * and event handlers (admin text is stored as typed, GitHub's comes from outside).
     */
    private function safeReleaseNotes(string $html): string
    {
        if ($html === strip_tags($html)) {
            return $html;
        }
        $config = \HTMLPurifier_Config::createDefault();
        $config->set('Cache.DefinitionImpl', null); // no on-disk cache: vendor/ isn't writable by the web user

        return (new \HTMLPurifier($config))->purify($html);
    }

    private function githubVersions(Request $request, Order $order, Product $product): JsonResponse
    {
        // Built here, not in the constructor: it loads the GitHub settings row and would
        // otherwise run (and could fail) on every client-panel request.
        $githubApi = resolve(GithubApiController::class);

        $items = collect($githubApi->releases($product->github_owner, $product->github_repository))
            ->map(function (array $release) use ($order): array {
                $canDownload = Gate::allows(OrderAbility::DownloadVersion, [$order, $release['created_at'] ?? null]);

                return [
                    'version' => (string) $release['tag_name'],
                    'release_type' => empty($release['prerelease']) ? 'official' : 'pre_release',
                    'name' => ucfirst((string) $release['name']),
                    'description' => $this->safeReleaseNotes($release['body_html'] ?? ''),
                    'created_at' => $release['created_at'],
                    'can_download' => $canDownload,
                    // Billing's own link: the zip is fetched and stamped server-side, never a GitHub URL.
                    'download_url' => $canDownload
                        ? url(sprintf('download/%s/%s', $order->id, rawurlencode((string) $release['tag_name'])))
                        : null,
                ];
            });

        // The featured cards are picked from every release (ignoring the table's search), and
        // the "previous versions" table lists only the rest — never a card's version again.
        $newestFirst = $items->sortByDesc('created_at')->values();
        $latest = $newestFirst->first();
        $latestOfficial = ($latest['release_type'] ?? null) !== 'official' ? $newestFirst->firstWhere('release_type', 'official') : null;
        $featuredVersions = array_column(array_filter([$latest, $latestOfficial]), 'version');
        $items = $items->reject(fn (array $item): bool => in_array($item['version'], $featuredVersions, strict: true));
        $hasPrevious = $items->isNotEmpty();

        $search = trim((string) $request->input('search-query', ''));
        if ($search !== '') {
            $items = $items->filter(fn (array $item): bool => stripos($item['version'].$item['name'], $search) !== false);
        }

        $allowed = ['version', 'name', 'created_at'];
        $sortField = $request->input('sort-field', 'created_at');
        $sortField = in_array($sortField, $allowed, strict: true) ? $sortField : 'created_at';

        $sortDir = $request->input('sort-order', 'desc') === 'asc' ? 'asc' : 'desc';
        $items = $sortDir === 'asc' ? $items->sortBy($sortField) : $items->sortByDesc($sortField);

        $page = (int) $request->input('page', 1);
        $perPage = (int) $request->input('limit', 10);
        $paginator = new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return successResponse('', $paginator->toArray() + $this->versionPopupMeta(
            $latest,
            $latestOfficial,
            $order->subscription,
            $hasPrevious,
        ));
    }

    /**
     * Extra fields for the version popup, beside the paginated table rows:
     *  - featured: the latest release; when that is an RC/Beta, the latest official one after it
     *    — so customers aren't left to guess among every past version.
     *  - has_previous: whether any version exists beyond the featured ones (the toggle hides otherwise).
     *  - updates_ended_on: drives the "updates ended" notice. Reaching this list after
     *    updates ended means old versions are kept (OrderPolicy::download), so no flag for that.
     *
     * @param  array<string, mixed>|null  $latest
     * @param  array<string, mixed>|null  $latestOfficial
     * @return array<string, mixed>
     */
    private function versionPopupMeta(?array $latest, ?array $latestOfficial, ?Subscription $subscription, bool $hasPrevious): array
    {
        $featured = [];

        if ($latest) {
            $featured = ($latest['release_type'] ?? null) !== 'official'
                ? array_filter([$latest, $latestOfficial])
                : [$latest];
        }

        $downloadsEnd = $subscription?->order ? resolve(EntitlementService::class)->downloadsEndAt($subscription->order) : null;

        return [
            'featured' => $featured,
            'has_previous' => $hasPrevious,
            'updates_ended_on' => $downloadsEnd?->isPast() ? $downloadsEnd->toDateString() : null,
        ];
    }

    private function uploadVersions(Request $request, Order $order, Product $product): JsonResponse
    {
        $search = trim((string) $request->input('search-query', ''));

        $all = ProductUpload::where('product_id', $product->id)
            ->where('is_private', 0)
            ->select('id', 'product_id', 'version', 'title', 'description', 'created_at', 'release_type');

        // Featured cards ignore the table's search — they're always the true latest releases —
        // and the "previous versions" table lists only the rest, never a card's version again.
        $latest = (clone $all)->latest('id')->first();
        $latestOfficial = $latest && $latest->release_type !== 'official'
            ? (clone $all)->where('release_type', 'official')->latest('id')->first()
            : null;
        $base = (clone $all)->whereKeyNot(array_filter([$latest?->id, $latestOfficial?->id]));
        $hasPrevious = (clone $base)->exists();

        if ($search !== '' && $search !== '0') {
            $base->where(function ($q) use ($search): void {
                $q->where('version', 'LIKE', likePattern($search))
                    ->orWhere('title', 'LIKE', likePattern($search))
                    ->orWhere('description', 'LIKE', likePattern($search));
            });
        }

        // Newest = last added (highest id). Sorting the version text would put v9 above v10,
        // so the Version column sorts by the same added order.
        $allowed = ['version' => 'id', 'name' => 'title', 'created_at' => 'created_at'];
        $sortCol = $allowed[$request->input('sort-field', '')] ?? 'id';
        $sortDir = $request->input('sort-order', 'desc') === 'asc' ? 'asc' : 'desc';
        // id breaks ties: bulk uploads share one timestamp, and without a fixed order a row
        // could slip between pages (missing from one, repeated on the next).
        $base->orderBy($sortCol, $sortDir)->orderBy('id', $sortDir);

        $paginator = $base->paginate(max(1, min(100, (int) $request->input('limit', 10))));

        $toRow = function ($version) use ($order): array {
            $canDownload = Gate::allows(OrderAbility::DownloadVersion, [$order, $version->created_at?->toDateTimeString()]);

            return [
                'version' => (string) $version->version,
                'release_type' => getPreReleaseStatusLabel($version->release_type),
                'name' => ucfirst((string) $version->title),
                'description' => $this->safeReleaseNotes(ucfirst($version->description ?? '')),
                'created_at' => $version->created_at,
                'can_download' => $canDownload,
                'download_url' => $canDownload
                    ? url(sprintf('download/%s/%s', $order->id, $version->id))
                    : null,
            ];
        };
        $paginator->getCollection()->transform($toRow);

        return successResponse('', $paginator->toArray() + $this->versionPopupMeta(
            $latest ? $toRow($latest) : null,
            $latestOfficial ? $toRow($latestOfficial) : null,
            $order->subscription,
            $hasPrevious,
        ));
    }

    /**
     *  Gets all the order details for a particular user.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Order>
     */
    public function getClientPanelOrdersData(): \Illuminate\Database\Eloquent\Builder
    {
        return Order::with([
            'productRelation:id,name,image,issues_license,github_owner,github_repository,product_type,whatsapp_integration,downloadable,keep_old_downloads', // OrderPolicy reads these per row
            'subscription:id,order_id,plan_id,version,ends_at,is_subscribed,is_deleted,billing_status,collection',
            'subscription.plan:id,name',
            'subscription.dateGrants', // the term end of one-time orders
            'invoiceItem:id,agents',
            'planInvoices' => fn ($q) => $q->select('invoices.id', 'invoices.number')->latest('invoices.id'),
        ])
            ->where('client', Auth::id());
    }

    /**
     *  Returns to client profile page with needed variables.
     *
     * @throws Exception
     */
    public function profile(Request $request): JsonResponse
    {
        try {
            // With its timezone, or the profile's Timezone box always loads empty.
            $user = $this->user->with('timezone')->where('id', Auth::id())->first();

            return successResponse('', ['user' => $user]);
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Get plan name and id ,options for upgrading or downgrading the cloud plan.
     *
     * @return array<mixed>
     */
    private function planPriceProductRelation(Product $product): array
    {
        return Plan::query()->cloudPlanChangeOptions($product)->pluck('name', 'id')->toArray();
    }

    /**
     * Get renewal price for related plans.
     *
     * @param  array<mixed>  $planIds
     * @param  array<mixed>  $plans
     * @return array<mixed>
     */
    private function planDetails(array $planIds, string $userCountry, array $plans, Product $product): array
    {
        $currency = getCurrencyForClient($userCountry);

        $renewalPrices = PlanPrice::whereIn('plan_id', $planIds)
            ->where('currency', $currency)
            ->latest()
            ->pluck('renew_price', 'plan_id')
            ->toArray();

        foreach (array_keys($plans) as $planId) {
            if (! isset($renewalPrices[$planId])) {
                continue;
            }

            if (! in_array($product->id, cloudPopupProducts())) {
                continue;
            }

            $plans[$planId] .= ' (Renewal price: '.currencyFormat($renewalPrices[$planId], $currency, includeSymbol: true).')';
        }

        return $plans;
    }

    /**
     *  Returns to client individual orders with payment details as datatable.
     *
     *
     * @throws Exception
     */
    public function getPaymentByOrderIdClient(Request $request, int $orderid, int $userid): JsonResponse
    {
        try {
            if (! authorizeOwnership($userid, allowAdmin: true)) {
                return errorResponse(__('message.unauthorized_action'), 403);
            }

            $order = $this->order->where('id', $orderid)->where('client', $userid)->firstOrFail();

            $invoiceIds = $order->invoices()->pluck('invoices.id')->toArray();

            $allowed = ['payment_status', 'created_at'];
            $sortCol = in_array($request->input('sort-field'), $allowed, strict: true) ? $request->input('sort-field') : 'created_at';
            $sortDir = $request->input('sort-order', 'desc') === 'asc' ? 'asc' : 'desc';

            $paginated = $this->payment::query()
                ->with(['invoices:id,number,currency'])
                ->whereHas('invoices', fn (Builder $q) => $q->whereIn('invoices.id', $invoiceIds))
                ->orderBy($sortCol, $sortDir)
                ->paginate(10);

            $paginated->getCollection()->transform(function ($payment): array {
                $firstInvoice = $payment->invoices->first();
                $invoiceCurrency = $firstInvoice ? $firstInvoice->currency : '';

                return [
                    'id' => $payment->id,
                    'invoice_id' => $firstInvoice?->id,
                    'invoice_number' => $payment->invoices->pluck('number')->implode(', ') ?: '—',
                    'amount' => currencyFormat($payment->amount, $payment->currency ?: $invoiceCurrency),
                    'payment_method' => $payment->payment_method,
                    'payment_status' => $payment->payment_status,
                    'created_at' => $payment->created_at,
                ];
            });

            return successResponse('', $paginated);
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /** The customer frees one of their installations (same rule as reissuing the whole license). */
    public function removeInstallation(int $orderId, int $installationId): JsonResponse
    {
        $order = Order::where('client', Auth::id())->find($orderId);
        if (! $order) {
            return errorResponse(__('message.record_not_found'), 404);
        }
        $access = Gate::inspect(OrderAbility::Reissue, $order);
        if ($access->denied()) {
            return deniedResponse($access);
        }
        $install = $order->removeInstall($installationId, evenBlocked: false);
        if (! $install) {
            return errorResponse(__('message.record_not_found'), 404);
        }

        return successResponse(__('message.order_install_removed', ['host' => $install->installation_domain ?: $install->installation_ip]));
    }

    public function deleteInvoice(int $id): JsonResponse
    {
        try {
            $invoice = Invoice::with('orders')->where('user_id', Auth::id())->findOrFail($id);

            // Any payment against it (full or partial) — deleting would orphan the payment records.
            if (strtolower($invoice->status) === 'success' || $invoice->allocations()->exists()) {
                return errorResponse(__('message.cannot_delete_paid_invoice'));
            }
            // A charge on the saved method may still take the money.
            if (Invoice::whereKey($invoice->id)->withoutChargeInFlight()->doesntExist()) {
                return errorResponse(__('message.billing_charge_in_progress'));
            }

            if ($invoice->orders->isNotEmpty() && ! $invoice->isExtrasPurchase()) {
                return errorResponse(__('message.cannot_delete_invoice_with_order'));
            }

            $invoice->delete();

            return successResponse(__('message.deleted-successfully'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function clientDetails(): JsonResponse
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return errorResponse(__('message.unauthenticated'), 401);
        }

        $unpaid = $user->invoice()->whereNotIn('status', ['success', 'void'])->where('grand_total', '>', 0)
            ->latest('date')->get();
        $orders = $this->getClientPanelOrdersData()->where('order_status', '!=', 'Terminated')->latest()->get();
        // Expired, or the paid term ends within 30 days.
        $dueSoon = $orders->filter(function (Order $o): bool {
            $end = $o->subscription?->termEndsAt();

            return $end !== null && $end->lte(now()->addDays(30));
        });
        $autoRenewal = $this->autoRenewalOffered($user);
        $orderRow = fn (Order $o): array => [
            'id' => $o->id,
            'number' => $o->number,
            'product_name' => $o->productRelation?->name,
            'product_image' => Product::imageUrl($o->productRelation?->image),
            'kind' => $o->kind(),
            'state' => $o->state(),
            'ends_at' => $o->subscription?->termEndsAt(),
        ];

        return successResponse('', [
            'pending_invoices_count' => $user->invoice()->where('status', 'pending')->count(),
            'unpaid_invoices_count' => $unpaid->count(),
            'total_orders_count' => $user->order()->count(),
            'active_orders_count' => $orders->filter(fn (Order $o): bool => $o->state() === 'active')->count(),
            'order_renewals_count' => $user->order()->needsRenewal()->count(),
            'renewals_due_count' => $dueSoon->count(),
            // Owed, per currency (an account can hold invoices in more than one).
            'amount_due' => $unpaid->groupBy('currency')
                ->map(fn ($group, $currency): string => currencyFormat($group->sum(fn (Invoice $i): float => $i->outstanding()), (string) $currency))
                ->values()->all(),
            'unpaid_invoices' => $unpaid->take(5)->map(fn (Invoice $i): array => [
                'id' => $i->id,
                'number' => $i->number,
                'date' => $i->date,
                'balance' => currencyFormat($i->outstanding(), $i->currency),
            ])->values()->all(),
            'renewals_due' => $dueSoon->take(5)->map(fn (Order $o): array => [...$orderRow($o), 'product_id' => $o->productRelation?->id,
                'sub_id' => $o->subscription?->id, 'client_id' => $o->client, 'autorenewal_enabled' => $autoRenewal, 'agents' => $o->serial_key ? (int) substr((string) $o->serial_key, -4) : null, 'can_renew' => Gate::allows(OrderAbility::Renew, $o)])->values()->all(),
        ]);
    }

    /** The billing engine's view of the order (status, next charge, method, actions), or null when it does not renew. */
    /** @return array<string, mixed>|null */
    private function renewalSummary(Order $order): ?array
    {
        $sub = \App\Model\Product\Subscription::where('order_id', $order->id)->first();

        return $sub?->current_period_end !== null ? resolve(BillingSubscriptionController::class)->summary($sub) : null;
    }

    /** Whether this customer can save a payment method for automatic renewal (a gateway for their currency has it switched on). */
    private function autoRenewalOffered(User $user): bool
    {
        return StatusSetting::autoRenewalGateways(getCurrencyForClient((string) $user->country)) !== [];
    }
}
