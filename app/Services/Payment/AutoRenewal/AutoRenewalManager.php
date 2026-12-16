<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Http\Controllers\Common\SettingsController;
use App\Model\Common\StatusSetting;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\SubscriptionApproval;
use App\Plugins\Payment\Dto\SubscriptionRequest;
use App\Services\Payment\SubscriptionService;
use App\Services\SubscriptionRenewalService;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Our decisions about auto-renewal (turn on, turn off, replace, reprice). With {@see RenewalProcessor}
 * the only writer of auto_renewals.
 */
class AutoRenewalManager
{
    public const MIN_DAYS_BEFORE_EXPIRY = 2;

    public const string CARD_CONFIRMATION_REASON = 'Your bank needs you to confirm your card. Use "Change payment method" on your order.';

    private const LIVE_OR_SETUP = ['setting_up', 'active', 'action_required', 'past_due'];

    public function __construct(
        private readonly SubscriptionService $gateways,
        private readonly AutoRenewalNotifier $notifier,
        private readonly SubscriptionRenewalService $dates,
        private readonly RenewalProcessor $processor,
    ) {
    }

    /** The date auto-renewal charges at: the subscription end; a plan without one renews its updates or support. */
    public static function expiry(?Subscription $sub): ?CarbonImmutable
    {
        if (! $sub instanceof Subscription) {
            return null;
        }
        $date = $sub->ends_at ?? $sub->update_ends_at ?? $sub->support_ends_at;

        return $date ? CarbonImmutable::parse($date) : null;
    }

    /**
     * Gateways a customer in $country can turn auto-renewal on with: switched on for
     * auto-renewal in settings and active for their currency.
     *
     * @return list<string>
     */
    public static function gatewaysFor(string $country): array
    {
        $active = SettingsController::checkPaymentGateway(getCurrencyForClient($country));
        $active = array_map(strtolower(...), $active);

        return array_values(array_filter(
            ['Stripe', 'Razorpay'],
            fn (string $gateway): bool => StatusSetting::autoRenewalEnabledFor(strtolower($gateway)) && in_array(strtolower($gateway), $active, true)
        ));
    }

    /** $changingMethod: the order already renews automatically, so the 2-day rule (meant for turning it on) is skipped. */
    public function eligibility(Order $order, string $gateway, bool $changingMethod = false): Eligibility
    {
        $name = ucfirst(strtolower($gateway));
        $user = User::find($order->client);
        if (! $user instanceof User || ! in_array($name, self::gatewaysFor((string) $user->country), true)) {
            return Eligibility::deny("Auto-renewal is not available with {$name}.");
        }

        $sub = Subscription::where('order_id', $order->id)->first();
        $expiry = self::expiry($sub);
        if (! $sub instanceof Subscription || $expiry === null || strcasecmp((string) $order->order_status, 'Terminated') === 0 || $sub->is_deleted) {
            return Eligibility::deny("This order can't renew.");
        }

        $plan = Plan::find($sub->plan_id);
        $months = $plan instanceof Plan ? BillingInterval::months((int) $plan->days) : null;
        if ($months === null) {
            return Eligibility::deny("This plan's length can't renew automatically.");
        }

        if (! $this->gateways->capabilities($name)->supportsInterval($months)) {
            return Eligibility::deny("{$name} can't bill every {$months} months.");
        }

        $quote = RenewalQuote::for($order, $plan, $user, strtolower($name));
        if ($quote === null || $quote->total <= 0) {
            return Eligibility::deny('This plan has no price to renew at.');
        }

        if (! $changingMethod && $expiry->lessThanOrEqualTo(now()->addDays(self::MIN_DAYS_BEFORE_EXPIRY))) {
            return Eligibility::deny('Auto-renewal can\'t be turned on within 2 days of expiry. Renew now and tick “Turn on auto-renewal”.');
        }

        return new Eligibility(true, null, $months, $quote, $expiry);
    }

