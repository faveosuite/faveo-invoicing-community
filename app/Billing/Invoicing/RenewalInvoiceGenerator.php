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
use App\Model\Payment\PaymentAttempt;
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

                return $this->useCustomersInvoice($sub, $period) ?? $this->issue($sub, $period);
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

    /**
     * The customer already pressed Renew and hasn't paid: their invoice becomes this period's renewal
     * invoice, so there is only one to pay. For another plan it is cancelled instead, unless money is
     * already on it or on its way.
     *
     * @param array{start: \Carbon\CarbonImmutable, end: \Carbon\CarbonImmutable} $period
     */
    private function useCustomersInvoice(Subscription $sub, array $period): ?Invoice
    {
        $open = Order::find($sub->order_id)?->latestUnpaidInvoice();
        if (! $open instanceof Invoice || ! $open->is_renewed || $open->subscription_id !== null || isset($open->metadata['type'])) {
            return null;
        }
        // Skipped, not waited for: a payment holds the invoice and then needs this subscription (deadlock).
        $number = $open->number;
        $open = Invoice::whereKey($open->id)->where('status', '!=', 'success')->lock('for update skip locked')->first();
        if (! $open instanceof Invoice) {
            throw new NotRenewable("Renewal invoice {$number} is being paid right now."); // the next run sees the new period
        }

        $attempts = PaymentAttempt::where('payable_type', Invoice::class)->where('payable_id', $open->id);
        if ((int) InvoiceItem::where('invoice_id', $open->id)->value('plan_id') !== (int) $sub->plan_id) {
            $paying = (clone $attempts)->where(fn ($q) => $q->where('status', PaymentAttempt::COLLECTING)
                ->orWhere(fn ($q) => $q->where('status', PaymentAttempt::STARTED)->where('created_at', '>=', now()->subHour())))->exists();
            if ($paying || $open->paidTotal() > 0) {
                throw new NotRenewable("Renewal invoice {$open->number} for another plan is being paid.");
            }
            $open->update(['status' => 'void']);

            return null;
        }

        $changes = [
            'subscription_id' => $sub->id,
            'billing_reason' => 'renewal',
            'period_start' => $period['start']->toDateString(),
            'period_end' => $period['end']->toDateString(),
            'due_date' => $period['start']->toDateString(),
        ];
        // Charged automatically it carries the gateway fee, like any other. Not once a payment was
        // opened: that one is for the old total and would come up short.
        $gateway = $this->gatewayOf($sub);
        $fee = ProcessingFee::percent($gateway);
        if ($fee > 0 && blank($open->processing_fee) && $open->paidTotal() <= 0 && ! $attempts->exists()) {
            $changes += ['grand_total' => ProcessingFee::addTo((float) $open->grand_total, $gateway), 'processing_fee' => ProcessingFee::label($fee)];
        }
        $open->update($changes);
        $this->recordIssued($sub, $open, $period, Money::toMinor((float) $open->grand_total, (string) $open->currency), (string) $open->currency);

        return $open;
    }

    /** @param array{start: \Carbon\CarbonImmutable, end: \Carbon\CarbonImmutable} $period */
    private function recordIssued(Subscription $sub, Invoice $invoice, array $period, int $totalMinor, string $currency): void
    {
        $this->events->record(BillingEventType::InvoiceIssued, $invoice, [
            // A subscription still renewed by its old gateway subscription gets no "pay this invoice" email.
            'subscription_id' => $sub->id, 'auto' => $sub->chargesAutomatically() || $sub->legacy_gateway_subscription_id !== null, 'total_minor' => $totalMinor, 'currency' => $currency,
            'due_date' => $period['start']->toDateString(), 'period_start' => $period['start']->toDateString(), 'period_end' => $period['end']->toDateString(),
        ]);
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

        $this->recordIssued($sub, $invoice, $period, $price->totalMinor, $price->currency);

        return $invoice;
    }

    /** Credit that covers the whole renewal pays it now (and renews through the payment handler). */
    private function payWithCredit(Invoice $invoice): void
    {
        $payments = resolve(InvoicePaymentService::class);
        $owed = $invoice->outstanding();
        if ($owed > 0 && Invoice::whereKey($invoice->id)->withoutChargeInFlight()->exists() && $payments->creditApplied($invoice) >= $owed) {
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
