<?php

namespace App\Traits;

use App\Model\Order\CreditTransaction;
use App\Model\Order\Invoice;
use App\Model\Order\Payment;
use App\Model\Organization\Organization;
use App\Services\Payment\CreditBalanceService;
use Carbon\Exceptions\InvalidFormatException;
use Exception;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

// ////////////////////////////////////////////////////////////////////////////
// ADVANCE SEARCH FOR INVOICE AND COUPON CODE CALCULATION
// ////////////////////////////////////////////////////////////////////////////

trait CoupCodeAndInvoiceSearch
{
    /**
     * @return \Illuminate\Database\Eloquent\Builder<Invoice>
     */
    public function advanceSearch(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        // withTrashed: a soft-deleted customer's invoices still show their name (same as the orders list).
        return Invoice::with([
            'user' => fn ($q) => $q->withTrashed()->select('id', 'first_name', 'last_name', 'email', 'mobile', 'mobile_code', 'country', 'deleted_at'),
            'payments',
            'invoiceItem',
        ])
            ->when($request->name, function ($query, $name): void {
                $query->whereHas('user', function (Builder $q) use ($name): void {
                    $q->whereRaw('CONCAT(first_name, " ", last_name) LIKE ?', [likePattern($name)]);
                });
            })
            ->when($request->invoice_no_exact ?: $request->invoice_no, fn ($query, $invoice_no) => $query->where('number', $invoice_no)
            )
            ->when($request->client, fn ($query, $client) => $query->where('user_id', $client))
            // Invoices of every client in a (staff-only) organisation.
            ->when($request->organization_id, fn ($query, $organizationId) => $query->whereIn('user_id', Organization::liveMemberIdsQuery((int) $organizationId)))
            ->when($request->updated_since, function ($query, $since): void {
                try {
                    $query->where('updated_at', '>=', Date::parse((string) $since));
                } catch (InvalidFormatException) {
                    throw ValidationException::withMessages(['updated_since' => __('validation.date', ['attribute' => 'updated_since'])]);
                }
            })
            ->when($request->status, fn ($query, $status) => $query->where('status', $status)
            )
            ->when($request->currency, fn ($query, $currency) => $query->where('currency', $currency)
            )
            ->when($request->product, function ($query, $product): void {
                $query->whereHas('invoiceItem', function (Builder $q) use ($product): void {
                    $q->where('product_id', $product);
                });
            })
            ->when($request->from_date, fn ($query, $from) => $query->where('date', '>=', userDayStart($from)))
            ->when($request->to_date, fn ($query, $to) => $query->where('date', '<=', userDayEnd($to)));
    }

    public function deleteBulkInvoices(Request $request): JsonResponse
    {
        try {
            $ids = $request->input('invoice_ids', []);

            if (empty($ids)) {
                return errorResponse(__('message.select-a-row'));
            }

            // One by one through Invoice::delete(): a query-builder delete skipped its cleanup and
            // left payments allocated to invoices that no longer exist (the money vanished from
            // the client's balance) plus orphaned items and order links.
            $invoices = $this->invoice->whereIn('id', $ids)->get(); // @phpstan-ignore property.notFound

            // Deleting an order's purchase invoice drops its link but keeps the order and its
            // subscription, which then breaks renewal: delete the order first (it unlinks itself).
            // An unpaid renewal / agent-change invoice is different — the order doesn't depend on
            // it, and while it's open it blocks renewing again — so that one can go.
            if ($invoices->contains(fn ($invoice) => $invoice->orders()->exists()
                && (((int) $invoice->is_renewed !== 1 && ! $invoice->isExtrasPurchase()) || $invoice->payments()->exists()))) {
                return errorResponse(__('message.cannot_delete_invoice_with_order'));
            }

            // A charge on a saved method may still take the money: with the invoice gone it would have nothing to pay.
            if ($invoices->isNotEmpty() && Invoice::whereIn('id', $invoices->modelKeys())->withoutChargeInFlight()->count() !== $invoices->count()) {
                return errorResponse(__('message.billing_charge_in_progress'));
            }

            $invoices->each->delete();

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function deleteBulkPayments(Request $request): JsonResponse
    {
        try {
            $ids = $request->input('payment_ids', []);

            if (empty($ids)) {
                return errorResponse(__('message.select-a-row'));
            }

            $payments = $this->payment->whereIn('id', $ids)->get(); // @phpstan-ignore property.notFound

            foreach ($payments as $payment) {
                // A payment can be settling several invoices, so every one it
                // touched has to be re-derived once it is gone.
                $invoices = $payment->invoices()->get();

                // A credit-funded payment was drawn from the client's balance,
                // so undoing it has to put the credit back — otherwise deleting
                // the row un-pays the invoice and destroys the credit with it.
                if ($payment->payment_method === 'Credit Balance' && (float) $payment->amount > 0) {
                    resolve(CreditBalanceService::class)->grant(
                        (int) $payment->user_id,
                        $payment->currency ?: (string) $invoices->first()?->currency,
                        (float) $payment->amount,
                        CreditTransaction::TYPE_MANUAL_GRANT,
                        invoiceId: $invoices->first()?->id,
                        // Clients see this note but never payment ids, so name the invoice by its number.
                        note: 'Reversed on deletion of payment'.($invoices->first()?->number ? ' for invoice #'.$invoices->first()->number : ''),
                    );
                }

                $payment->invoices()->detach();
                $payment->delete();

                foreach ($invoices as $invoice) {
                    $invoice->refreshStatus();
                }
            }

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }
}
