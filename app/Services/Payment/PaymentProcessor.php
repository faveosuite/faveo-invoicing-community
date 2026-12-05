<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Http\Controllers\Common\PhpMailController;
use App\Model\Common\Setting;
use App\Model\Common\Template;
use App\Model\Common\TemplateType;
use App\Model\Order\Invoice;
use App\Model\Order\Payment;
use App\Model\Payment\OpenPaymentOrder;
use App\Model\Payment\PaymentAttempt;
use App\Model\Payment\PaymentRefund;
use App\Plugins\Payment\Dto\PaymentEvent;
use App\Plugins\Payment\Support\Money;
use App\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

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
        $order = ! $invoice && isset($event->metadata['order_id']) ? OpenPaymentOrder::find((int) $event->metadata['order_id']) : null;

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
            $this->openPayments->markPaid($order, $event->chargeId ?? $event->gatewayReference);
        }
    }

    private function failed(string $gateway, PaymentEvent $event, ?Invoice $invoice, ?OpenPaymentOrder $order): void
    {
        $attempt = $this->attempt($gateway, $event->gatewayReference);
        if ($attempt && $attempt->status === PaymentAttempt::STARTED) {
            $attempt->update(['status' => PaymentAttempt::FAILED, 'status_reason' => $event->reason]);
        }

        if ($invoice) {
            $this->invoices->notifyFailure($invoice, $event->reason ?? 'Payment failed');
            // ponytail: age heuristic for "customer already left the page"; use the payment method's async flag if it misfires
            if ($attempt && ($attempt->created_at ?? now())->lt(now()->subMinutes(15))) {
                $this->mailPayAgain($invoice, $event->reason ?? 'Payment failed');
            }
        } elseif ($order && ! $order->isPaid()) {
            $order->update(['payment_status' => 'failed']);
            $this->openPayments->notifyFailure($order);
        }
    }

    private function refunded(string $gateway, PaymentEvent $event, ?Invoice $invoice): void
    {
        $attempt = $this->attempt($gateway, $event->gatewayReference);

        try {
            PaymentRefund::create([
                'payment_id' => $event->chargeId ? Payment::where('gateway_reference', $event->chargeId)->value('id') : null,
                'payment_attempt_id' => $attempt?->id,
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
        $setting = Setting::find(1);
        if (! emailSendingStatus() || ! $setting instanceof Setting) {
            return;
        }

        $amount = currencyFormat(Money::fromMinor($event->amountMinor, $event->currency), $event->currency);
        $body = sprintf(
            '%s: %s via %s. Invoice: %s. Gateway reference: %s%s.',
            $subject, $amount, $this->name($gateway), $invoice !== null ? $invoice->number : 'n/a', $event->gatewayReference,
            $event->refundId ? " (refund {$event->refundId})" : ''
        );

        try {
            (new PhpMailController)->SendEmail((string) $setting->email, (string) $setting->company_email, $body, $subject, 'payment-failed');
        } catch (Throwable $e) {
            Log::error('Payment admin alert failed', ['subject' => $subject, 'error' => $e->getMessage()]);
        }
    }

    /** The customer left the payment page before the charge failed: tell them to pay again. */
    private function mailPayAgain(Invoice $invoice, string $reason): void
    {
        $setting = Setting::find(1);
        $user = $invoice->user;
        $template = TemplateType::getSelectedTemplate('payment_failed');
        if (! emailSendingStatus() || ! $setting instanceof Setting || ! $user instanceof User || ! $template instanceof Template) {
            return;
        }
        $contact = getContactData();

        try {
            (new PhpMailController)->SendEmail($setting->email, $user->email, $template->data, $template->name, 'payment_failed', [
                'name' => ucfirst((string) $user->first_name).' '.ucfirst((string) $user->last_name),
                'product' => 'Invoice '.$invoice->number,
                'total' => currencyFormat((float) $invoice->grand_total, (string) $invoice->currency),
                'number' => $invoice->number,
                'expiry' => '',
                'exception' => $reason,
                'url' => url('my-invoices'),
                'contact' => $contact['contact'],
                'logo' => $contact['logo'],
                'reply_email' => $setting->company_email,
            ], 'payment_failed');
        } catch (Throwable $e) {
            Log::error('Pay-again email failed', ['invoice' => $invoice->id, 'error' => $e->getMessage()]);
        }
    }
}
