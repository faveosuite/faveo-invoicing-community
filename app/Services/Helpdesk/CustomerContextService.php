<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\Enums\OrderAbility;
use App\License\Models\InstallationLog;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Organization\Organization;
use App\Model\Product\Subscription;
use App\Services\Organization\OrganizationPresenter;
use App\Services\Organization\OrganizationRollup;
use App\Services\Payment\CreditBalanceService;
use App\Services\Payment\UnappliedPaymentService;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * One-call context for a helpdesk sidebar: a client (or an organisation) with totals, active
 * orders, recent invoices and payments. Licence codes are only ever masked here.
 */
class CustomerContextService
{
    public function __construct(private readonly OrganizationRollup $rollup) {}

    /**
     * @param  array{orders: int, invoices: int, payments: int, include_inactive: bool}  $limits
     * @return array<string, mixed>
     */
    public function forClient(User $client, string $matchedBy, string $value, array $limits): array
    {
        $organizations = $client->organizations()->with('externalRefs')
            ->orderByDesc('organization_user.is_primary')->orderBy('name')->get();

        [$orders, $moreOrders] = $this->orders([$client->id], $limits['orders'], $limits['include_inactive']);
        [$invoices, $moreInvoices] = $this->invoices([$client->id], $limits['invoices']);
        [$payments, $morePayments] = $this->payments([$client->id], $limits['payments']);

        return [
            'match' => ['by' => $matchedBy, 'value' => $value, 'ambiguous' => false],
            'client' => $this->client($client),
            'organizations' => $organizations->map(fn (Organization $o): array => OrganizationPresenter::brief($o) + [
                'role' => $o->getRelationValue('pivot')?->role,
                'is_primary' => (bool) $o->getRelationValue('pivot')?->is_primary,
            ])->values()->all(),
            'summary' => $this->clientSummary($client),
            'orders' => $orders,
            'invoices' => $invoices,
            'payments' => $payments,
            'has_more' => ['orders' => $moreOrders, 'invoices' => $moreInvoices, 'payments' => $morePayments],
        ];
    }

