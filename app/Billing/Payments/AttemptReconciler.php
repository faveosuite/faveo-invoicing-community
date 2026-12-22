<?php

declare(strict_types=1);

namespace App\Billing\Payments;

use App\Billing\Collections\RetryPolicy;
use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Contracts\RecurringPaymentGateway;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Services\Payment\PaymentService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Settles billing charges that have no final answer. An unknown charge (timeout) is looked up at
 * the gateway after 5 minutes, then hourly, then daily for a week before an admin is asked to
 * check it; a pending one (bank debits) once its expected time has passed; an approval link that
 * ran out stops blocking the invoice so the next scheduled try can run.
 */
class AttemptReconciler
{
    /** Days until an admin is told: a charge with no answer blocks the customer from paying, a pending one is just slow. */
    private const int UNKNOWN_DAYS = 1;

    private const int PENDING_DAYS = 7;

    /** A request sent this long ago can't still be on its way: if the gateway has no such charge, it never took place. */
    private const int NOT_FOUND_HOURS = 3;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly OutcomeApplier $outcomes,
        private readonly RetryPolicy $retries,
        private readonly Recorder $events,
    ) {
    }

    /** Returns how many attempts were looked up or expired. */
    public function run(): int
    {
        $done = 0;
        $open = PaymentAttempt::whereNotNull('trigger')->where('status', PaymentAttempt::COLLECTING)->oldest('id')->limit(500)->get();
        foreach ($open as $attempt) {
            try {
                if ($this->expireAction($attempt) || $this->lookUp($attempt)) {
                    $done++;
                }
            } catch (Throwable $e) {
                Log::warning('Billing reconcile failed', ['attempt' => $attempt->id, 'error' => $e->getMessage()]);
            }
        }

        return $done;
    }

    private function expireAction(PaymentAttempt $attempt): bool
    {
        if ($attempt->outcome !== ChargeOutcome::RequiresAction->value || $attempt->action_expires_at === null || $attempt->action_expires_at->isFuture()) {
            return false;
        }
        $invoice = Invoice::find($attempt->payable_id);
        $attempt->update([
            'outcome' => PaymentAttempt::EXPIRED,
            'status' => PaymentAttempt::FAILED,
            'resolved_at' => now(),
            'next_retry_at' => $invoice instanceof Invoice ? $this->retries->next($attempt, new ChargeResult(ChargeOutcome::Declined, null), $invoice) : null,
        ]);

        return true;
    }

    private function lookUp(PaymentAttempt $attempt): bool
    {
        if (! in_array($attempt->outcome, [null, ChargeOutcome::Unknown->value, ChargeOutcome::Pending->value], true) || ! $this->due($attempt)) {
            return false;
        }
        $gateway = $this->payments->manager()->gateway($attempt->gateway);
        if (! $gateway instanceof RecurringPaymentGateway) {
            return false;
        }
        $result = $gateway->fetchCharge((string) $attempt->idempotency_key, $attempt->gateway_reference);
        if ($result->outcome === ChargeOutcome::Unknown && $result->declineCode === ChargeResult::NOT_FOUND && $attempt->outcome !== ChargeOutcome::Pending->value
            && $attempt->created_at?->lte(now()->subHours(self::NOT_FOUND_HOURS)) && $attempt->created_at->gt(now()->subDays(2))) { // gateways are searched a few days back
            $this->outcomes->apply($attempt, new ChargeResult(ChargeOutcome::TechnicalError, $result->gatewayRef, reason: 'The gateway has no such charge'));

            return true;
        }
        if ($result->outcome === ChargeOutcome::Unknown || $result->outcome === ChargeOutcome::Pending) {
            $attempt->touch(); // checked now; the next look follows the schedule
            $this->alertWhenStuck($attempt);

            return true;
        }
        $this->outcomes->apply($attempt, $result);

        return true;
    }

    /** 5 minutes after the charge, then every hour for its first day, then daily. Pending charges wait out the gateway's lead time first. */
    private function due(PaymentAttempt $attempt): bool
    {
        $age = $attempt->created_at?->diffInMinutes(now(), true) ?? 0;
        $sinceCheck = $attempt->updated_at?->diffInMinutes(now(), true) ?? $age;
        if ($attempt->outcome === ChargeOutcome::Pending->value) {
            $gateway = $this->payments->manager()->gateway($attempt->gateway);
            $lead = $gateway instanceof RecurringPaymentGateway ? $gateway->recurringCapabilities()->chargeLeadHours : 0;
            if ($age < ($lead + 24) * 60) {
                return false;
            }
        }
        $interval = match (true) {
            $age < 60 => 5,
            $age < 24 * 60 => 60,
            default => 24 * 60,
        };

        return $age >= 5 && ($sinceCheck >= $interval || $attempt->updated_at?->equalTo($attempt->created_at));
    }

    private function alertWhenStuck(PaymentAttempt $attempt): void
    {
        $days = $attempt->outcome === ChargeOutcome::Pending->value ? self::PENDING_DAYS : self::UNKNOWN_DAYS;
        $invoice = Invoice::find($attempt->payable_id);
        if (($attempt->created_at?->diffInDays(now(), true) ?? 0) < $days || ! $invoice instanceof Invoice
            || BillingEvent::where('type', BillingEventType::PaymentUnknownUnresolved)->where('subject_type', $invoice->getMorphClass())
                ->where('subject_id', $invoice->id)->where('payload->attempt_id', $attempt->id)->exists()) {
            return;
        }
        $this->events->record(BillingEventType::PaymentUnknownUnresolved, $invoice, ['attempt_id' => $attempt->id,
            'gateway' => $attempt->gateway, 'gateway_reference' => $attempt->gateway_reference, 'key' => $attempt->idempotency_key,
            'what_to_do' => "look for this key at the gateway; if nothing was charged, run: php artisan billing:not-charged {$attempt->id}"]);
    }
}