    /**
     * Turn auto-renewal on (design 7.1). Returns what the customer must approve, or null when nothing is left
     * to do (already on, or the gateway needed no approval).
     *
     * @throws InvalidArgumentException when the order is not eligible, with the reason to show
     */
    public function enable(Order $order, User $user, string $gateway): ?SubscriptionApproval
    {
        $check = $this->eligibility($order, $gateway);
        if (! $check->allowed) {
            throw new InvalidArgumentException((string) $check->reason);
        }

        return $this->start($order, $user, strtolower($gateway), $check, null);
    }

    /** Ticked "Turn on auto-renewal" at checkout (design 7.2). Never throws: the purchase already succeeded. */
    public function optIn(Order $order, User $user, string $gateway, ?string $paymentReference): void
    {
        try {
            $check = $this->eligibility($order, $gateway);
            if (! $check->allowed) {
                $this->notifier->notStarted($order, (string) $check->reason);

                return;
            }

            $approval = $this->start($order, $user, strtolower($gateway), $check, $paymentReference);
            $row = AutoRenewal::liveFor($order->id);
            if ($approval !== null && $row instanceof AutoRenewal) {
                $this->notifier->finishSetup($row, $approval->url ?? url('my-order/'.$order->id));
            }
        } catch (Throwable $e) {
            Log::error('Auto-renewal opt-in failed', ['order' => $order->id, 'error' => $e->getMessage()]);
            $this->notifier->admin(AutoRenewal::liveFor($order->id), 'Auto-renewal could not be turned on at checkout',
                "Order {$order->number}: {$e->getMessage()}");
        }
    }

    /**
     * The customer finished the approval in the browser: apply the gateway's answer now, not when the webhook comes.
     *
     * @param  array<string, mixed>  $payload  setup_intent: the confirmed SetupIntent, for long plans
     */
    public function confirm(Order $order, array $payload = []): AutoRenewal
    {
        $row = AutoRenewal::where('order_id', $order->id)
            ->where('status', AutoRenewalStatus::SettingUp->value)->latest('id')->first();
        if (! $row instanceof AutoRenewal) {
            // The webhook got there first: the setup is already live.
            return AutoRenewal::liveFor($order->id) ?? throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(AutoRenewal::class);
        }
        $name = ucfirst((string) $row->gateway);

        if ((string) $row->gateway_subscription_id !== '') {
            $snapshot = $this->gateways->fetchSubscription($name, (string) $row->gateway_subscription_id);
            foreach (RenewalReconciler::eventsFromSnapshot($row, $snapshot) as $event) {
                $this->processor->apply((string) $row->gateway, $event, 'manager');
                $row->refresh();
            }

            return $row;
        }

        $this->finishCardSetup($row, (string) ($payload['setup_intent'] ?? $row->gateway_payment_method_id));

        return $row;
    }

    /**
     * Long plan: only the card is saved now; the subscription is made closer to the charge date
     * (createDeferredSubscription). Also run by the reconciler when the browser closed before confirming.
     */
    public function finishCardSetup(AutoRenewal $row, string $setupReference): void
    {
        $method = $this->gateways->completePaymentMethodChange(ucfirst((string) $row->gateway), $setupReference, null);
        $row->update(['gateway_payment_method_id' => $method->id, 'payment_method_label' => $method->label,
            'gateway_customer_id' => $row->gateway_customer_id ?? $method->customerReference]);
        $this->activate($row);
    }

