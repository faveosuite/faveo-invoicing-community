<?php

declare(strict_types=1);

namespace App\Billing\Collections;

use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use App\User;
use Carbon\CarbonImmutable;

/**
 * When billing tries a failed charge again. A declined card is retried on the admin's day list
 * (counted from the due date); a request that never reached the gateway within minutes; anything
 * that might have charged (unknown), is waiting (pending), or needs the customer is never retried.
 * A customer's own failed "Pay now" does not start retries. A card is not asked more often than the
 * attempt limit (card networks frown on more), and nothing is retried past the day service is suspended.
 */
class RetryPolicy
{
    public function __construct(private readonly BillingSettings $settings)
    {
    }

    public function next(PaymentAttempt $attempt, ChargeResult $result, Invoice $invoice): ?CarbonImmutable
    {
        $attempts = $this->engineAttempts($invoice);
        // The limit is about asking the card again; a request the gateway never took doesn't count.
        $asked = $attempts->where('outcome', '!=', ChargeOutcome::TechnicalError->value)->reject(fn (PaymentAttempt $a): bool => $a->is($attempt) && $result->outcome === ChargeOutcome::TechnicalError);
        if ($asked->count() >= $this->settings->maxAttempts()) {
            return null;
        }
        $chain = $attempts->contains(fn (PaymentAttempt $a): bool => in_array($a->trigger, ['auto', 'retry'], true));
        if ($attempt->trigger === 'customer' && ! $chain) {
            return null;
        }
        $now = CarbonImmutable::now();
        $due = CarbonImmutable::parse($invoice->due_date ?? $invoice->created_at ?? $now)->setTimeFrom($now);

        $next = match (true) {
            $result->outcome === ChargeOutcome::TechnicalError => $now->addMinutes(min(720, 5 * 2 ** min(8, max(0, $attempts->where('outcome', ChargeOutcome::TechnicalError->value)->count() - 1)))),
            $result->outcome === ChargeOutcome::Declined && ! $result->hardDecline => $this->nextRetryDay($due, $now),
            default => null,
        };

        return $next !== null && $next->lt($due->addDays($this->settings->graceDays())) ? $next : null;
    }

    /**
     * A customer saved a new card: their unpaid automatic renewal charges are tried again now.
     */
    public function retryNowFor(User $user): void
    {
        $invoiceIds = Invoice::where('user_id', $user->id)->where('billing_reason', 'renewal')->whereIn('status', ['pending', 'partially paid'])->pluck('id');
        foreach ($invoiceIds as $id) {
            $latest = PaymentAttempt::where('payable_type', Invoice::class)->where('payable_id', $id)->whereNotNull('trigger')->latest('id')->first();
            if ($latest instanceof PaymentAttempt && $latest->status === PaymentAttempt::FAILED) {
                $latest->update(['next_retry_at' => now()]);
            }
        }
    }

    private function nextRetryDay(CarbonImmutable $due, CarbonImmutable $now): ?CarbonImmutable
    {
        foreach ($this->settings->retryDays() as $day) {
            $at = $due->addDays($day);
            if ($at->gt($now)) {
                return $at;
            }
        }

        return null;
    }

    /** @return \Illuminate\Support\Collection<int, PaymentAttempt> */
    private function engineAttempts(Invoice $invoice): \Illuminate\Support\Collection
    {
        return PaymentAttempt::where('payable_type', Invoice::class)->where('payable_id', $invoice->id)->whereNotNull('trigger')->get()->toBase();
    }
}
