<?php

declare(strict_types=1);

namespace App\Billing\Migration;

use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Payments\PaymentMethod;
use App\Billing\Payments\PaymentMethodService;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\SavedMethod;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Moves auto-renewals from before the billing engine (Stripe/Razorpay subscriptions, as released)
 * onto the engine, once, during the v4.0.2.8 update:
 * - Stripe subscription: its card is kept, its paid-through date is taken, and the subscription is
 *   cancelled and confirmed cancelled at Stripe; only then does the engine collect. If Stripe will
 *   not cancel it, the order stays on manual payment and an admin is alerted.
 * - Stripe card saved at checkout (no subscription): imported from that payment.
 * - Razorpay: a subscription token cannot be charged by us, so the customer is asked to set up a
 *   mandate; the old subscription keeps renewing until they do, and is cancelled before ours starts.
 * - India-issued Stripe cards cannot be charged off-session: manual, customer told.
 * Orders already moved are skipped, so it can run again.
 */
class LegacyMover
{
    public function __construct(
        private readonly LegacyGateways $legacy,
        private readonly PaymentMethodService $methods,
        private readonly Recorder $events,
    ) {
    }

    /** @return list<array{order: string, from: string, result: string}> */
    public function run(): array
    {
        if (! Schema::hasColumn('subscriptions', 'subscribe_id')) {
            return [];
        }
        set_time_limit(0);
        $report = [];
        foreach (['stripe' => 'autoRenew_status', 'razorpay' => 'rzp_subscription'] as $gateway => $column) {
            $this->waiting($column)->eachById(function (Subscription $sub) use ($gateway, $column, &$report): void {
                    $code = (string) $sub->getAttribute($column);
                    try {
                        $result = $gateway === 'stripe' ? $this->stripe($sub, $code) : $this->razorpay($sub);
                    } catch (Throwable $e) {
                        // The old subscription may still charge: keep it tracked (its charges are recorded, auto-renewal
                        // can't start until it is cancelled), leave the order to be moved again, and tell an admin.
                        Log::error('Moving a legacy auto-renewal failed', ['subscription' => $sub->id, 'error' => $e->getMessage()]);
                        $id = (string) $sub->getAttribute('subscribe_id');
                        DB::transaction(function () use ($sub, $gateway, $id, $e): void {
                            $sub->update(['collection' => 'manual', 'legacy_gateway_subscription_id' => $id !== '' ? $gateway.':'.$id : null]);
                            $this->events->record(BillingEventType::NeedsAttention, $sub, ['reason' => 'legacy_move_failed', 'gateway' => $gateway,
                                'subscription' => $id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                        });
                        $report[] = ['order' => (string) Order::whereKey($sub->order_id)->value('number'), 'from' => "{$column}={$code}", 'result' => 'failed: '.$e->getMessage()];

                        return;
                    }
                    DB::table('subscriptions')->where('id', $sub->id)->update(['is_subscribed' => 0]);
                    $report[] = ['order' => (string) Order::whereKey($sub->order_id)->value('number'), 'from' => "{$column}={$code}", 'result' => $result];
                });
        }

        return $report;
    }

    /** How many still wait for their move (each failed one is tried again on the next run). */
    public function left(): int
    {
        return ! Schema::hasColumn('subscriptions', 'subscribe_id') ? 0
            : $this->waiting('autoRenew_status')->count() + $this->waiting('rzp_subscription')->count();
    }

    /** @return Builder<Subscription> */
    private function waiting(string $column): Builder
    {
        return Subscription::where('is_subscribed', 1)->whereNotNull($column)->where($column, '!=', '0')
            ->whereNull('payment_method_id')->where('collection', '!=', 'auto');
    }

    private function stripe(Subscription $sub, string $code): string
    {
        $subscriptionId = (string) $sub->getAttribute('subscribe_id');
        if ($code === '3' && str_starts_with($subscriptionId, 'sub_')) {
            return $this->stripeSubscription($sub, $subscriptionId);
        }
        if ($code === '2') {
            // A setup never approved: nothing to keep, but it must not start charging later.
            if ($subscriptionId !== '' && ! $this->legacy->cancel('stripe', $subscriptionId)) {
                return $this->leftOnGateway($sub, $subscriptionId);
            }

            return $this->manual($sub, 'reapprove_mandate', 'stuck setup: manual');
        }
        $intent = DB::table('auto_renewals')->where('order_id', $sub->order_id)->whereRaw('LOWER(payment_method) = ?', ['stripe'])
            ->whereNotNull('payment_intent_id')->latest('id')->value('payment_intent_id');
        if (! is_string($intent) || $intent === '') {
            return $this->manual($sub, 'reapprove_mandate', 'no saved card: manual');
        }

        return $this->adopt($sub, $this->saveCard($sub, $this->legacy->stripeIntentMethod($intent)), null);
    }

    private function stripeSubscription(Subscription $sub, string $subscriptionId): string
    {
        $info = $this->legacy->stripeSubscription($subscriptionId);
        $over = in_array($info['status'], ['canceled', 'incomplete_expired'], true);
        if ($over || $info['customer'] === null || $info['payment_method'] === null) {
            // Still running without a card we can keep: stopped too, or it would charge next to our invoices.
            if (! $over && ! $this->legacy->cancel('stripe', $subscriptionId)) {
                return $this->leftOnGateway($sub, $subscriptionId);
            }

            return $this->manual($sub, 'reapprove_mandate', 'subscription '.$info['status'].': manual');
        }
        // Saved before the old subscription is stopped: if saving fails, it is still there to try again.
        $method = $this->saveCard($sub, $this->legacy->stripeMethod($info['customer'], $info['payment_method']));
        $periodEnd = $info['period_end'] !== null ? CarbonImmutable::createFromTimestamp($info['period_end'])->startOfDay()->subDay() : null; // the gateway renews on that day: paid through the day before

        if (! $this->legacy->cancel('stripe', $subscriptionId)) {
            return $this->leftOnGateway($sub, $subscriptionId);
        }

        return $this->adopt($sub, $method, $periodEnd);
    }

    /** Stripe would not cancel it: its charges are still recorded (LegacyChargeRecorder) and an admin is told. */
    private function leftOnGateway(Subscription $sub, string $subscriptionId): string
    {
        DB::transaction(function () use ($sub, $subscriptionId): void {
            $sub->update(['collection' => 'manual', 'legacy_gateway_subscription_id' => 'stripe:'.$subscriptionId]);
            $this->events->record(BillingEventType::NeedsAttention, $sub, ['reason' => 'legacy_cancel_failed', 'gateway' => 'stripe', 'subscription' => $subscriptionId]);
        });

        return 'left_on_gateway';
    }

    private function razorpay(Subscription $sub): string
    {
        $id = (string) $sub->getAttribute('subscribe_id');
        DB::transaction(function () use ($sub, $id): void {
            $sub->update(['collection' => 'manual', 'legacy_gateway_subscription_id' => $id !== '' ? 'razorpay:'.$id : null]);
            $this->events->record(BillingEventType::AutoCollectDisabled, $sub, ['reason' => 'reapprove_mandate']);
        });

        return 'manual until mandate';
    }

    private function saveCard(Subscription $sub, SavedMethod $saved): PaymentMethod
    {
        return $this->methods->save(User::findOrFail($sub->user_id), 'stripe', $saved);
    }

    private function adopt(Subscription $sub, PaymentMethod $method, ?CarbonImmutable $periodEnd): string
    {
        if (! $method->off_session_capable) {
            return $this->manual($sub, 'indian_card', 'india-issued card: manual');
        }

        DB::transaction(function () use ($sub, $method, $periodEnd): void {
            $fields = ['collection' => 'auto', 'payment_method_id' => $method->id, 'legacy_gateway_subscription_id' => null];
            if ($periodEnd !== null && ($sub->current_period_end === null || $periodEnd->gt($sub->current_period_end))) {
                $fields += ['current_period_end' => $periodEnd->toDateString(), 'billing_anchor_day' => $periodEnd->addDay()->day];
            }
            $sub->update($fields);
        });

        return 'moved';
    }

    private function manual(Subscription $sub, string $reason, string $result): string
    {
        DB::transaction(function () use ($sub, $reason): void {
            $sub->update(['collection' => 'manual', 'legacy_gateway_subscription_id' => null]);
            $this->events->record(BillingEventType::AutoCollectDisabled, $sub, ['reason' => $reason]);
        });

        return $result;
    }
}