    /** Long plans: create the gateway subscription once the first charge is within the gateway's reach (design 11.2). */
    public function createDeferredSubscription(AutoRenewal $row): void
    {
        $quote = RenewalQuote::fromArray((array) $row->quote);
        $product = $this->productName($row->order_id);
        $result = $this->gateways->createSubscription(ucfirst((string) $row->gateway), new SubscriptionRequest(
            amountMinor: $quote->totalMinor(), currency: $quote->currency, intervalMonths: (int) $quote->intervalMonths, planName: $product,
            paymentMethodReference: $row->gateway_payment_method_id, metadata: ['order_id' => $row->order_id, 'auto_renewal_id' => (int) $row->id],
            firstChargeAt: $row->current_period_end?->getTimestamp(), customerReference: $row->gateway_customer_id,
            priceKey: $quote->priceKey($product),
        ));

        $row->update(['gateway_subscription_id' => $result->id, 'gateway_price_ref' => $result->priceReference,
            'gateway_customer_id' => $result->customerReference ?? $row->gateway_customer_id]);
        if ($result->approval !== null) {
            // The saved card needs the customer's bank again: "Change payment method" on the order saves it with that step.
            $row->update(['status' => AutoRenewalStatus::ActionRequired, 'action_url' => null,
                'status_reason' => self::CARD_CONFIRMATION_REASON]);
            $row->mirrorToSubscription();
            $this->notifier->stateChanged($row, AutoRenewalStatus::Active);
        }
    }

    /** Shared by enable and optIn: resume a recent setup, else make the row, then the gateway subscription. */
    private function start(Order $order, User $user, string $gateway, Eligibility $check, ?string $paymentReference): ?SubscriptionApproval
    {
        $name = ucfirst($gateway);
        $quote = $check->quote ?? throw new InvalidArgumentException('No price to renew at.');
        // No live row: a plan change may be waiting for approval on this order (its row replaces the old order's).
        $current = AutoRenewal::liveFor($order->id) ?? AutoRenewal::where('pending_replacement_order_id', $order->id)->first();
        $replacesId = $current?->status === AutoRenewalStatus::SettingUp ? $current->replaces_id : null;
        if ($current instanceof AutoRenewal && $current->status !== AutoRenewalStatus::SettingUp) {
            return null;
        }
        if ($current instanceof AutoRenewal) {
            $resumable = $current->gateway === $gateway && $paymentReference === null
                && $current->created_at?->greaterThan(now()->subDays(StatusSetting::autoRenewalApprovalDays()))
                && (float) ($current->quote['total'] ?? -1) === $quote->total;
            if ($resumable && (string) $current->gateway_subscription_id !== '') {
                return $this->gateways->fetchSubscription($name, (string) $current->gateway_subscription_id)->approval;
            }
            if ($resumable) {
                $approval = $this->gateways->startPaymentMethodChange($name, $current->gateway_customer_id, $this->customerOf($user), $this->metadata($current));
                $current->update(['gateway_payment_method_id' => $approval->reference]); // the reconciler finishes it if the browser closes

                return $approval;
            }
            $this->cancel($current, 'setup_expired', notify: false);
        }

        $customerReference = AutoRenewal::where('user_id', $user->id)->where('gateway', $gateway)->whereNotNull('gateway_customer_id')->latest('id')->value('gateway_customer_id');

        return $this->create($order, $user, $gateway, $quote, $check->firstChargeAt?->getTimestamp() ?? 0, $paymentReference, $replacesId, $customerReference)[1];
    }

