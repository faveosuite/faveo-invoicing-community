<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Organization\Organization;
use App\Model\Product\Subscription;
use App\Services\Helpdesk\RecordPresenter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Totals and listings across all members of an organisation.
 */
class OrganizationRollup
{
    /**
     * @return array<string, mixed>
     */
    public function summary(Organization $organization): array
    {
        $memberIds = $organization->memberIds();

        if ($memberIds === []) {
            return [
                'members_count' => 0, 'currencies' => [], 'invoice_count' => 0, 'payment_count' => 0,
                'order_count' => 0, 'active_order_count' => 0, 'overdue_invoice_count' => 0, 'next_expiry' => null,
            ];
        }

        $totals = DB::table('invoices')->whereIn('user_id', $memberIds)
            ->groupBy('currency')
            ->selectRaw('currency, SUM(CAST(grand_total AS DECIMAL(20,2))) as invoice_total, COUNT(*) as invoices')
            ->get()->keyBy('currency');

        $paid = DB::table('payment_invoice')
            ->join('payments', 'payments.id', '=', 'payment_invoice.payment_id')
            ->join('invoices', 'invoices.id', '=', 'payment_invoice.invoice_id')
            ->whereIn('invoices.user_id', $memberIds)
            ->where('payments.payment_status', 'success')
            ->groupBy('invoices.currency')
            ->selectRaw('invoices.currency as currency, SUM(CAST(payment_invoice.amount AS DECIMAL(20,2))) as paid')
            ->pluck('paid', 'currency');

        $currencies = $totals->map(function ($row, $currency) use ($paid): array {
            $total = (float) $row->invoice_total;
            $amountPaid = (float) ($paid[$currency] ?? 0);

            return [
                'currency' => (string) $currency,
                'invoice_total' => RecordPresenter::money($total),
                'amount_paid' => RecordPresenter::money($amountPaid),
                'balance' => RecordPresenter::money(max(0, $total - $amountPaid)),
            ];
        })->values()->all();

        $orderIds = Order::whereIn('client', $memberIds)->pluck('id');
        $activeSubs = Subscription::whereIn('order_id', $orderIds)->where('ends_at', '>=', now());

        return [
            'members_count' => count($memberIds),
            'currencies' => $currencies,
            'invoice_count' => (int) $totals->sum('invoices'),
            'payment_count' => Payment::whereIn('user_id', $memberIds)->count(),
            'order_count' => $orderIds->count(),
            'active_order_count' => (clone $activeSubs)->distinct()->count('order_id'),
            'overdue_invoice_count' => Invoice::whereIn('user_id', $memberIds)->whereIn('status', ['pending', 'partially paid'])->count(),
            'next_expiry' => (clone $activeSubs)->min('ends_at'),
        ];
    }

    /**
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function orders(Organization $organization, int $limit, int $page): LengthAwarePaginator
    {
        $paginator = Order::with(RecordPresenter::ORDER_WITH)
            ->whereIn('client', $organization->memberIds())
            ->orderByDesc('id')
            ->paginate($limit, ['*'], 'page', $page);

        return $paginator->through(fn (Order $order): array => RecordPresenter::order($order, true));
    }

    /**
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function invoices(Organization $organization, int $limit, int $page): LengthAwarePaginator
    {
        $paginator = Invoice::with(['user:id,first_name,last_name,email', 'orders:orders.id,number'])
            ->whereIn('user_id', $organization->memberIds())
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate($limit, ['*'], 'page', $page);

        return $paginator->through(fn (Invoice $invoice): array => RecordPresenter::invoice($invoice, true));
    }

    /**
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function payments(Organization $organization, int $limit, int $page): LengthAwarePaginator
    {
        $paginator = Payment::with([...RecordPresenter::PAYMENT_WITH, 'user:id,first_name,last_name,email'])
            ->whereIn('user_id', $organization->memberIds())
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($limit, ['*'], 'page', $page);

        return $paginator->through(fn (Payment $payment): array => RecordPresenter::payment($payment, true));
    }
}
