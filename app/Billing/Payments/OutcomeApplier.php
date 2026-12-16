<?php

declare(strict_types=1);

namespace App\Billing\Payments;

use App\Billing\Collections\RetryPolicy;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Subscriptions\PeriodAdvancer;
use App\Model\Order\Invoice;
use App\Model\Order\Payment;
use App\Model\Payment\PaymentAttempt;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Contracts\RecurringPaymentGateway;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Support\Money;
use App\Services\Payment\CreditBalanceService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PostPaymentService;
use Illuminate\Support\Facades\DB;

/**
 * Applies a gateway's answer to a billing charge, whether it came straight back, by webhook, or
 * from the reconciler, and in any order or number: answers only move an attempt forward (an
 * older or repeated answer is ignored), except a reversal of a success, which re-opens the invoice.
 */
class OutcomeApplier
{
    /** Waiting answers (0) < a decline (1) < a success (2). */
    private const array RANK = ['pending' => 0, 'requires_action' => 0, 'technical_error' => 0, 'unknown' => 0, 'expired' => 0, 'declined' => 1, 'succeeded' => 2];

    public function __construct(
        private readonly PostPaymentService $payments,
        private readonly PeriodAdvancer $periods,
        private readonly RetryPolicy $retries,
        private readonly PaymentMethodService $methods,
        private readonly PaymentService $gateways,
        private readonly Recorder $events,
    ) {
    }

    public function applyByKey(string $idempotencyKey, ChargeResult $result): void
    {
        $attempt = PaymentAttempt::where('idempotency_key', $idempotencyKey)->first();
        if ($attempt instanceof PaymentAttempt) {
            $this->apply($attempt, $result);
        }
    }

    public function apply(PaymentAttempt $attempt, ChargeResult $result): void
    {
        DB::transaction(function () use ($attempt, $result): void {
            $invoice = Invoice::whereKey($attempt->payable_id)->lockForUpdate()->first();
            $attempt = PaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if (! $invoice instanceof Invoice) {
                return;
            }
            $before = $attempt->outcome;
            $new = $result->outcome->value;

            if ($before === ChargeOutcome::Succeeded->value && $result->outcome === ChargeOutcome::Declined) {
                // Webhooks arrive late and out of order: only the gateway's current answer may undo a payment.
                $gateway = $this->gateways->manager()->gateway($attempt->gateway);
                $now = $gateway instanceof RecurringPaymentGateway ? $gateway->fetchCharge((string) $attempt->idempotency_key, $attempt->gateway_reference) : null;
                if ($now?->outcome === ChargeOutcome::Declined) {
                    $this->reverse($attempt, $invoice, $result);
                }

                return;
            }
            if ($before !== null && self::RANK[$new] <= (self::RANK[$before] ?? 0) && (self::RANK[$before] ?? 0) > 0) {
                return; // already final (declined or succeeded): an older or repeated answer changes nothing
            }

            $attempt->fill([
                'outcome' => $new,
                'gateway_reference' => $attempt->gateway_reference ?? $result->gatewayRef,
                'decline_code' => $result->declineCode,
                'hard_decline' => $result->hardDecline,
            ]);

            match ($result->outcome) {
                ChargeOutcome::Succeeded => $this->succeeded($attempt, $invoice, $result),
                ChargeOutcome::Declined => $this->declined($attempt, $invoice, $result),
                ChargeOutcome::RequiresAction => $this->requiresAction($attempt, $invoice, $result),
                ChargeOutcome::TechnicalError => $this->technicalError($attempt, $invoice, $result),
                ChargeOutcome::Pending, ChargeOutcome::Unknown => $attempt->fill(['status' => PaymentAttempt::COLLECTING]),
            };
            $attempt->save();
        });
    }

    private function succeeded(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result): void
    {
        $attempt->fill(['status' => PaymentAttempt::SUCCEEDED, 'resolved_at' => now(), 'next_retry_at' => null, 'gateway_charge_id' => $result->gatewayRef]);
        if (in_array(strtolower((string) $invoice->getRawOriginal('status')), ['success', 'void'], true) || $invoice->outstanding() <= 0) {
            $this->overpaid($attempt, $invoice, $result);

            return;
        }
        $already = $result->gatewayRef !== null && Payment::where('gateway_reference', $result->gatewayRef)->exists();
        if (! $already) {
            $this->payments->recordPayment($invoice, ucfirst($attempt->gateway), $result->gatewayRef ?? $attempt->idempotency_key);
        }
        if ($result->amountMinor !== null && ($result->amountMinor !== $attempt->amount_minor || strtoupper((string) $result->currency) !== $attempt->currency)) {
            $this->events->record(BillingEventType::NeedsAttention, $invoice, ['reason' => 'amount_mismatch', 'attempt_id' => $attempt->id,
                'expected_minor' => $attempt->amount_minor, 'charged_minor' => $result->amountMinor, 'charged_currency' => $result->currency]);
        }
        $sub = $invoice->subscription_id !== null ? Subscription::find($invoice->subscription_id) : null;
        if ($sub instanceof Subscription && $invoice->billing_reason === 'renewal') {
            $this->periods->advance($sub, $invoice->fresh() ?? $invoice);
            resolve(\App\Billing\Collections\DunningEvaluator::class)->evaluate($sub, \Carbon\CarbonImmutable::today()); // an older unpaid renewal may remain
        }
        $this->events->record(BillingEventType::PaymentSucceeded, $invoice, ['attempt_id' => $attempt->id, 'amount_minor' => $attempt->amount_minor,
            'currency' => $attempt->currency, 'subscription_id' => $invoice->subscription_id]);
    }

