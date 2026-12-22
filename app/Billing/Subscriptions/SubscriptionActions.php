<?php

declare(strict_types=1);

namespace App\Billing\Subscriptions;

use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Invoicing\RenewalPricer;
use App\Billing\Payments\PaymentMethod;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Payment\PaymentAttempt;
use App\Model\Product\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** What a customer (or an admin for them) can do with a subscription's billing. */
class SubscriptionActions
{
    public function __construct(
        private readonly Recorder $events,
        private readonly RenewalPricer $pricer,
    ) {
    }

    /** Renewals are charged to $method from now on. */
    public function enableAuto(Subscription $sub, PaymentMethod $method): void
    {
        if ($method->user_id !== (int) $sub->user_id) {
            throw new NotEligible(__('message.no_permission_for_action'));
        }
        if (Order::whereKey($sub->order_id)->value('order_status') === 'Terminated' || $sub->plan?->renews() !== true) {
            throw new NotEligible(__('message.billing_not_renewable'));
        }
        if (! StatusSetting::autoRenewalEnabledFor($method->gateway)) {
            throw new NotEligible(__('message.billing_auto_renewal_unavailable'));
        }
        $price = $this->pricer->price($sub, $method->gateway);
        // A mandate the bank has not confirmed yet counts: it is charged only once confirmed (the runner checks again).
        $check = $method->mandate_status === 'pending' ? (clone $method)->forceFill(['mandate_status' => 'active']) : $method;
        if (! $check->isUsableFor($price->currency, $price->totalMinor)) {
            throw new NotEligible(__('message.billing_method_not_usable'));
        }

        $this->stopLegacyAutoRenewal($sub);

        DB::transaction(function () use ($sub, $method): void {
            $sub->update(['collection' => 'auto', 'payment_method_id' => $method->id, 'cancel_at' => null, 'cancel_requested_at' => null, 'cancel_reason' => null]);
            $this->events->record(BillingEventType::AutoCollectEnabled, $sub, ['payment_method' => $method->label()]);
        });
    }

    /** An auto-renewal from before the billing engine still at the gateway is cancelled first, so it can never charge alongside ours. */
    private function stopLegacyAutoRenewal(Subscription $sub): void
    {
        if ($sub->legacy_gateway_subscription_id === null) {
            return;
        }
        [$gateway, $id] = array_pad(explode(':', $sub->legacy_gateway_subscription_id, 2), 2, '');
        try {
            $cancelled = resolve(\App\Billing\Migration\LegacyGateways::class)->cancel($gateway, $id);
        } catch (Throwable $e) { // the gateway is switched off or has no keys
            Log::error('Cancelling an old gateway subscription failed', ['subscription' => $sub->id, 'error' => $e->getMessage()]);
            $cancelled = false;
        }
        if (! $cancelled) {
            $this->events->record(BillingEventType::NeedsAttention, $sub, ['reason' => 'legacy_cancel_failed', 'gateway' => $gateway, 'subscription' => $id]);

            throw new NotEligible(__('message.billing_legacy_cancel_failed'));
        }
        $sub->update(['legacy_gateway_subscription_id' => null]);
    }

    public function disableAuto(Subscription $sub, string $reason): void
    {
        DB::transaction(function () use ($sub, $reason): void {
            $sub->update(['collection' => 'manual', 'payment_method_id' => null]);
            $this->events->record(BillingEventType::AutoCollectDisabled, $sub, ['reason' => $reason]);
        });
    }

    /** Ends at the close of the paid period; nothing more is invoiced or charged. Can be undone until then. */
    public function cancelAtPeriodEnd(Subscription $sub, string $reason): void
    {
        if ($sub->current_period_end === null) {
            throw new NotEligible(__('message.billing_not_renewable'));
        }
        $end = $sub->current_period_end->toDateString();
        DB::transaction(function () use ($sub, $reason, $end): void {
            $sub->update(['cancel_at' => $end, 'cancel_requested_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 64)]);
            $open = Invoice::where('subscription_id', $sub->id)->where('billing_reason', 'renewal')->whereIn('status', ['pending', 'partially paid'])
                ->where('period_start', '>', $end)->whereDoesntHave('payments')->withoutChargeInFlight()->pluck('id');
            Invoice::whereIn('id', $open)->update(['status' => 'void']);
            PaymentAttempt::where('payable_type', Invoice::class)->whereIn('payable_id', $open)->update(['next_retry_at' => null]);
            $this->events->record(BillingEventType::CancelScheduled, $sub, ['cancel_at' => $sub->cancel_at?->toDateString(), 'reason' => $reason]);
        });
    }

    public function undoCancel(Subscription $sub): void
    {
        if ($sub->cancel_at === null || $sub->cancel_at->lt(CarbonImmutable::today())) {
            throw new NotEligible(__('message.billing_cancel_cannot_undo'));
        }
        DB::transaction(function () use ($sub): void {
            $sub->update(['cancel_at' => null, 'cancel_requested_at' => null, 'cancel_reason' => null]);
            $this->events->record(BillingEventType::CancelUndone, $sub);
        });
    }

    /**
     * The order is gone (deleted, its cloud instance deleted, the account closed): billing stops
     * without an email of its own (whoever closed it sends one) and an unpaid renewal is voided.
     * An old gateway subscription is cancelled too; if the gateway refuses, an admin is told and closing goes on.
     */
    public function closeForOrder(Order $order): void
    {
        foreach (Subscription::where('order_id', $order->id)->whereNotNull('legacy_gateway_subscription_id')->get() as $sub) {
            try {
                $this->stopLegacyAutoRenewal($sub);
            } catch (NotEligible) {
                // recorded for an admin already
            }
        }
        DB::transaction(function () use ($order): void {
            foreach (Subscription::where('order_id', $order->id)->lockForUpdate()->get() as $sub) {
                $sub->update(['collection' => 'manual', 'payment_method_id' => null, 'billing_status' => BillingStatus::Cancelled, 'cancel_reason' => 'order_closed',
                    'is_subscribed' => 0]);
                $open = Invoice::where('subscription_id', $sub->id)->where('billing_reason', 'renewal')->whereIn('status', ['pending', 'partially paid'])
                    ->whereDoesntHave('payments')->withoutChargeInFlight()->pluck('id');
                Invoice::whereIn('id', $open)->update(['status' => 'void']);
                PaymentAttempt::where('payable_type', Invoice::class)->whereIn('payable_id', $open)->update(['next_retry_at' => null]);
            }
        });
    }

    /** The scheduled cancel date has passed: the subscription ends (license and cloud follow the event). */
    public function finaliseCancel(Subscription $sub): void
    {
        DB::transaction(function () use ($sub): void {
            $sub->update(['billing_status' => BillingStatus::Cancelled, 'collection' => 'manual']);
            $this->events->record(BillingEventType::SubscriptionCancelled, $sub, ['reason' => 'customer', 'cancel_reason' => $sub->cancel_reason]);
        });
    }
}
