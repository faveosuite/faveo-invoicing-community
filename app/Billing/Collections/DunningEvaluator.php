<?php

declare(strict_types=1);

namespace App\Billing\Collections;

use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Subscriptions\BillingStatus;
use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Model\Product\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Where an unpaid subscription stands, worked out fresh from today's data every time (nothing is
 * pre-scheduled, so a late or missed run lands on the right state and a payment, credit or void
 * clears it at once): days since the oldest unpaid renewal invoice was due decide past due, then
 * suspended (at the grace setting), then expired (at the cancel setting) — which voids the unpaid
 * renewal so it is never charged for service that was not given.
 */
class DunningEvaluator
{
    public function __construct(private readonly BillingSettings $settings, private readonly Recorder $events)
    {
    }

    public function evaluate(Subscription $sub, CarbonImmutable $today): BillingStatus
    {
        return DB::transaction(function () use ($sub, $today): BillingStatus {
            $sub = Subscription::whereKey($sub->id)->lockForUpdate()->firstOrFail();
            $from = $sub->billing_status;
            if (in_array($from, [BillingStatus::Cancelled, BillingStatus::Expired], true)) {
                return $from;
            }

            $oldest = $this->unpaidRenewals($sub)->orderBy('due_date')->first();
            $late = $oldest?->due_date !== null ? (int) $oldest->due_date->diffInDays($today->startOfDay(), false) : 0;
            $to = match (true) {
                $late <= 0 => BillingStatus::Active,
                $late >= $this->settings->cancelDays() && ! $sub->dunning_exempt => BillingStatus::Expired,
                $late >= $this->settings->graceDays() && ! $sub->dunning_exempt => BillingStatus::Suspended,
                default => BillingStatus::PastDue,
            };
            if ($to === $from) {
                return $to;
            }

            if ($to === BillingStatus::Expired) {
                $this->endForNonPayment($sub);
            }
            $sub->update(['billing_status' => $to]);

            $event = match (true) {
                $to === BillingStatus::PastDue => BillingEventType::SubscriptionPastDue,
                $to === BillingStatus::Suspended => BillingEventType::SubscriptionSuspended,
                $to === BillingStatus::Expired => BillingEventType::SubscriptionCancelled,
                $from === BillingStatus::Suspended => BillingEventType::SubscriptionResumed,
                default => null,
            };
            if ($event !== null) {
                $this->events->record($event, $sub, ['reason' => $to === BillingStatus::Expired ? 'non_payment' : null, 'days_late' => $late,
                    'invoice_id' => $oldest?->id, 'suspend_on' => $oldest?->due_date?->addDays($this->settings->graceDays())->toDateString()]);
            }

            return $to;
        });
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Invoice> */
    private function unpaidRenewals(Subscription $sub): \Illuminate\Database\Eloquent\Builder
    {
        return Invoice::where('subscription_id', $sub->id)->where('billing_reason', 'renewal')->whereIn('status', ['pending', 'partially paid']);
    }

    private function endForNonPayment(Subscription $sub): void
    {
        $ids = $this->unpaidRenewals($sub)->withoutChargeInFlight()->pluck('id');
        Invoice::whereIn('id', $ids)->update(['status' => 'void']);
        PaymentAttempt::where('payable_type', Invoice::class)->whereIn('payable_id', $ids)->update(['next_retry_at' => null]);
        $sub->update(['collection' => 'manual']);
    }
}
