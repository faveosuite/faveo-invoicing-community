<?php

declare(strict_types=1);

namespace App\Billing\Invoicing;

use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Subscriptions\BillingPeriod;
use App\Http\Controllers\Order\BaseRenewController;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Support\Money;
use App\Services\AgentCountService;
use App\Services\Payment\InvoicePaymentService;
use App\Services\Payment\ProcessingFee;
use App\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Issues the invoice for a subscription's next period: one per subscription and period (a
 * repeated run returns the same one), due on the period's first day, priced by RenewalPricer.
 * An automatically collected one includes its gateway's fee; one the customer's credit covers
 * is paid on the spot.
 */
class RenewalInvoiceGenerator
{
    public function __construct(private readonly RenewalPricer $pricer, private readonly Recorder $events)
    {
    }

    public function preview(Subscription $sub): RenewalPreview
    {
        $period = $this->nextPeriod($sub);
        $gateway = $this->gatewayOf($sub);

        return new RenewalPreview($period['start'], $period['end'], $period['start'], $this->pricer->price($sub, $gateway), $gateway);
    }

    public function createFor(Subscription $sub): Invoice
    {
        try {
            $invoice = DB::transaction(function () use ($sub): Invoice {
                $sub = Subscription::whereKey($sub->id)->lockForUpdate()->firstOrFail();
                $period = $this->nextPeriod($sub);
                // A voided invoice (an admin cancelled it) is replaced: voiding never gives the period free.
                $existing = Invoice::where('subscription_id', $sub->id)->where('period_start', $period['start']->toDateString())->where('status', '!=', 'void')->first();
                if ($existing instanceof Invoice) {
                    return $existing;
                }

                return $this->issue($sub, $period);
            });
        } catch (UniqueConstraintViolationException) {
            $period = $this->nextPeriod($sub);

            return Invoice::where('subscription_id', $sub->id)->where('period_start', $period['start']->toDateString())->where('status', '!=', 'void')->firstOrFail();
        }

        if ($invoice->wasRecentlyCreated || $invoice->getRawOriginal('status') === 'pending') {
            if ((float) $invoice->grand_total <= 0) {
                // Nothing to pay (a free or fully discounted renewal): settled now, which renews it.
                resolve(\App\Services\Payment\PostPaymentService::class)->handle($invoice, 'None');
            } else {
                $this->payWithCredit($invoice);
            }
        }

        return $invoice->fresh() ?? $invoice;
    }

    /** @param array{start: \Carbon\CarbonImmutable, end: \Carbon\CarbonImmutable} $period */
    private function issue(Subscription $sub, array $period): Invoice
    {
        $gateway = $this->gatewayOf($sub);
        $price = $this->pricer->price($sub, $gateway);
        $user = User::findOrFail($sub->user_id);
        $product = Product::findOrFail($sub->product_id);

        $item = (new BaseRenewController)->generateInvoice($product, $user, (int) $sub->order_id, (int) $sub->plan_id,
            Money::fromMinor($price->netMinor, $price->currency), '', resolve(AgentCountService::class)->total(Order::findOrFail($sub->order_id)), $price->currency);
        if (! $item instanceof InvoiceItem) {
            throw new NotRenewable('The renewal invoice could not be created.');
        }
        $invoice = Invoice::findOrFail($item->invoice_id);
        $invoice->update([
            'subscription_id' => $sub->id,
            'billing_reason' => 'renewal',
            'period_start' => $period['start']->toDateString(),
            'period_end' => $period['end']->toDateString(),
            'due_date' => $period['start']->toDateString(),
            'grand_total' => Money::fromMinor($price->totalMinor, $price->currency),
            'processing_fee' => $price->feeMinor > 0 ? ProcessingFee::label($price->feePercent) : null,
        ]);
        $invoice->wasRecentlyCreated = true;

        $this->events->record(BillingEventType::InvoiceIssued, $invoice, [
            // A subscription still renewed by its old gateway subscription gets no "pay this invoice" email.
            'subscription_id' => $sub->id, 'auto' => $sub->chargesAutomatically() || $sub->legacy_gateway_subscription_id !== null, 'total_minor' => $price->totalMinor, 'currency' => $price->currency,
            'due_date' => $period['start']->toDateString(), 'period_start' => $period['start']->toDateString(), 'period_end' => $period['end']->toDateString(),
        ]);

        return $invoice;
    }

    /** Credit that covers the whole renewal pays it now (and renews through the payment handler). */
    private function payWithCredit(Invoice $invoice): void
    {
        $payments = resolve(InvoicePaymentService::class);
        $owed = $invoice->outstanding();
        if ($owed > 0 && $payments->creditApplied($invoice) >= $owed) {
            $payments->applyCredit($invoice);
        }
    }

    /** @return array{start: \Carbon\CarbonImmutable, end: \Carbon\CarbonImmutable} */
    private function nextPeriod(Subscription $sub): array
    {
        $months = $sub->plan?->intervalMonths();
        if ($sub->current_period_end === null || $months === null) {
            throw new NotRenewable("Subscription {$sub->id} has no renewal period.");
        }

        return BillingPeriod::next($sub->current_period_end, $months, $sub->billing_anchor_day ?? $sub->current_period_end->addDay()->day);
    }

    private function gatewayOf(Subscription $sub): ?string
    {
        return $sub->chargesAutomatically() ? $sub->paymentMethod()?->gateway : null;
    }
}
