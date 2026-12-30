<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Model\Order\Invoice;
use App\Model\Order\Payment;
use App\Model\Payment\OpenPaymentOrder;
use App\Model\Payment\PaymentAttempt;
use App\Model\Payment\PaymentRefund;
use App\Plugins\Payment\Dto\PaymentEvent;
use App\Plugins\Payment\Support\Money;
use App\Services\EmailLayout;
use App\Services\Notifier;
use App\Services\Webhooks\HelpdeskWebhooks;
use App\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/** Applies a normalized gateway payment event (webhook or reconciler) to invoices and open payments. */
class PaymentProcessor
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly InvoicePaymentService $invoices,
        private readonly OpenPaymentService $openPayments,
    ) {
    }

    /** @param  string  $source  'webhook' or 'reconciler' */
    public function handle(string $gateway, PaymentEvent $event, string $source): void
    {
        $gateway = strtolower($gateway);
        $invoice = isset($event->metadata['invoice_id']) ? Invoice::find((int) $event->metadata['invoice_id']) : null;
        // Found by the gateway session we opened for it, never by metadata: another payment can carry the same order_id.
        $attempt = $invoice ? null : $this->attempt($gateway, $event->gatewayReference);
        $order = $attempt?->payable_type === OpenPaymentOrder::class ? OpenPaymentOrder::find($attempt->payable_id) : null;

        match ($event->type) {
            PaymentEvent::SUCCEEDED => $this->succeeded($gateway, $event, $source, $invoice, $order),
            PaymentEvent::FAILED => $this->failed($gateway, $event, $invoice, $order),
            PaymentEvent::REFUNDED => $this->refunded($gateway, $event, $invoice),
            PaymentEvent::DISPUTED => $this->alertAdmin("Payment disputed ({$event->reason})", $gateway, $event, $invoice),
            default => null,
        };
    }

    private function succeeded(string $gateway, PaymentEvent $event, string $source, ?Invoice $invoice, ?OpenPaymentOrder $order): void
    {
        if ($invoice) {
            // The event only points at the payment; the gateway's own record is what gets applied.
            $result = $this->payments->fetchPayment($this->name($gateway), $event->gatewayReference);
            if ($result->paid) {
                $this->invoices->applyPayment($invoice, $this->name($gateway), $result, $source);
            }
        } elseif ($order) {
            $mismatch = $this->openPayments->mismatch($order, $event->amountMinor, $event->currency);
            if ($mismatch !== null) {
                $this->needsReview($gateway, $event, $mismatch, 'Open payment not settled: the amount or currency received does not match');

                return;
            }
            $this->openPayments->markPaid($order, $event->chargeId ?? $event->gatewayReference, $event->gatewayReference);
        } elseif (isset($event->metadata['invoice_id']) || $this->attempt($gateway, $event->gatewayReference)) {
            // Ours, but its invoice was deleted meanwhile: the money must not go unnoticed.
            $this->needsReview($gateway, $event, 'payable_missing', 'Payment received for a deleted invoice');
        } elseif (isset($event->metadata['order_id'])) {
            // Not a session we opened. No alert: a Stripe Checkout payment also sends its PaymentIntent, which lands here.
            Log::warning('Payment ignored: it matches no open payment session', ['gateway' => $gateway, 'reference' => $event->gatewayReference]);
        }
    }

    /** Money we can't apply. Webhook and reconciler both see it: the admin is told once. */
    private function needsReview(string $gateway, PaymentEvent $event, string $reason, string $subject): void
    {
        $attempt = $this->attempt($gateway, $event->gatewayReference);
        if ($attempt?->status === PaymentAttempt::NEEDS_REVIEW) {
            return;
        }
        $attempt?->update(['status' => PaymentAttempt::NEEDS_REVIEW, 'status_reason' => $reason, 'gateway_charge_id' => $event->chargeId]);
        $this->alertAdmin($subject, $gateway, $event, null);
    }

    private function failed(string $gateway, PaymentEvent $event, ?Invoice $invoice, ?OpenPaymentOrder $order): void
    {
        $attempt = $this->attempt($gateway, $event->gatewayReference);
        if ($attempt && $attempt->status === PaymentAttempt::STARTED) {
            $attempt->update(['status' => PaymentAttempt::FAILED, 'status_reason' => $event->reason]);
        }

        if ($invoice) {
            resolve(HelpdeskWebhooks::class)->paymentFailed($invoice, null, $gateway, (string) ($event->reason ?? 'Payment failed'));
            // A declined card is counted in the daily payments summary, not alerted one by one.
            // ponytail: age heuristic for "customer already left the page"; use the payment method's async flag if it misfires
            if ($attempt && ($attempt->created_at ?? now())->lt(now()->subMinutes(15)) && $invoice->outstanding() > 0
                && $invoice->user instanceof User) {
                // The customer left the payment page before the charge failed: tell them to pay again.
                Notifier::send('payment_failed', $invoice->user, [
                    'total' => currencyFormat($invoice->outstanding(), (string) $invoice->currency),
                    'number' => $invoice->number,
                    'exception' => e($event->reason ?? 'Payment failed'),
                    'url' => url('my-invoice/'.$invoice->id),
                ]);
            }
        } elseif ($order && ! $order->isPaid()) {
            $order->update(['payment_status' => 'failed']); // the payer saw the error on the payment page
        }
    }

    private function refunded(string $gateway, PaymentEvent $event, ?Invoice $invoice): void
    {
        $attempt = $this->attempt($gateway, $event->gatewayReference);
        $payment = $event->chargeId ? Payment::where('gateway_reference', $event->chargeId)->first() : null;
        // A refund made at the gateway carries no metadata of its own: the paid invoice comes from the original payment.
        $invoice ??= ($attempt?->payable_type === Invoice::class ? Invoice::find($attempt->payable_id) : null)
            ?? $payment?->invoices()->first()
            ?? ($payment?->invoice_id ? Invoice::find($payment->invoice_id) : null);

        try {
            PaymentRefund::create([
                'payment_id' => $payment?->id,
                'payment_attempt_id' => $attempt?->id,
                'invoice_id' => $invoice?->id,
                'gateway' => $gateway,
                'gateway_refund_id' => (string) $event->refundId,
                'amount_minor' => $event->amountMinor,
                'currency' => $event->currency,
                'reason' => $event->reason,
            ]);
        } catch (UniqueConstraintViolationException) {
            return; // already recorded
        }

        if ($attempt && PaymentRefund::where('payment_attempt_id', $attempt->id)->sum('amount_minor') >= $attempt->amount_minor) {
            $attempt->update(['status' => PaymentAttempt::REFUNDED]);
        }

        $this->alertAdmin('Payment refunded', $gateway, $event, $invoice);

        if ($invoice?->user instanceof User) {
            $total = currencyFormat(Money::fromMinor((int) $event->amountMinor, (string) $event->currency), (string) $event->currency);
            Notifier::send('refund_issued', $invoice->user, [
                'total' => $total,
                'details' => EmailLayout::details([
                    __('message.invoice') => $invoice->number,
                    __('message.email_refund_amount') => $total,
                    __('message.email_reference') => $event->refundId,
                    __('message.date') => getDateHtml(now()),
                ]),
                'url' => url('my-invoice/'.$invoice->id),
            ]);
        }
    }

    private function attempt(string $gateway, string $reference): ?PaymentAttempt
    {
        return $reference === '' ? null : PaymentAttempt::where('gateway', $gateway)->where('gateway_reference', $reference)->first();
    }

    private function name(string $gateway): string
    {
        return ucfirst($gateway);
    }

    private function alertAdmin(string $subject, string $gateway, PaymentEvent $event, ?Invoice $invoice): void
    {
        $amount = currencyFormat(Money::fromMinor($event->amountMinor, $event->currency), $event->currency);
        $body = sprintf(
            '%s: %s via %s. Invoice: %s. Gateway reference: %s%s.',
            $subject, $amount, $this->name($gateway), $invoice !== null ? $invoice->number : 'n/a', $event->gatewayReference,
            $event->refundId ? " (refund {$event->refundId})" : ''
        );

        Notifier::send('admin_payment_alert', null, ['heading' => $subject, 'message' => '<p>'.e($body).'</p>'], ['category' => 'payment-failed']);
    }
}
