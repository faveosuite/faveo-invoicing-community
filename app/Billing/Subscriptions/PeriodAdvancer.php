<?php

declare(strict_types=1);

namespace App\Billing\Subscriptions;

use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Model\Order\Invoice;
use App\Model\Product\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The one way a subscription's paid-through period moves: a paid renewal invoice. License and
 * cloud dates follow from the subscription.renewed event (SyncEntitlement), never from here.
 */
class PeriodAdvancer
{
    public function __construct(private readonly Recorder $events)
    {
    }

    public function advance(Subscription $sub, Invoice $paid): void
    {
        if ($paid->period_end === null || $paid->period_start === null) {
            return;
        }

        DB::transaction(function () use ($sub, $paid): void {
            $sub = Subscription::whereKey($sub->id)->lockForUpdate()->firstOrFail();
            // A paid invoice for an older period (paid late, after a newer one) never moves the period back.
            if ($sub->current_period_end !== null && ! $paid->period_end->gt($sub->current_period_end)) {
                return;
            }
            $wasOff = $this->wasSwitchedOff($sub);
            $sub->update([
                'current_period_start' => $paid->period_start->toDateString(),
                'current_period_end' => $paid->period_end->toDateString(),
                'billing_status' => BillingStatus::Active,
                'needs_attention_at' => null,
            ]);
            $this->events->record(BillingEventType::SubscriptionRenewed, $sub, [
                'invoice_id' => $paid->id, 'period_start' => $paid->period_start->toDateString(),
                'period_end' => $paid->period_end->toDateString(), 'plan_id' => (int) $sub->plan_id,
            ]);
            if ($wasOff) {
                $this->events->record(BillingEventType::SubscriptionResumed, $sub, ['invoice_id' => $paid->id]);
            }
        });
    }

    /**
     * A renewal paid outside the engine (old renew page, admin renew): the period follows the new
     * license end, and an engine renewal invoice for a period that is now paid is voided so it is
     * never charged as well.
     */
    public function followManualRenewal(Subscription $sub): void
    {
        if ($sub->current_period_end === null || $sub->ends_at === null) {
            return;
        }
        $end = CarbonImmutable::parse($sub->ends_at)->startOfDay();
        if (! $end->gt($sub->current_period_end)) {
            return;
        }

        DB::transaction(function () use ($sub, $end): void {
            $wasOff = $this->wasSwitchedOff(Subscription::whereKey($sub->id)->lockForUpdate()->firstOrFail());
            Subscription::whereKey($sub->id)->update(['current_period_end' => $end->toDateString(), 'billing_anchor_day' => $end->addDay()->day,
                'billing_status' => BillingStatus::Active->value]);
            $sub->current_period_end = $end;
            Invoice::where('subscription_id', $sub->id)->where('billing_reason', 'renewal')->whereIn('status', ['pending', 'partially paid'])
                ->where('period_start', '<=', $end->toDateString())->whereDoesntHave('payments')->withoutChargeInFlight()
                ->update(['status' => 'void']);
            if ($wasOff) {
                $this->events->record(BillingEventType::SubscriptionResumed, $sub);
            }
        });
    }

    /** Suspended for non-payment, or ended after that: the cloud license was switched off and must come back on. */
    private function wasSwitchedOff(Subscription $sub): bool
    {
        return in_array($sub->billing_status, [BillingStatus::Suspended, BillingStatus::Expired], true);
    }
}