    private function declined(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result): void
    {
        $attempt->fill(['status' => PaymentAttempt::FAILED, 'resolved_at' => now(), 'next_retry_at' => $this->retries->next($attempt, $result, $invoice)]);
        if ($result->hardDecline && ($method = PaymentMethod::find($attempt->payment_method_id)) instanceof PaymentMethod) {
            $this->methods->invalidate($method->gateway, $method->gateway_method_ref, (string) ($result->declineCode ?? 'declined'));
        }
        $this->events->record(BillingEventType::PaymentFailed, $invoice, ['attempt_id' => $attempt->id, 'reason' => $result->reason,
            'decline_code' => $result->declineCode, 'hard' => $result->hardDecline, 'trigger' => $attempt->trigger,
            'next_retry_at' => $attempt->next_retry_at?->toDateTimeString(), 'subscription_id' => $invoice->subscription_id]);
    }

    private function requiresAction(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result): void
    {
        $gateway = $this->gateways->manager()->gateway($attempt->gateway);
        $hours = $gateway instanceof RecurringPaymentGateway ? $gateway->recurringCapabilities()->actionExpiryHours : 24;
        $attempt->fill(['status' => PaymentAttempt::COLLECTING, 'action_url' => $result->actionUrl, 'action_expires_at' => now()->addHours($hours)]);
        $this->events->record(BillingEventType::PaymentActionRequired, $invoice, ['attempt_id' => $attempt->id, 'reason' => $result->reason,
            'action_url' => $result->actionUrl, 'expires_at' => $attempt->action_expires_at?->toDateTimeString(), 'subscription_id' => $invoice->subscription_id]);
    }

    private function technicalError(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result): void
    {
        $attempt->fill(['status' => PaymentAttempt::FAILED, 'resolved_at' => now(), 'status_reason' => $result->reason ? mb_substr($result->reason, 0, 255) : null,
            'next_retry_at' => $this->retries->next($attempt, $result, $invoice)]);
    }

    /**
     * The money arrived for an invoice already paid another way (pay link, admin) or voided: it is kept
     * as the customer's credit, never lost, and an admin is told so they can refund it if wanted.
     */
    private function overpaid(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result): void
    {
        $currency = (string) ($result->currency ?? $attempt->currency);
        $amount = Money::fromMinor($result->amountMinor ?? $attempt->amount_minor, $currency);
        if (Payment::where('gateway_reference', $result->gatewayRef ?? $attempt->idempotency_key)->exists()) {
            return;
        }
        $payment = Payment::create(['invoice_id' => 0, 'parent_id' => 0, 'user_id' => $invoice->user_id, 'amount' => $amount, 'payment_method' => ucfirst($attempt->gateway),
            'payment_status' => 'success', 'currency' => $currency, 'gateway_reference' => $result->gatewayRef ?? $attempt->idempotency_key, 'created_at' => now()]);
        resolve(CreditBalanceService::class)->grant((int) $invoice->user_id, $currency, $amount, 'overpayment', $payment->id, $invoice->id,
            'Renewal charge arrived after invoice '.$invoice->number.' was already settled');
        $this->events->record(BillingEventType::NeedsAttention, $invoice, ['reason' => 'charged_after_settled', 'attempt_id' => $attempt->id,
            'charged_minor' => $result->amountMinor ?? $attempt->amount_minor, 'currency' => $currency, 'subscription_id' => $invoice->subscription_id]);
    }

    /** The money came back (bank reversal, failed debit after "captured"): the invoice is owed again. */
    private function reverse(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result): void
    {
        $reference = $attempt->gateway_charge_id ?? $result->gatewayRef;
        if ($reference !== null) {
            Payment::where('gateway_reference', $reference)->where('payment_status', 'success')->update(['payment_status' => 'reversed']);
        }
        $invoice->refreshStatus();
        $attempt->update(['outcome' => ChargeOutcome::Declined->value, 'status' => PaymentAttempt::FAILED, 'decline_code' => $result->declineCode]);
        $this->events->record(BillingEventType::PaymentFailed, $invoice, ['attempt_id' => $attempt->id, 'reason' => 'reversed',
            'decline_code' => $result->declineCode, 'amount_minor' => Money::toMinor($invoice->outstanding(), (string) $invoice->currency),
            'subscription_id' => $invoice->subscription_id]);
    }
}