    /**
     * The row first (its id goes into the gateway metadata), then the gateway side. A gateway error deletes the row.
     * With $replacesId the row waits beside the live one until approved (design 7.4).
     *
     * @return array{AutoRenewal, ?SubscriptionApproval}
     */
    private function create(Order $order, User $user, string $gateway, RenewalQuote $quote, int $chargeAt, ?string $paymentReference, ?int $replacesId, ?string $customerReference, bool $notify = true): array
    {
        $name = ucfirst($gateway);
        $caps = $this->gateways->capabilities($name);
        $firstChargeAt = max($chargeAt, now()->addMinutes($caps->minFirstChargeDelayMinutes)->getTimestamp());

        $row = DB::transaction(function () use ($order, $user, $gateway, $quote, $firstChargeAt, $customerReference, $replacesId): AutoRenewal {
            $row = AutoRenewal::create(['order_id' => $order->id, 'user_id' => $user->id, 'gateway' => $gateway, 'status' => AutoRenewalStatus::SettingUp,
                'quote' => $quote->toArray(), 'current_period_end' => CarbonImmutable::createFromTimestamp($firstChargeAt),
                'gateway_customer_id' => $customerReference, 'replaces_id' => $replacesId, 'last_event_at' => now()]);
            $this->record($row, 'created', 'manager:created:'.$row->id, $replacesId === null ? 'Turned on, waiting for the gateway' : 'Replacement started');

            return $row;
        });

        try {
            if ($firstChargeAt - time() > $caps->maxFirstChargeDelayDays * 86400) {
                if ($paymentReference !== null && ! $caps->needsApprovalOnCreate) {
                    // Checkout already saved the card: keep its reference for createDeferredSubscription, don't ask again.
                    $row->update(['gateway_payment_method_id' => $paymentReference]);
                    $this->activate($row, $notify);

                    return [$row->refresh(), null];
                }
                $approval = $this->gateways->startPaymentMethodChange($name, $customerReference, $this->customerOf($user), $this->metadata($row));
                // The setup reference waits here until confirmed: the reconciler finishes it if the browser closes.
                $row->update(['gateway_customer_id' => $approval->clientConfig['customer_reference'] ?? $customerReference,
                    'gateway_payment_method_id' => $approval->reference]);

                return [$row, $approval];
            }

            $product = $this->productName($order->id);
            $result = $this->gateways->createSubscription($name, new SubscriptionRequest(
                amountMinor: $quote->totalMinor(), currency: $quote->currency, intervalMonths: (int) $quote->intervalMonths, planName: $product,
                paymentMethodReference: $paymentReference, metadata: $this->metadata($row), firstChargeAt: $firstChargeAt,
                customerReference: $customerReference, customer: $this->customerOf($user), priceKey: $quote->priceKey($product),
                approvalDeadline: now()->addDays(StatusSetting::autoRenewalApprovalDays())->getTimestamp(),
            ));
        } catch (Throwable $e) {
            $row->delete(); // nothing half-made: the customer can simply try again

            throw $e;
        }

        $row->update(['gateway_subscription_id' => $result->id, 'gateway_customer_id' => $result->customerReference ?? $customerReference,
            'payment_method_label' => $result->paymentMethodLabel ?? $row->payment_method_label,
            'gateway_price_ref' => $result->priceReference, 'action_url' => $result->approval?->url,
            'current_period_end' => CarbonImmutable::createFromTimestamp($result->currentPeriodEnd ?? $firstChargeAt)]);

        if ($result->approval === null) {
            $this->activate($row, $notify); // (none) → active, spec 4.2; direct, so it also works before the engine switch
        }

        return [$row->refresh(), $result->approval];
    }

    /** A setting_up row is on: a replaced row goes first (one live row per order), then this one. */
    private function activate(AutoRenewal $row, bool $notify = true): void
    {
        $replaced = $row->replaces_id !== null ? AutoRenewal::find($row->replaces_id) : null;
        if ($replaced instanceof AutoRenewal) {
            $this->cancel($replaced, 'replaced', notify: false);
        }
        DB::transaction(function () use ($row): void {
            $row->update(['status' => AutoRenewalStatus::Active, 'last_event_at' => now()]);
            $this->record($row, 'activated', 'manager:activated:'.$row->id, 'Turned on');
            $row->mirrorToSubscription();
        });
        if ($notify) {
            $this->notifier->stateChanged($row, AutoRenewalStatus::SettingUp);
        }
    }

    /** Used by LegacyAutoRenewalMover: a saved old-engine card becomes a new subscription, quietly unless the customer must approve. */
    public function migrateSavedCard(Order $order, User $user, string $gateway, RenewalQuote $quote, int $firstChargeAt, ?string $paymentReference, ?string $customerReference): ?SubscriptionApproval
    {
        [$row, $approval] = $this->create($order, $user, $gateway, $quote, $firstChargeAt, $paymentReference, null, $customerReference, notify: false);
        if ($approval !== null) {
            $row->mirrorToSubscription();
            $this->notifier->finishSetup($row, $approval->url ?? url('my-order/'.$order->id));
        }

        return $approval;
    }

