<?php

declare(strict_types=1);

namespace App\Billing\Payments;

use App\Billing\Collections\RetryPolicy;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Subscriptions\BillingStatus;
use App\Billing\Subscriptions\PeriodAdvancer;
use App\Model\Order\CreditTransaction;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
                $this->withoutInvoice($attempt, $result);

                return;
            }
            $before = $attempt->outcome;
            $new = $result->outcome->value;

            if ($before === ChargeOutcome::Succeeded->value && $result->outcome === ChargeOutcome::Declined) {
                $this->reverseIfStillDeclined($attempt, $invoice, $result);

                return;
            }
            if ($before === PaymentAttempt::EXPIRED && $result->outcome === ChargeOutcome::Declined) {
                return; // an approval that ran out (or that we cancelled so the customer could pay): the retry is planned already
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
                ChargeOutcome::Pending => $attempt->fill(['status' => PaymentAttempt::COLLECTING]),
                ChargeOutcome::Unknown => $this->unknown($attempt, $result),
            };
            $attempt->save();
        });
    }

    /** Webhooks arrive late and out of order: only the gateway's current answer may undo a payment. */
    private function reverseIfStillDeclined(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result): void
    {
        $gateway = $this->gateways->manager()->gateway($attempt->gateway);
        $now = $gateway instanceof RecurringPaymentGateway ? $gateway->fetchCharge((string) $attempt->idempotency_key, $attempt->gateway_reference) : null;
        if ($now?->outcome === ChargeOutcome::Declined) {
            $this->reverse($attempt, $invoice, $result);
        }
    }

    /** The invoice was deleted while its charge was on the way: money that still arrives becomes credit, and an admin is told. */
    private function withoutInvoice(PaymentAttempt $attempt, ChargeResult $result): void
    {
        if ($attempt->outcome === ChargeOutcome::Succeeded->value) {
            return;
        }
        $attempt->fill(['outcome' => $result->outcome->value, 'gateway_reference' => $attempt->gateway_reference ?? $result->gatewayRef]);
        if ($result->outcome === ChargeOutcome::Succeeded) {
            $attempt->fill(['status' => PaymentAttempt::SUCCEEDED, 'resolved_at' => now(), 'gateway_charge_id' => $result->gatewayRef]);
            $this->creditCharge($attempt, null, $result, 'charged_after_invoice_deleted');
        } elseif ($result->outcome === ChargeOutcome::Declined || $result->outcome === ChargeOutcome::TechnicalError) {
            $attempt->fill(['status' => PaymentAttempt::FAILED, 'resolved_at' => now(), 'next_retry_at' => null]);
        }
        $attempt->save();
    }

    /** No answer: the reason is kept, or a bug of ours would look just like a slow gateway. */
    private function unknown(PaymentAttempt $attempt, ChargeResult $result): void
    {
        $attempt->fill(['status' => PaymentAttempt::COLLECTING]);
        if ($result->reason !== null && $result->reason !== '') {
            $attempt->fill(['status_reason' => mb_substr($result->reason, 0, 255)]);
            Log::error('A renewal charge got no clear answer', ['attempt' => $attempt->id, 'gateway' => $attempt->gateway, 'error' => $result->reason]);
        }
    }

    private function succeeded(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result): void
    {
        $attempt->fill(['status' => PaymentAttempt::SUCCEEDED, 'resolved_at' => now(), 'next_retry_at' => null, 'gateway_charge_id' => $result->gatewayRef]);
        if (in_array(strtolower((string) $invoice->getRawOriginal('status')), ['success', 'void'], true) || $invoice->outstanding() <= 0) {
            $this->creditCharge($attempt, $invoice, $result, 'charged_after_settled');

            return;
        }
        $sub = $invoice->subscription_id !== null ? Subscription::find($invoice->subscription_id) : null;
        if ($invoice->billing_reason === 'renewal' && $this->orderIsClosed($sub)) {
            // The order or cloud site was deleted while the charge was on the way: there is nothing left to renew.
            $this->creditCharge($attempt, $invoice, $result, 'charged_after_order_closed');
            $invoice->update(['status' => 'void']);

            return;
        }
        $owedMinor = Money::toMinor($invoice->outstanding(), (string) $invoice->currency);
        $already = $result->gatewayRef !== null && Payment::where('gateway_reference', $result->gatewayRef)->exists();
        if (! $already) {
            $payment = $this->payments->recordPayment($invoice, ucfirst($attempt->gateway), $result->gatewayRef ?? $attempt->idempotency_key);
            $payment instanceof Payment && $this->creditExcess($attempt, $invoice, $result, $payment, $owedMinor);
        }
        if ($result->amountMinor !== null && ($result->amountMinor !== $attempt->amount_minor || strtoupper((string) $result->currency) !== $attempt->currency)) {
            $this->events->record(BillingEventType::NeedsAttention, $invoice, ['reason' => 'amount_mismatch', 'attempt_id' => $attempt->id,
                'expected_minor' => $attempt->amount_minor, 'charged_minor' => $result->amountMinor, 'charged_currency' => $result->currency]);
        }
        if ($sub instanceof Subscription && $invoice->billing_reason === 'renewal') {
            $this->periods->advance($sub, $invoice->fresh() ?? $invoice);
            resolve(\App\Billing\Collections\DunningEvaluator::class)->evaluate($sub, \Carbon\CarbonImmutable::today()); // an older unpaid renewal may remain
        }
        $this->events->record(BillingEventType::PaymentSucceeded, $invoice, ['attempt_id' => $attempt->id, 'amount_minor' => $attempt->amount_minor,
            'currency' => $attempt->currency, 'subscription_id' => $invoice->subscription_id]);
    }

    /** Closed for good (order deleted or replaced, cloud site deleted, cancelled), so a payment must not bring it back. */
    private function orderIsClosed(?Subscription $sub): bool
    {
        return ! $sub instanceof Subscription || $sub->billing_status === BillingStatus::Cancelled || (int) $sub->is_deleted === 1
            || (Order::find($sub->order_id)?->getRawOriginal('order_status') ?? 'Terminated') === 'Terminated';
    }

    /** Part of the invoice was paid another way while this charge was on the way: what is left over is the customer's credit. */
    private function creditExcess(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result, Payment $payment, int $owedMinor): void
    {
        $currency = strtoupper((string) $invoice->currency);
        $charged = $result->amountMinor ?? $attempt->amount_minor;
        if ($charged <= $owedMinor || strtoupper((string) ($result->currency ?? $attempt->currency)) !== $currency) {
            return;
        }
        $excess = Money::fromMinor($charged - $owedMinor, $currency);
        $payment->update(['amount' => Money::fromMinor($charged, $currency)]);
        resolve(CreditBalanceService::class)->grant((int) $invoice->user_id, $currency, $excess, 'overpayment', $payment->id, $invoice->id,
            'Renewal charge was more than what was left on invoice '.$invoice->number);
        $this->events->record(BillingEventType::NeedsAttention, $invoice, ['reason' => 'charged_more_than_owed', 'attempt_id' => $attempt->id,
            'charged_minor' => $charged, 'credited_minor' => $charged - $owedMinor, 'currency' => $currency, 'subscription_id' => $invoice->subscription_id]);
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
        // Our setup is wrong (a bad key, a refused request), so every renewal fails the same way: told once a day per gateway.
        if (in_array($result->declineCode, [ChargeResult::GATEWAY_SETUP, ChargeResult::BAD_REQUEST], true)
            && Cache::add("billing:gateway-alert:{$attempt->gateway}:{$result->declineCode}", true, now()->addDay())) {
            $this->events->record(BillingEventType::NeedsAttention, $invoice, ['reason' => $result->declineCode, 'gateway' => $attempt->gateway,
                'error' => mb_substr((string) $result->reason, 0, 200)]);
        }
    }

    /**
     * The money arrived with nothing to pay (the invoice was settled another way, voided or deleted, or its
     * order is closed): it is kept as the customer's credit, never lost, and an admin is told so they can refund it.
     */
    private function creditCharge(PaymentAttempt $attempt, ?Invoice $invoice, ChargeResult $result, string $reason): void
    {
        $currency = (string) ($result->currency ?? $attempt->currency);
        $amount = Money::fromMinor($result->amountMinor ?? $attempt->amount_minor, $currency);
        if (Payment::where('gateway_reference', $result->gatewayRef ?? $attempt->idempotency_key)->exists()) {
            return;
        }
        $userId = (int) ($invoice->user_id ?? $attempt->user_id);
        $payment = Payment::create(['invoice_id' => 0, 'parent_id' => 0, 'user_id' => $userId, 'amount' => $amount, 'payment_method' => ucfirst($attempt->gateway),
            'payment_status' => 'success', 'currency' => $currency, 'gateway_reference' => $result->gatewayRef ?? $attempt->idempotency_key, 'created_at' => now()]);
        resolve(CreditBalanceService::class)->grant($userId, $currency, $amount, 'overpayment', $payment->id, $invoice?->id,
            $invoice instanceof Invoice ? 'Renewal charge arrived after invoice '.$invoice->number.' was closed' : 'Renewal charge arrived after its invoice was deleted');
        $this->events->record(BillingEventType::NeedsAttention, $invoice ?? $attempt, ['reason' => $reason, 'attempt_id' => $attempt->id,
            'charged_minor' => $result->amountMinor ?? $attempt->amount_minor, 'currency' => $currency, 'subscription_id' => $invoice?->subscription_id]);
    }

    /** The money came back (bank reversal, failed debit after "captured"): the invoice is owed again. */
    private function reverse(PaymentAttempt $attempt, Invoice $invoice, ChargeResult $result): void
    {
        $reference = $attempt->gateway_charge_id ?? $result->gatewayRef;
        $payment = $reference !== null ? Payment::where('gateway_reference', $reference)->where('payment_status', 'success')->first() : null;
        if ($payment instanceof Payment) {
            $payment->update(['payment_status' => 'reversed']);
            $this->takeBackCredit($payment, $invoice);
        }
        // A cancelled invoice stays cancelled: this charge had only become credit.
        strtolower((string) $invoice->getRawOriginal('status')) === 'void' || $invoice->refreshStatus();
        $attempt->update(['outcome' => ChargeOutcome::Declined->value, 'status' => PaymentAttempt::FAILED, 'decline_code' => $result->declineCode]);
        $this->events->record(BillingEventType::PaymentFailed, $invoice, ['attempt_id' => $attempt->id, 'reason' => 'reversed',
            'decline_code' => $result->declineCode, 'amount_minor' => Money::toMinor($invoice->outstanding(), (string) $invoice->currency),
            'subscription_id' => $invoice->subscription_id]);
    }

    /** Credit this payment had given goes too. What the customer already spent can't be taken back: an admin decides. */
    private function takeBackCredit(Payment $payment, Invoice $invoice): void
    {
        foreach (CreditTransaction::where('payment_id', $payment->id)->where('type', 'overpayment')->where('amount', '>', 0)->get() as $granted) {
            $credits = resolve(CreditBalanceService::class);
            $amount = (float) $granted->amount;
            $taken = min($amount, $credits->balance((int) $granted->user_id, $granted->currency));
            $credits->apply((int) $granted->user_id, $granted->currency, $taken, $invoice->id, 'The payment behind this credit was reversed');
            if ($taken < $amount) {
                $this->events->record(BillingEventType::NeedsAttention, $invoice, ['reason' => 'reversed_credit_already_spent',
                    'amount' => round($amount - $taken, 2), 'currency' => $granted->currency]);
            }
        }
    }
}
