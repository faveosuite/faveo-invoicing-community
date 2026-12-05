<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\Plan;
use App\Model\Product\Subscription;
use App\Services\Payment\SubscriptionService;
use App\Services\SubscriptionRenewalService;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moves the old engine's auto-renewals onto the new one during the v4.0.2.8 update (run by its seeder, before the
 * old columns are dropped). Every order ends on the new engine or turned off: after this update no old code is left
 * to handle it later. Orders already moved are skipped, so it can run again.
 *
 * ponytail: delete with the v4.0.2.8 seeder method once every install has updated past it.
 */
class LegacyAutoRenewalMover
{
    private const NOT_MOVED = "We couldn't move your auto-renewal to our new billing system. Please turn it on again from your order.";

    private const TOO_CLOSE = 'Auto-renewal can\'t be turned on within 2 days of expiry. Renew now and tick “Turn on auto-renewal”.';

    public function __construct(
        private readonly AutoRenewalManager $manager,
        private readonly SubscriptionService $gateways,
        private readonly SubscriptionRenewalService $dates,
    ) {
    }

    /** @return list<array{string, string, string, string}> order number, old state, what was done, dates moved */
    public function run(): array
    {
        set_time_limit(0); // one or two gateway calls per order; the update must not time out halfway
        $report = [];
        foreach (['stripe' => 'autoRenew_status', 'razorpay' => 'rzp_subscription'] as $gateway => $column) {
            Subscription::where('is_subscribed', 1)->where($column, '!=', '0')->whereNotNull($column)->orderBy('id')
                ->each(function (Subscription $sub) use ($gateway, $column, &$report): void {
                    $code = (string) $sub->getAttribute($column);
                    try {
                        [$done, $dates] = $this->move($sub, $gateway, $code);
                    } catch (Throwable $e) {
                        Log::error('Moving a legacy auto-renewal failed', ['order' => $sub->order_id, 'error' => $e->getMessage()]);
                        [$done, $dates] = [$this->turnOff($sub, $gateway, 'FAILED ('.$e->getMessage().'), turned off', self::NOT_MOVED), ''];
                    }
                    $report[] = [(string) Order::where('id', $sub->order_id)->value('number'), "{$column}={$code}", $done, $dates];
                });
        }
        $this->closeLeftovers();

        return $report;
    }

    /** @return array{string, string} what was done, and the dates that moved */
    private function move(Subscription $sub, string $gateway, string $code): array
    {
        if (AutoRenewal::where('order_id', $sub->order_id)->whereNull('payment_method')->whereNotNull('status')->exists()) {
            return ['skip: already moved', ''];
        }
        $order = Order::findOrFail($sub->order_id);
        $user = User::findOrFail($order->client);
        $expiry = AutoRenewalManager::expiry($sub);

        if ($expiry === null || $expiry->isPast()) {
            // Nothing left to renew; a subscription still at the gateway must not charge an expired order.
            $row = $this->adopt($sub, $gateway, AutoRenewalStatus::Active, ['gateway_subscription_id' => (string) $sub->subscribe_id ?: null]);
            $this->manager->cancel($row, 'order_closed', notify: false);

            return ['expired: turned off'.((string) $sub->subscribe_id !== '' ? ", subscription {$sub->subscribe_id} cancelled" : ''), ''];
        }

        $plan = Plan::find($sub->plan_id);
        $months = $plan instanceof Plan ? BillingInterval::months((int) $plan->days) : null;
        if (! $plan instanceof Plan || $months === null || ! $this->gateways->capabilities(ucfirst($gateway))->supportsInterval($months)) {
            return [$this->turnOff($sub, $gateway, "turned off: plan length can't renew automatically", "This plan's length can't renew automatically."), ''];
        }
        $quote = RenewalQuote::for($order, $plan, $user, $gateway);

        return match ($code) {
            '3' => $this->active($sub, $gateway, (string) $sub->subscribe_id, $quote),
            '2' => $gateway === 'razorpay' ? $this->awaitingApproval($sub) : $this->stuck($sub, $gateway),
            default => $this->savedCard($sub, $order, $user, $gateway, $quote, $expiry),
        };
    }

    /** @return array{string, string} */
    private function active(Subscription $sub, string $gateway, string $subscriptionId, ?RenewalQuote $quote): array
    {
        $snapshot = $this->gateways->fetchSubscription(ucfirst($gateway), $subscriptionId);
        $periodEnd = $snapshot->currentPeriodEnd !== null ? CarbonImmutable::createFromTimestamp($snapshot->currentPeriodEnd) : null;
        $dates = (string) AutoRenewalManager::expiry($sub)?->toDateString();

        DB::transaction(function () use ($sub, $gateway, $subscriptionId, $quote, $snapshot, $periodEnd, &$dates): void {
            $row = $this->adopt($sub, $gateway, AutoRenewalStatus::Active, ['gateway_subscription_id' => $subscriptionId,
                'quote' => $quote?->toArray(), 'current_period_end' => $periodEnd, 'payment_method_label' => $snapshot->paymentMethodLabel,
                'gateway_payment_method_id' => $snapshot->paymentMethodId, 'gateway_customer_id' => $snapshot->customerReference]);
            if ($periodEnd !== null) {
                $moved = $this->dates->setPeriodEnd($sub, $periodEnd, null);
                $dates = collect($moved)->map(fn (array $m, string $f): string => "{$f}: {$m[0]} → {$m[1]}")->implode('; ') ?: $dates;
            }
            $row->mirrorToSubscription();
        });

        return ['active', $dates];
    }