    /**
     * Change the card, or move to another gateway (design 7.4). In place when the gateway allows it; otherwise a
     * replacement subscription that charges on the same date, and the old one stays live until it is approved.
     * Allowed near expiry and when past due: that is when a failed payment sends the customer here.
     */
    public function startPaymentMethodChange(Order $order, User $user, ?string $gateway = null): ?SubscriptionApproval
    {
        $live = $this->liveV2Row($order);
        $gateway = strtolower($gateway ?? (string) $live->gateway);
        $name = ucfirst($gateway);

        $pending = AutoRenewal::where('pending_replacement_order_id', $order->id)->first();
        if ($gateway === $live->gateway && $this->gateways->capabilities($name)->inPlacePaymentMethodChange) {
            if ($pending instanceof AutoRenewal) {
                $this->cancel($pending, 'setup_expired', notify: false); // the customer now just updates the card
            }

            return $this->gateways->startPaymentMethodChange($name, $live->gateway_customer_id, $this->customerOf($user), $this->metadata($live));
        }

        $check = $this->eligibility($order, $gateway, changingMethod: true);
        if (! $check->allowed || $check->quote === null) {
            throw new InvalidArgumentException((string) $check->reason);
        }
        if ($pending instanceof AutoRenewal) {
            $this->cancel($pending, 'setup_expired', notify: false);
        }
        $customerReference = $gateway === $live->gateway ? $live->gateway_customer_id
            : AutoRenewal::where('user_id', $user->id)->where('gateway', $gateway)->whereNotNull('gateway_customer_id')->latest('id')->value('gateway_customer_id');

        return $this->create($order, $user, $gateway, $check->quote, (int) $live->current_period_end?->getTimestamp(), null, (int) $live->id, $customerReference)[1];
    }

    public function completePaymentMethodChange(Order $order, string $setupReference): AutoRenewal
    {
        if (AutoRenewal::where('pending_replacement_order_id', $order->id)->exists()) {
            return $this->confirm($order, ['setup_intent' => $setupReference]);
        }

        $live = $this->liveV2Row($order);
        $method = $this->gateways->completePaymentMethodChange(ucfirst((string) $live->gateway), $setupReference,
            (string) $live->gateway_subscription_id !== '' ? (string) $live->gateway_subscription_id : null);
        $live->update(['gateway_payment_method_id' => $method->id, 'payment_method_label' => $method->label,
            'gateway_customer_id' => $live->gateway_customer_id ?? $method->customerReference]);
        if ($live->status === AutoRenewalStatus::ActionRequired && $live->current_period_end?->isFuture()) {
            // Nothing was due: the card itself needed confirming (long plan), and that is done now.
            $live->update(['status' => AutoRenewalStatus::Active, 'status_reason' => null]);
            $live->mirrorToSubscription();
        }
        $this->record($live, 'payment_method_changed', 'manager:method:'.$live->id, 'Now '.($method->label ?? 'a new payment method'));

        return $live;
    }