    /**
     * @param  array{orders: int, invoices: int, payments: int, include_inactive: bool}  $limits
     * @return array<string, mixed>
     */
    public function forOrganization(Organization $organization, string $matchedBy, array $limits): array
    {
        $organization->loadMissing(OrganizationPresenter::WITH)->loadCount('members');
        $memberIds = $organization->memberIds();

        [$orders, $moreOrders] = $this->orders($memberIds, $limits['orders'], $limits['include_inactive'], true);
        [$invoices, $moreInvoices] = $this->invoices($memberIds, $limits['invoices'], true);
        [$payments, $morePayments] = $this->payments($memberIds, $limits['payments'], true);

        $members = $organization->members()
            ->select('users.id', 'users.first_name', 'users.last_name', 'users.email')
            ->orderByDesc('organization_user.is_primary')->orderBy('users.first_name')
            ->limit(20)->get()
            ->map(fn (User $u): array => RecordPresenter::clientBrief($u) + [
                'role' => $u->getRelationValue('pivot')?->role,
                'is_primary' => (bool) $u->getRelationValue('pivot')?->is_primary,
            ])->values()->all();

        return [
            'match' => ['by' => $matchedBy, 'ambiguous' => false],
            'organization' => OrganizationPresenter::present($organization) + [
                'links' => ['admin_url' => RecordPresenter::adminUrl('organizations/'.$organization->id)],
            ],
            'summary' => $this->rollup->summary($organization),
            'members' => $members,
            'orders' => $orders,
            'invoices' => $invoices,
            'payments' => $payments,
            'has_more' => ['members' => count($memberIds) > 20, 'orders' => $moreOrders, 'invoices' => $moreInvoices, 'payments' => $morePayments],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function client(User $client): array
    {
        // The users.manager column shadows the relation of the same name, so read the raw id.
        $salesManagerId = (int) $client->getRawOriginal('manager');
        $salesManager = $salesManagerId > 0 ? User::find($salesManagerId, ['id', 'first_name', 'last_name', 'email']) : null;
        $accountManagerId = (int) $client->getRawOriginal('account_manager');
        $accountManager = $accountManagerId > 0 ? User::find($accountManagerId, ['id', 'first_name', 'last_name', 'email']) : null;
        $mobile = trim((string) $client->mobile);

        return [
            'id' => $client->id,
            'first_name' => $client->first_name,
            'last_name' => $client->last_name,
            'email' => $client->email,
            'company' => $client->company,
            'country' => $client->country,
            'mobile' => $mobile === '' ? null : trim(($client->mobile_code ? '+'.ltrim((string) $client->mobile_code, '+').' ' : '').$mobile),
            'suspended' => $client->trashed(),
            'created_at' => $client->created_at,
            'account_manager' => RecordPresenter::clientBrief($accountManager),
            'sales_manager' => RecordPresenter::clientBrief($salesManager),
            'links' => ['admin_url' => RecordPresenter::adminUrl('users/'.$client->id)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function clientSummary(User $client): array
    {
        $id = $client->id;
        $invoiceTotal = (float) DB::table('invoices')->where('user_id', $id)->sum(DB::raw('CAST(grand_total AS DECIMAL(20,2))'));
        $paid = (float) DB::table('payment_invoice')
            ->join('payments', 'payments.id', '=', 'payment_invoice.payment_id')
            ->join('invoices', 'invoices.id', '=', 'payment_invoice.invoice_id')
            ->where('invoices.user_id', $id)
            ->where('payments.payment_status', 'success')
            ->sum(DB::raw('CAST(payment_invoice.amount AS DECIMAL(20,2))'));

        return [
            'currency' => getCurrencyForClient((string) $client->country),
            'invoice_total' => RecordPresenter::money($invoiceTotal),
            'amount_paid' => RecordPresenter::money($paid),
            'balance' => RecordPresenter::money(max(0, $invoiceTotal - $paid)),
            'credit_balance' => RecordPresenter::money(app(CreditBalanceService::class)->balance($id)),
            'unapplied_balance' => RecordPresenter::money(app(UnappliedPaymentService::class)->balance($id)),
            'invoice_count' => Invoice::where('user_id', $id)->count(),
            'payment_count' => Payment::where('user_id', $id)->count(),
            'order_count' => Order::where('client', $id)->count(),
            'overdue_invoice_count' => Invoice::where('user_id', $id)->whereIn('status', ['pending', 'partially paid'])->count(),
        ];
    }

    /**
     * @param  list<int>  $userIds
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function orders(array $userIds, int $limit, bool $includeInactive, bool $withClient = false): array
    {
        $rows = Order::with([...RecordPresenter::ORDER_WITH, 'installationLogs'])
            ->whereIn('client', $userIds)
            ->when(! $includeInactive, fn (Builder $q) => $q
                ->where('order_status', '!=', 'Terminated')
                ->where(fn (Builder $q) => $q
                    ->whereHas('subscription', fn (Builder $s) => $s->where(fn (Builder $s) => $s->whereNull('ends_at')->orWhere('ends_at', '>=', now()->subDays(30))))
                    ->orWhereDoesntHave('subscription')))
            ->orderByDesc(Subscription::select('ends_at')->whereColumn('subscriptions.order_id', 'orders.id')->limit(1))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $threshold = now()->subDays(7);
        $list = $rows->take($limit)->map(function (Order $order) use ($withClient, $threshold): array {
            $logs = $order->installationLogs;
            $latest = $logs->sortByDesc('installation_last_active_date')->first();

            return RecordPresenter::order($order, $withClient) + [
                'installations' => [
                    'count' => $logs->count(),
                    'active' => $logs->filter(fn (InstallationLog $l): bool => $l->installation_last_active_date !== null && $l->installation_last_active_date >= $threshold)->count(),
                    'latest_version' => $latest?->version_number ?: null,
                ],
                'can_renew' => Gate::allows(OrderAbility::AdminRenew, $order),
                'can_reissue' => Gate::allows(OrderAbility::Reissue, $order),
            ];
        });

        return [array_values($list->all()), $rows->count() > $limit];
    }

    /**
     * @param  list<int>  $userIds
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function invoices(array $userIds, int $limit, bool $withClient = false): array
    {
        $rows = Invoice::with(['orders:orders.id,number', 'user:id,first_name,last_name,email'])
            ->whereIn('user_id', $userIds)
            ->orderByDesc('date')->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        return [array_values($rows->take($limit)->map(fn (Invoice $i): array => RecordPresenter::invoice($i, $withClient))->all()), $rows->count() > $limit];
    }

    /**
     * @param  list<int>  $userIds
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function payments(array $userIds, int $limit, bool $withClient = false): array
    {
        $rows = Payment::with([...RecordPresenter::PAYMENT_WITH, 'user:id,first_name,last_name,email'])
            ->whereIn('user_id', $userIds)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        return [array_values($rows->take($limit)->map(fn (Payment $p): array => RecordPresenter::payment($p, $withClient))->all()), $rows->count() > $limit];
    }
}
