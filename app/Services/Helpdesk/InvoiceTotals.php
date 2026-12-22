<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\Model\Order\Invoice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Invoice totals for a set of clients, per currency, on the same rule as
 * Invoice::reportedAmounts(): an invoice marked paid owes nothing even when it has no
 * payment_invoice allocation, and each invoice's balance is worked out on its own (an
 * overpaid invoice does not reduce what another one owes).
 */
final class InvoiceTotals
{
    /**
     * @param  list<int>  $userIds
     * amount_paid counts an invoice marked paid in full (settled); payments_received counts only
     * the successful payments allocated to the invoices, as the client profile's "Paid" does.
     *
     * @return Collection<string, array{currency: string, invoices: int, invoice_total: float, amount_paid: float, balance: float, payments_received: float}>
     */
    public static function byCurrency(array $userIds): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        $allocated = DB::table('payment_invoice')
            ->join('payments', 'payments.id', '=', 'payment_invoice.payment_id')
            ->join('invoices', 'invoices.id', '=', 'payment_invoice.invoice_id')
            ->whereIn('invoices.user_id', $userIds)
            ->where('payments.payment_status', 'success')
            ->groupBy('payment_invoice.invoice_id')
            ->selectRaw('payment_invoice.invoice_id as invoice_id, SUM(CAST(payment_invoice.amount AS DECIMAL(20,2))) as paid');

        $statuses = implode(', ', array_map(fn (string $s): string => "'".$s."'", Invoice::SETTLED_STATUSES));
        $settled = "LOWER(invoices.status) IN ({$statuses})";
        $total = 'CAST(invoices.grand_total AS DECIMAL(20,2))';
        $paid = 'COALESCE(alloc.paid, 0)';

        return DB::table('invoices')
            ->leftJoinSub($allocated, 'alloc', 'alloc.invoice_id', '=', 'invoices.id')
            ->whereIn('invoices.user_id', $userIds)
            ->groupBy('invoices.currency')
            ->selectRaw(
                "invoices.currency as currency, COUNT(*) as invoices, SUM({$total}) as invoice_total, "
                ."SUM(CASE WHEN {$settled} THEN GREATEST({$total}, {$paid}) ELSE {$paid} END) as amount_paid, "
                ."SUM(CASE WHEN {$settled} THEN 0 ELSE GREATEST(0, {$total} - {$paid}) END) as balance, "
                ."SUM({$paid}) as payments_received"
            )
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->currency => [
                'currency' => (string) $row->currency,
                'invoices' => (int) $row->invoices,
                'invoice_total' => (float) $row->invoice_total,
                'amount_paid' => (float) $row->amount_paid,
                'balance' => (float) $row->balance,
                'payments_received' => (float) $row->payments_received,
            ]]);
    }
}