    /**
     * The order moved to a new plan (design 11.1): the new order gets its own auto-renewal, paid with the same card when
     * the gateway allows. Never throws: the plan change itself already succeeded.
     */
    public function replaceForPlanChange(Order $old, Order $new): void
    {
        $oldRow = AutoRenewal::liveFor($old->id);
        if (! $oldRow instanceof AutoRenewal) {
            return;
        }

        try {
            if ($oldRow->status === AutoRenewalStatus::SettingUp) {
                $this->cancel($oldRow, 'replaced', notify: false);

                return;
            }

            $gateway = (string) $oldRow->gateway;
            $check = $this->eligibility($new, $gateway);
            if (! $check->allowed || $check->quote === null) {
                $this->cancel($oldRow, 'replaced', notify: false);
                $this->notifier->notStarted($new, (string) $check->reason);

                return;
            }

            $method = $oldRow->gateway_payment_method_id;
            if ((string) $oldRow->gateway_subscription_id !== '') {
                try {
                    $method = $this->gateways->fetchSubscription(ucfirst($gateway), (string) $oldRow->gateway_subscription_id)->paymentMethodId ?? $method;
                } catch (Throwable) {
                    // No saved card to reuse: the customer approves the new subscription instead.
                }
            }

            $user = User::findOrFail($new->client);
            [$row, $approval] = $this->create($new, $user, $gateway, $check->quote, (int) $check->firstChargeAt?->getTimestamp(), $method, (int) $oldRow->id, $oldRow->gateway_customer_id);
            if ($approval !== null) {
                $this->notifier->finishSetup($row, $approval->url ?? url('my-order/'.$new->id));
            }
        } catch (Throwable $e) {
            Log::error('Auto-renewal plan-change replacement failed', ['old' => $old->id, 'new' => $new->id, 'error' => $e->getMessage()]);
            // No replacement was made: the old order is retired, so its schedule must stop charging.
            $replaced = AutoRenewal::where('replaces_id', $oldRow->id)->exists();
            if (! $replaced) {
                try {
                    $this->cancel($oldRow, 'replaced', notify: false);
                    $this->notifier->notStarted($new, 'Auto-renewal could not be moved to your new plan. Turn it on again from the order page.');
                } catch (Throwable $cancelError) {
                    Log::error('Auto-renewal cancel after failed replacement failed', ['old' => $old->id, 'error' => $cancelError->getMessage()]);
                }
            }
            $this->notifier->admin($oldRow, 'Auto-renewal not moved to the new plan', "Order {$new->number}: {$e->getMessage()}. "
                .($replaced ? 'The old auto-renewal is still on until the new one is approved.' : 'The old auto-renewal was turned off; the customer can turn it on for the new order.'));
        }
    }

    /** Keep the gateway price equal to what we would charge now (design 4.5, 7.5); run daily and after price changes. */
    public function reprice(AutoRenewal $row): void
    {
        $order = Order::find($row->order_id);
        $sub = Subscription::where('order_id', $row->order_id)->first();
        $plan = $sub instanceof Subscription ? Plan::find($sub->plan_id) : null;
        $user = User::find($row->user_id);
        $quote = $order instanceof Order && $plan instanceof Plan && $user instanceof User ? RenewalQuote::for($order, $plan, $user, (string) $row->gateway) : null;

        if ($quote === null) {
            // ponytail: repeats on each daily reprice until fixed; dedupe if admins find it noisy.
            $this->notifier->admin($row, 'Auto-renewal price could not be worked out',
                "Order {$order?->number}: the plan has no price in the customer's currency (or the plan, order or customer is gone). The gateway keeps the last price until this is fixed.");

            return;
        }
        if ($quote->total <= 0) {
            $this->cancel($row, 'price_zero');

            return;
        }
        $before = $row->quote !== null ? RenewalQuote::fromArray($row->quote) : null;
        if ($before !== null && $before->total === $quote->total) {
            return;
        }

        $priceRef = $row->gateway_price_ref;
        if ((string) $row->gateway_subscription_id !== '') {
            $product = $this->productName($row->order_id);
            $result = $this->gateways->updateSubscriptionPrice(ucfirst((string) $row->gateway), (string) $row->gateway_subscription_id, new SubscriptionRequest(
                amountMinor: $quote->totalMinor(), currency: $quote->currency, intervalMonths: (int) $quote->intervalMonths, planName: $product,
                metadata: $this->metadata($row), priceKey: $quote->priceKey($product),
            ));
            if ($result->priceReference === null) {
                $this->replaceForPrice($row, $quote, $before);

                return; // the row keeps its quote: the daily sweep looks again
            }
            $priceRef = $result->priceReference;
        }

        $row->update(['quote' => $quote->toArray(), 'gateway_price_ref' => $priceRef]);
        $this->record($row, 'repriced', 'manager:repriced:'.$row->id, sprintf('Price changed from %s to %s',
            $before !== null ? currencyFormat($before->total, $before->currency) : '—', currencyFormat($quote->total, $quote->currency)));
        if ($before !== null) {
            $this->notifier->amountChanged($row, $before);
        }
    }

