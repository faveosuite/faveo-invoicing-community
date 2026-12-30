<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\Enums\OrderAbility;
use App\License\Models\Installation;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Order\UserCreditBalance;
use App\Model\Organization\Organization;
use App\Model\Product\Subscription;
use App\Services\Organization\OrganizationPresenter;
use App\Services\Organization\OrganizationRollup;
use App\Services\Payment\UnappliedPaymentService;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * One-call context for a helpdesk sidebar: a client (or an organisation) with totals, active
 * orders, recent invoices and payments. Licence codes are only ever masked here.
 */
class CustomerContextService
{
    /** The amounts of the client summary, per currency. */
    private const MONEY_KEYS = ['invoice_total', 'amount_paid', 'balance', 'credit_balance', 'unapplied_balance'];

    public function __construct(private readonly OrganizationRollup $rollup) {}

    /**
     * @param  array{orders: int, invoices: int, payments: int, include_inactive: bool, pages?: array{orders?: int, invoices?: int, payments?: int}}  $limits
     * @return array<string, mixed>
     */
    public function forClient(User $client, string $matchedBy, string $value, array $limits): array
    {
        $organizations = $client->organizations()->with(OrganizationPresenter::BRIEF_WITH)
            ->orderByDesc('organization_user.is_primary')->orderBy('name')->get();
        $pages = self::pages($limits);

        [$orders, $moreOrders] = $this->orders([$client->id], $limits['orders'], $limits['include_inactive'], false, $pages['orders']);
        [$invoices, $moreInvoices] = $this->invoices([$client->id], $limits['invoices'], false, $pages['invoices']);
        [$payments, $morePayments] = $this->payments([$client->id], $limits['payments'], false, $pages['payments']);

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
            'next_page' => self::nextPages($pages, ['orders' => $moreOrders, 'invoices' => $moreInvoices, 'payments' => $morePayments]),
        ];
    }

    /**
     * @param  array{orders: int, invoices: int, payments: int, include_inactive: bool, pages?: array{orders?: int, invoices?: int, payments?: int}}  $limits
     * @return array<string, mixed>
     */
    public function forOrganization(Organization $organization, string $matchedBy, array $limits): array
    {
        $organization->loadMissing(OrganizationPresenter::WITH)->loadCount('members');
        $memberIds = $organization->memberIds();
        $pages = self::pages($limits);

        [$orders, $moreOrders] = $this->orders($memberIds, $limits['orders'], $limits['include_inactive'], true, $pages['orders']);
        [$invoices, $moreInvoices] = $this->invoices($memberIds, $limits['invoices'], true, $pages['invoices']);
        [$payments, $morePayments] = $this->payments($memberIds, $limits['payments'], true, $pages['payments']);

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
            'next_page' => self::nextPages($pages, ['orders' => $moreOrders, 'invoices' => $moreInvoices, 'payments' => $morePayments]),
        ];
    }

    /**
     * The page asked for of each list (1 = the latest).
     *
     * @param  array{pages?: array{orders?: int, invoices?: int, payments?: int}}  $limits
     * @return array{orders: int, invoices: int, payments: int}
     */
    private static function pages(array $limits): array
    {
        $pages = $limits['pages'] ?? [];

        return [
            'orders' => max(1, (int) ($pages['orders'] ?? 1)),
            'invoices' => max(1, (int) ($pages['invoices'] ?? 1)),
            'payments' => max(1, (int) ($pages['payments'] ?? 1)),
        ];
    }

    /**
     * The next page of each list, or null when this one was its last.
     *
     * @param  array{orders: int, invoices: int, payments: int}  $pages
     * @param  array{orders: bool, invoices: bool, payments: bool}  $more
     * @return array{orders: int|null, invoices: int|null, payments: int|null}
     */
    private static function nextPages(array $pages, array $more): array
    {
        return [
            'orders' => $more['orders'] ? $pages['orders'] + 1 : null,
            'invoices' => $more['invoices'] ? $pages['invoices'] + 1 : null,
            'payments' => $more['payments'] ? $pages['payments'] + 1 : null,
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
        return [
            'id' => $client->id,
            'first_name' => $client->first_name,
            'last_name' => $client->last_name,
            'email' => $client->email,
            'company' => $client->company,
            'country' => $client->country,
            'mobile' => self::mobileNumber($client),
            'suspended' => $client->trashed(),
            'created_at' => $client->created_at,
            'account_manager' => RecordPresenter::clientBrief($accountManager),
            'sales_manager' => RecordPresenter::clientBrief($salesManager),
            'links' => ['admin_url' => RecordPresenter::adminUrl(RecordPresenter::clientAdminPath($client))],
        ];
    }

    /**
     * The client's totals. Amounts in different currencies are never added up: when the invoices,
     * credit and unapplied payments are all in one currency (or there are none) the totals are in
     * it; otherwise the totals and `currency` are null and `currencies` has each currency's own, as
     * the organisation roll-up.
     *
     * @return array<string, mixed>
     */
    public function clientSummary(User $client): array
    {
        $id = $client->id;
        $currencies = self::currencyTotals($id);
        $several = count($currencies) > 1;
        $totals = $several ? [] : ($currencies[0] ?? array_fill_keys(self::MONEY_KEYS, RecordPresenter::money(0)));

        return [
            'currency' => $several ? null : ($currencies[0]['currency'] ?? getCurrencyForClient((string) $client->country)),
            'invoice_total' => $totals['invoice_total'] ?? null,
            'amount_paid' => $totals['amount_paid'] ?? null,
            'balance' => $totals['balance'] ?? null,
            'credit_balance' => $totals['credit_balance'] ?? null,
            'unapplied_balance' => $totals['unapplied_balance'] ?? null,
            'currencies' => $currencies,
            'invoice_count' => Invoice::where('user_id', $id)->count(),
            'payment_count' => Payment::where('user_id', $id)->count(),
            'order_count' => Order::where('client', $id)->count(),
            'overdue_invoice_count' => Invoice::where('user_id', $id)->whereIn('status', ['pending', 'partially paid'])->count(),
        ];
    }

    /**
     * Each currency the client has invoices, credit or unapplied payments in, with its own totals.
     *
     * @return list<array{currency: string, invoice_total: string, amount_paid: string, balance: string, credit_balance: string, unapplied_balance: string}>
     */
    private static function currencyTotals(int $userId): array
    {
        $invoices = InvoiceTotals::byCurrency([$userId]);
        $credit = UserCreditBalance::where('user_id', $userId)->where('balance', '!=', 0)->pluck('balance', 'currency');
        $unapplied = collect(app(UnappliedPaymentService::class)->balances($userId))->filter(fn (array $row): bool => abs((float) $row['balance']) >= 0.005)->pluck('balance', 'currency');
        $codes = collect([...$invoices->keys()->all(), ...$credit->keys()->all(), ...$unapplied->keys()->all()])
            ->map(fn ($code): string => (string) $code)->unique()->sort()->values();

        return array_values(array_map(fn (string $code): array => [
            'currency' => $code,
            'invoice_total' => RecordPresenter::money($invoices[$code]['invoice_total'] ?? 0),
            'amount_paid' => RecordPresenter::money($invoices[$code]['amount_paid'] ?? 0),
            'balance' => RecordPresenter::money($invoices[$code]['balance'] ?? 0),
            'credit_balance' => RecordPresenter::money($credit[$code] ?? 0),
            'unapplied_balance' => RecordPresenter::money($unapplied[$code] ?? 0),
        ], $codes->all()));
    }

    /**
     * @param  list<int>  $userIds
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function orders(array $userIds, int $limit, bool $includeInactive, bool $withClient = false, int $page = 1): array
    {
        $rows = Order::with([...RecordPresenter::ORDER_WITH, 'licensedInstallations'])
            ->whereIn('client', $userIds)
            ->when(! $includeInactive, fn (Builder $q) => $q
                ->where('order_status', '!=', 'Terminated')
                ->where(fn (Builder $q) => $q
                    ->whereHas('subscription', fn (Builder $s) => $s->where(fn (Builder $s) => $s->whereNull('ends_at')->orWhere('ends_at', '>=', now()->subDays(30))))
                    ->orWhereDoesntHave('subscription')))
            ->orderByDesc(Subscription::select('ends_at')->whereColumn('subscriptions.order_id', 'orders.id')->limit(1))
            ->orderByDesc('id')
            ->offset(($page - 1) * $limit)
            ->limit($limit + 1)
            ->get();

        $list = $rows->take($limit)->map(function (Order $order) use ($withClient): array {
            // As Order::currentInstalls(), from the relation loaded for every row at once; most recently seen first.
            $installs = Installation::onePerPlace($order->licensedInstallations->where('product_id', $order->getRawOriginal('product')));

            return RecordPresenter::order($order, $withClient) + [
                'installations' => [
                    'count' => $installs->count(),
                    'active' => $installs->filter(fn (Installation $install): bool => $install->activity() === 'active')->count(),
                    'latest_version' => $installs->first()?->version ?: null,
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
    private function invoices(array $userIds, int $limit, bool $withClient = false, int $page = 1): array
    {
        $rows = Invoice::with(['orders:orders.id,number', 'user:id,first_name,last_name,email'])
            ->whereIn('user_id', $userIds)
            ->orderByDesc('date')->orderByDesc('id')
            ->offset(($page - 1) * $limit)
            ->limit($limit + 1)
            ->get();

        return [array_values($rows->take($limit)->map(fn (Invoice $i): array => RecordPresenter::invoice($i, $withClient))->all()), $rows->count() > $limit];
    }

    /**
     * @param  list<int>  $userIds
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function payments(array $userIds, int $limit, bool $withClient = false, int $page = 1): array
    {
        $rows = Payment::with([...RecordPresenter::PAYMENT_WITH, 'user:id,first_name,last_name,email'])
            ->whereIn('user_id', $userIds)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->offset(($page - 1) * $limit)
            ->limit($limit + 1)
            ->get();

        return [array_values($rows->take($limit)->map(fn (Payment $p): array => RecordPresenter::payment($p, $withClient))->all()), $rows->count() > $limit];
    }

    /**
     * "+1 5550100": the number with its country code, or null when there is none.
     */
    private static function mobileNumber(User $client): ?string
    {
        $mobile = trim((string) $client->mobile);
        if ($mobile === '') {
            return null;
        }
        $code = $client->mobile_code ? '+'.ltrim((string) $client->mobile_code, '+').' ' : '';

        return trim($code.$mobile);
    }
}
