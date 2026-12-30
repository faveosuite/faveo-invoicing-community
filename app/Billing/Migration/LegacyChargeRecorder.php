<?php

declare(strict_types=1);

namespace App\Billing\Migration;

use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Invoicing\RenewalInvoiceGenerator;
use App\Billing\Subscriptions\PeriodAdvancer;
use App\Model\Order\Invoice;
use App\Model\Order\Payment;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\LegacySubscriptionCharge;
use App\Plugins\Payment\Support\Money;
use App\Services\Notifier;
use App\Services\Payment\PostPaymentService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A gateway subscription from before the billing engine charged the customer (it keeps renewing
 * until the customer sets up a new payment method, or until an admin cancels one that would not
 * cancel). The money pays the subscription's renewal invoice and renews it, once per charge.
 */
class LegacyChargeRecorder
{
    public function __construct(
        private readonly RenewalInvoiceGenerator $invoices,
        private readonly PostPaymentService $payments,
        private readonly PeriodAdvancer $periods,
        private readonly Recorder $events,
    ) {
    }

    public function record(string $gateway, LegacySubscriptionCharge $charge): bool
    {
        $gateway = strtolower($gateway);
        $sub = Subscription::where('legacy_gateway_subscription_id', $gateway.':'.$charge->subscriptionId)->first();
        if (! $sub instanceof Subscription) {
            Log::warning('A charge from an unknown old gateway subscription', ['gateway' => $gateway, 'subscription' => $charge->subscriptionId, 'charge' => $charge->chargeRef]);
            // Its order was deleted here while the gateway kept charging: only an admin can stop it and refund.
            if (Cache::add("billing:unknown-legacy:{$gateway}:{$charge->subscriptionId}", true, now()->addDay())) {
                $amount = currencyFormat(Money::fromMinor($charge->amountMinor, $charge->currency), $charge->currency);
                Notifier::send('admin_payment_alert', null, ['heading' => 'An old gateway subscription is still charging a customer',
                    'message' => '<p>'.e("{$gateway} subscription {$charge->subscriptionId} charged {$amount} ({$charge->chargeRef}), but no order here belongs to it. Cancel it at the gateway and refund the charge if the customer no longer has the product.").'</p>'],
                    ['category' => 'payment-failed']);
            }

            return false;
        }
        if (Payment::where('gateway_reference', $charge->chargeRef)->exists()) {
            return true;
        }

        $invoice = Invoice::where('subscription_id', $sub->id)->where('billing_reason', 'renewal')->whereIn('status', ['pending', 'partially paid'])->oldest('due_date')->first()
            ?? $this->invoices->createFor($sub);

        DB::transaction(function () use ($sub, $invoice, $charge, $gateway): void {
            $expected = Money::toMinor($invoice->outstanding(), (string) $invoice->currency);
            $this->payments->recordPayment($invoice, ucfirst($gateway), $charge->chargeRef);
            $this->periods->advance($sub, $invoice->fresh() ?? $invoice);
            if ($expected !== $charge->amountMinor || strtoupper((string) $invoice->currency) !== $charge->currency) {
                $this->events->record(BillingEventType::NeedsAttention, $invoice, ['reason' => 'legacy_charge_amount', 'expected_minor' => $expected,
                    'charged_minor' => $charge->amountMinor, 'currency' => $charge->currency, 'subscription_id' => $sub->id]);
            }
            $this->events->record(BillingEventType::PaymentSucceeded, $invoice, ['amount_minor' => $charge->amountMinor, 'currency' => $charge->currency,
                'subscription_id' => $sub->id, 'legacy' => true]);
        });

        return true;
    }
}