    /**
     * The gateway cannot change this subscription's price yet (Razorpay before its first charge). Ask the customer to
     * approve a subscription at the new amount on the same charge date, once per amount; the old one keeps running
     * until they do, and is cancelled when the new one activates.
     */
    private function replaceForPrice(AutoRenewal $row, RenewalQuote $quote, ?RenewalQuote $before): void
    {
        $asked = AutoRenewal::where('replaces_id', $row->id)->get()->contains(fn (AutoRenewal $r): bool => (float) ($r->quote['total'] ?? -1) === $quote->total);
        if ($row->status !== AutoRenewalStatus::Active || $asked || AutoRenewal::where('pending_replacement_order_id', $row->order_id)->exists()) {
            $this->record($row, 'alert', 'manager:reprice-wait:'.$row->id.':'.now()->toDateString(), 'Price change waits for the first charge');

            return;
        }

        $order = Order::findOrFail($row->order_id);
        [$new, $approval] = $this->create($order, User::findOrFail($row->user_id), (string) $row->gateway, $quote,
            (int) $row->current_period_end?->getTimestamp(), null, (int) $row->id, $row->gateway_customer_id);
        if ($before !== null) {
            $this->notifier->amountChanged($new, $before, $approval === null ? null : ($approval->url ?? $this->orderPageUrl($order->id)));
        }
    }

    private function orderPageUrl(int $orderId): string
    {
        return url('my-order/'.$orderId);
    }

    private function liveV2Row(Order $order): AutoRenewal
    {
        $live = AutoRenewal::liveFor($order->id);
        if (! $live instanceof AutoRenewal || ! $live->status?->isLive()) {
            throw new InvalidArgumentException('Auto-renewal is not on for this order.');
        }

        return $live;
    }

    /** @return array<string, int> */
    private function metadata(AutoRenewal $row): array
    {
        return ['order_id' => (int) $row->order_id, 'auto_renewal_id' => (int) $row->id];
    }

    private function productName(int $orderId): string
    {
        return (string) Product::where('id', Order::where('id', $orderId)->value('product'))->value('name');
    }

    private function customerOf(User $user): Customer
    {
        return new Customer(
            name: trim($user->first_name.' '.$user->last_name) ?: null,
            email: $user->email ?: null,
            phone: trim($user->mobile_code.$user->mobile) ?: null,
            line1: $user->address ?: null,
            city: $user->town ?: null,
            state: $user->state ?: null,
            postalCode: $user->zip ?: null,
            country: $user->country ?: null,
        );
    }

    /**
     * What both order pages show about auto-renewal.
     *
     * @return array<string, mixed>
     */
    public function summary(Order $order): array
    {
        $row = AutoRenewal::where('order_id', $order->id)
            ->whereIn('status', self::LIVE_OR_SETUP)->whereNull('replaces_id')->latest('id')->first()
            ?? AutoRenewal::liveFor($order->id)
            ?? AutoRenewal::where('pending_replacement_order_id', $order->id)->first(); // plan change awaiting approval

        if (! $row instanceof AutoRenewal || $row->status === null) {
            return ['state' => 'inactive', 'state_label' => null, 'gateway' => null, 'next_charge_at' => null,
                'next_charge_amount' => null, 'payment_method_label' => null, 'action_url' => null, 'status_reason' => null,
                'pending_replacement' => false, 'can_change_payment_method' => false];
        }

        $quote = $row->quote !== null ? RenewalQuote::fromArray($row->quote) : null;

        return [
            'state' => $row->status->value,
            'state_label' => $row->status->label(),
            'gateway' => $row->gateway,
            'next_charge_at' => $row->current_period_end?->format('Y-m-d'),
            'next_charge_amount' => $quote !== null ? currencyFormat($quote->total, $quote->currency) : null,
            'payment_method_label' => $row->payment_method_label,
            'action_url' => $row->action_url,
            'status_reason' => $row->status_reason,
            'pending_replacement' => AutoRenewal::where('order_id', $order->id)->where('pending_replacement_order_id', $order->id)->exists(),
            'can_change_payment_method' => $row->status->isLive(),
        ];
    }