    /**
     * Stripe setup the customer never approved: cancel it and tell them.
     *
     * @return array{string, string}
     */
    private function stuck(Subscription $sub, string $gateway): array
    {
        $row = $this->adopt($sub, $gateway, AutoRenewalStatus::SettingUp, ['gateway_subscription_id' => (string) $sub->subscribe_id ?: null]);
        $this->manager->cancel($row, 'setup_expired');

        return ['stuck setup: cancelled, customer emailed', ''];
    }

    /**
     * Razorpay subscription waiting for the customer's authorisation: kept; the reconciler cancels it if not approved in time.
     *
     * @return array{string, string}
     */
    private function awaitingApproval(Subscription $sub): array
    {
        $this->adopt($sub, 'razorpay', AutoRenewalStatus::SettingUp, ['gateway_subscription_id' => (string) $sub->subscribe_id ?: null])->mirrorToSubscription();

        return ['waiting for approval, subscription kept', ''];
    }

    /** @return array{string, string} */
    private function savedCard(Subscription $sub, Order $order, User $user, string $gateway, ?RenewalQuote $quote, CarbonImmutable $expiry): array
    {
        if ($quote === null || $quote->total <= 0) {
            return [$this->turnOff($sub, $gateway, 'turned off: no renewal price', 'There is nothing to charge for the next period.'), ''];
        }
        if ($expiry->lessThanOrEqualTo(now()->addDays(AutoRenewalManager::MIN_DAYS_BEFORE_EXPIRY))) {
            return [$this->turnOff($sub, $gateway, 'turned off: expires within 2 days, customer asked to renew by hand', self::TOO_CLOSE), ''];
        }

        $legacy = $this->legacyRow($sub, $gateway);
        $legacy?->update(['status' => AutoRenewalStatus::Cancelled, 'cancel_reason' => 'replaced', 'cancelled_at' => now()]); // frees the order's live slot
        $approval = $this->manager->migrateSavedCard($order, $user, $gateway, $quote, $expiry->getTimestamp(),
            $legacy?->getAttribute('payment_intent_id') ?: null, $legacy?->getAttribute('customer_id') ?: null);

        return [$approval === null ? 'active' : 'waiting for approval, finish-setup email sent', $expiry->toDateString()];
    }

    /** Turns the order's auto-renewal off with $reason in the customer's email; returns $done. */
    private function turnOff(Subscription $sub, string $gateway, string $done, string $reason): string
    {
        try {
            $row = $this->adopt($sub, $gateway, AutoRenewalStatus::Active, ['status_reason' => $reason, 'gateway_subscription_id' => (string) $sub->subscribe_id ?: null]);
            $this->manager->cancel($row, 'migration');
        } catch (Throwable $e) {
            Log::error('Turning off a legacy auto-renewal failed', ['order' => $sub->order_id, 'error' => $e->getMessage()]);

            return $done.'; turning off also failed: '.$e->getMessage();
        }

        return $done;
    }

    /** Old-engine rows not moved above (subscription no longer marked subscribed) must not look live to the new code. */
    private function closeLeftovers(): void
    {
        AutoRenewal::whereNotNull('payment_method')->whereIn('status', ['setting_up', 'active', 'action_required', 'past_due'])
            ->update(['status' => AutoRenewalStatus::Cancelled->value, 'cancel_reason' => 'replaced', 'cancelled_at' => now()]);
    }

    /**
     * The order's old-engine row becomes the new engine's row (payment_method NULL). Its other old rows are closed.
     *
     * @param  array<string, mixed>  $fields
     */
    private function adopt(Subscription $sub, string $gateway, AutoRenewalStatus $status, array $fields = []): AutoRenewal
    {
        $row = AutoRenewal::where('order_id', $sub->order_id)->whereNull('payment_method')->whereNotNull('status')->latest('id')->first()
            ?? $this->legacyRow($sub, $gateway) ?? new AutoRenewal(['order_id' => $sub->order_id]);
        AutoRenewal::where('order_id', $sub->order_id)->whereNotNull('payment_method')->whereKeyNot($row->id ?? 0)
            ->update(['status' => AutoRenewalStatus::Cancelled->value, 'cancel_reason' => 'replaced', 'cancelled_at' => now()]);

        $row->fill($fields + [
            'user_id' => $row->user_id ?? $sub->user_id ?? Order::where('id', $sub->order_id)->value('client'),
            'gateway_customer_id' => $row->getAttribute('customer_id') ?: null,
            'current_period_end' => AutoRenewalManager::expiry($sub),
            'cancel_reason' => null,
            'cancelled_at' => null,
        ]);
        $row->fill(['payment_method' => null, 'gateway' => $gateway, 'status' => $status])->save();

        return $row;
    }

    private function legacyRow(Subscription $sub, string $gateway): ?AutoRenewal
    {
        return AutoRenewal::where('order_id', $sub->order_id)->whereRaw('LOWER(payment_method) = ?', [$gateway])->latest('id')->first();
    }
}