    /** Turn auto-renewal off for an order. $notify false: the caller sends its own email (order or account closed). */
    public function disable(Order $order, string $reason, bool $notify = true): void
    {
        $rows = AutoRenewal::where('order_id', $order->id)->whereIn('status', self::LIVE_OR_SETUP)->get();
        foreach ($rows as $row) {
            $this->cancel($row, $reason, notify: $notify);
        }
    }

    /** Cancel at the gateway (best effort), then locally; the customer is told. */
    public function cancel(AutoRenewal $row, string $reason, bool $atGateway = true, bool $notify = true): void
    {
        if ($row->status === AutoRenewalStatus::Cancelled) {
            return;
        }

        $gatewayError = null;
        if ($atGateway && (string) $row->gateway_subscription_id !== '') {
            try {
                $this->gateways->cancelSubscription(ucfirst((string) $row->gateway), (string) $row->gateway_subscription_id);
            } catch (Throwable $e) {
                $gatewayError = $e->getMessage();
                Log::error('Auto-renewal cancel at gateway failed', ['row' => $row->id, 'error' => $gatewayError]);
            }
        }

        $from = $row->status;
        DB::transaction(function () use ($row, $reason, $gatewayError): void {
            $row->update(['status' => AutoRenewalStatus::Cancelled, 'cancel_reason' => $reason, 'cancelled_at' => now()]);
            $this->record($row, 'cancelled', 'manager:cancel:'.$row->id, "Turned off: {$reason}");
            if ($gatewayError !== null) {
                $this->record($row, 'alert', 'manager:cancel-failed:'.$row->id, mb_substr('Gateway cancel failed: '.$gatewayError, 0, 255));
            }
            $row->mirrorToSubscription();
        });

        $sub = Subscription::where('order_id', $row->order_id)->first();
        try {
            $sub && $this->dates->syncLicense($sub);
        } catch (Throwable $e) {
            Log::error('License sync after auto-renewal cancel failed', ['row' => $row->id, 'error' => $e->getMessage()]);
        }
        if ($gatewayError !== null) {
            $this->notifier->admin($row, 'Auto-renewal could not be cancelled at the gateway',
                "Cancel subscription {$row->gateway_subscription_id} in the {$row->gateway} dashboard, or it may still charge the customer. Error: {$gatewayError}");
        }
        if ($notify) {
            $this->notifier->stateChanged($row, $from);
        }
    }

    /** The admin switched a gateway's auto-renewal off: cancel its v2 rows. */
    public function disableGateway(string $gateway): int
    {
        $rows = AutoRenewal::where('gateway', strtolower($gateway))->whereIn('status', self::LIVE_OR_SETUP)->get();
        foreach ($rows as $row) {
            $this->cancel($row, 'gateway_disabled');
        }

        return $rows->count();
    }

    private function record(AutoRenewal $row, string $type, string $chargeKey, string $reason): void
    {
        AutoRenewalEvent::firstOrCreate(['gateway' => (string) $row->gateway, 'charge_key' => $chargeKey.':'.now()->timestamp], [
            'auto_renewal_id' => $row->id, 'type' => $type, 'reason' => mb_substr($reason, 0, 255), 'source' => 'manager', 'created_at' => now(),
        ]);
    }
}
