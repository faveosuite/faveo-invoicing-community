<?php

namespace App\Services\Payment;

use App\ApiKey;
use App\Auto_renewal;
use App\Console\Commands\RenewalCron;
use App\Http\Controllers\Common\PhpMailController;
use App\Http\Controllers\Common\SettingsController;
use App\Http\Controllers\RazorpayController;
use App\Http\Controllers\Subscription\SubscriptionController;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Traits\TaxCalculation;
use App\User;
use DB;
use Exception;
use Illuminate\Database\QueryException;
use Logger;
use Throwable;

/**
 * Turns a saved, reusable payment reference into an active auto-renewal:
 * records it (Auto_renewal) and flips the order's Subscription auto-renew
 * flag on. For Razorpay, also creates the real gateway subscription right
 * away (it can't save a card for later off-session use the way Stripe can,
 * so the mandate has to be set up — and the customer asked to authorize it —
 * immediately rather than waiting for {@see RenewalCron}
 * to notice the subscription nearing expiry, which can otherwise be months
 * away). For Stripe, the card is already saved from this charge, so
 * RenewalCron creating the gateway subscription near expiry is enough.
 *
 * No Auth::user() dependency, since this runs from both an authenticated
 * request (the post-purchase "enable auto-renewal" flow) and an
 * unauthenticated one (a purchase confirmed via gateway webhook).
 */
class AutoRenewalActivationService
{
    use TaxCalculation;

    private const PAYMENT_LOG_NOTE = 'Payment method updated';

    /**
     * Gateways a customer in $country can turn auto-renewal on with: switched on for
     * auto-renewal in settings and active for their currency. The order page offers
     * these, and OrderPolicy::enableAutoRenew allows only these.
     *
     * @return list<string>
     */
    public static function gatewaysFor(string $country): array
    {
        $active = SettingsController::checkPaymentGateway(getCurrencyForClient($country));
        $active = array_map(strtolower(...), $active);

        return array_values(array_filter(
            ['Stripe', 'Razorpay'],
            fn (string $gateway): bool => StatusSetting::autoRenewalEnabledFor(strtolower($gateway)) && in_array(strtolower($gateway), $active, strict: true)
        ));
    }

    /**
     * Idempotent — a repeat call for the same order + gateway (e.g. both the
     * redirect-confirm and the webhook reaching this for one purchase) is a
     * no-op, so it's safe to call from more than one place.
     */
    public function activate(Order $order, User $user, string $gateway, string $paymentReference): void
    {
        if (! $this->claimActivation($order, $gateway, $user, $paymentReference)) {
            return;
        }

        // A subscription belongs to exactly one gateway at a time — force the
        // OTHER gateway's column back to '0' here. Otherwise a customer who
        // starts (or abandons mid-authorization) one gateway and later
        // activates the other is left with both columns non-zero, and
        // Subscription::autoRenewState() (which takes the max of the two)
        // reports the stale, abandoned gateway's status instead of this one.
        $gatewayColumn = $gateway === 'razorpay' ? 'rzp_subscription' : 'autoRenew_status';
        $otherGatewayColumn = $gateway === 'razorpay' ? 'autoRenew_status' : 'rzp_subscription';

        try {
            // For Razorpay the status only sticks once Razorpay accepts the subscription: if it
            // refuses (e.g. a currency the account can't bill recurring), the update rolls back.
            DB::transaction(function () use ($order, $user, $gateway, $gatewayColumn, $otherGatewayColumn): void {
                Subscription::where('order_id', $order->id)->update([
                    'is_subscribed' => '1',
                    $gatewayColumn => '1',
                    $otherGatewayColumn => '0',
                ]);

                if ($gateway === 'razorpay') {
                    $this->createRazorpaySubscriptionNow($order, $user);
                }
            });
        } catch (Throwable $throwable) {
            if ($gateway !== 'razorpay') {
                throw $throwable;
            }

            // Free the claim, or a later retry would be ignored as "already activated".
            Auto_renewal::where('order_id', $order->id)->where('payment_method', $gateway)->delete();
            Logger::exception(new Exception('Razorpay auto-renewal not set up for order '.$order->number.': '.$throwable->getMessage(), 0, $throwable));
            new PhpMailController()->payment_log(
                $user->email, $gateway, 'failed', $order->number, $throwable->getMessage(), 0, self::PAYMENT_LOG_NOTE
            );

            return;
        }

        new PhpMailController()->payment_log(
            $user->email, $gateway, 'success', $order->number, exception: null, amount: 0, payment_type: self::PAYMENT_LOG_NOTE
        );
    }

    /**
     * The counterpart to {@see activate()} — turns auto-renewal off locally,
     * and only cancels the live gateway subscription when the caller
     * confirms that's actually warranted.
     *
     * $cancelAtGateway must be false when called from a gateway-webhook
     * failure handler for a state the gateway itself still considers
     * recoverable (Razorpay's `halted` can return to `active` if the
     * customer updates their card — Razorpay owns that recovery, and
     * cancelling here would throw it away permanently). It should stay true
     * for an explicit user/admin "disable auto-renewal" action, and for a
     * gateway event that's already terminal on the gateway's own side
     * (Stripe's `customer.subscription.deleted` has nothing left to cancel,
     * so the call below is a safe no-op for it either way).
     *
     * $clearSubscribeId must be false for that same recoverable-halt case —
     * SubscriptionWebhookService::fulfillRenewal() matches an incoming
     * `subscription.charged` webhook by looking up this exact subscribe_id;
     * wiping it here would make a real, later gateway-side recovery
     * invisible to us (the charge would happen, but we'd never see it).
     */
    public function deactivate(Subscription $subscription, bool $cancelAtGateway, bool $clearSubscribeId = true): void
    {
        if ($cancelAtGateway && $subscription->is_subscribed && $subscription->subscribe_id) {
            $gateway = $subscription->rzp_subscription ? 'Razorpay' : 'Stripe';
            try {
                resolve(SubscriptionService::class)->cancelSubscription($gateway, (string) $subscription->subscribe_id);
            } catch (Throwable $throwable) {
                // Already cancelled/expired at the gateway — fine, still reset local state below.
                Logger::exception($throwable);
            }
        }

        // Without this, activate()'s own claimActivation() (keyed on an
        // Auto_renewal row existing for this order+gateway) would silently
        // no-op forever on any future re-enable attempt.
        Auto_renewal::where('order_id', $subscription->order_id)->delete();

        // Query-builder update, not $subscription->update() — subscribe_id and
        // rzp_subscription aren't in Subscription::$fillable, so a model-instance
        // update() would silently drop them and this reset would never happen.
        Subscription::where('id', $subscription->id)->update([
            'is_subscribed' => 0,
            'autoRenew_status' => 0,
            'rzp_subscription' => 0,
            ...($clearSubscribeId ? ['subscribe_id' => ''] : []),
        ]);
    }

    /**
     * Throws when Razorpay refuses — {@see activate()} then rolls the status back and logs it,
     * so a failure here still never fails the purchase itself.
     */
    private function createRazorpaySubscriptionNow(Order $order, User $user): void
    {
        $context = $this->resolveSubscriptionContext($order);
        if (! $context) {
            return;
        }

        ['subscription' => $subscription, 'plan' => $plan, 'product' => $product, 'invoice' => $invoice] = $context;

        ['unitCost' => $unitCost, 'currency' => $currency] = $this->razorpayRecurringUnitCost($subscription, $plan, $order, $user);

        resolve(SubscriptionController::class)->handleRazorpaySubscription(
            $unitCost, $plan, $product, $invoice, $currency,
            $subscription, $user, $order, $subscription->update_ends_at,
            immediate: true,
        );
    }

    /**
     * Creates a fresh Razorpay Subscription every time — always, no reuse —
     * so the browser can open Razorpay's Checkout widget directly against it
     * and the customer authorizes in one step, in the same popup, instead of
     * a separate verification charge followed by an emailed link to a second
     * page.
     *
     * Deliberately not reused across repeat calls (e.g. a page reload before
     * authorizing): an earlier version tried to reuse an existing
     * not-yet-authorized subscription, which turned out unsafe twice over —
     * once it handed back a subscription Razorpay had already cancelled
     * (a webhook-driven halt or a disable racing this call), and once it kept
     * handing back a subscription whose price had gone stale after a pricing
     * fix landed, since the amount is fixed into the Razorpay Plan at
     * creation and never rechecked. A handful of unused, never-authorized
     * "created" subscriptions left behind on Razorpay's side is a
     * pending-outcome-only side effect (nothing charges from them) — a much
     * cheaper cost than showing a customer a stale or dead price.
     *
     * @return array{subscription_id: string, key: string}
     *
     * @throws Exception
     */
    public function prepareRazorpaySubscriptionForAuthorization(Order $order, User $user): array
    {
        $context = $this->resolveSubscriptionContext($order);
        if (! $context) {
            throw new Exception(__('message.something_went_wrong'));
        }

        ['subscription' => $subscription, 'plan' => $plan, 'product' => $product, 'invoice' => $invoice] = $context;

        ['unitCost' => $unitCost, 'currency' => $currency] = $this->razorpayRecurringUnitCost($subscription, $plan, $order, $user);

        $response = resolve(RazorpayController::class)->handleRzpAutoPay(
            $unitCost, $plan->days, $product->name, $invoice, $currency,
            $subscription, $user, $order, $subscription->update_ends_at, $product,
            immediate: true,
        );

        Subscription::where('id', $subscription->id)->update([
            'subscribe_id' => $response->id,
            'rzp_subscription' => '2',
        ]);

        return [
            'subscription_id' => (string) $response->id,
            'key' => (string) (ApiKey::find(1)->rzp_key ?? ''),
        ];
    }

    /**
     * Records the authorization this subscription just confirmed synchronously
     * (via the Checkout popup) — goes straight to fully active, skipping the
     * "pending, waiting on the customer" state entirely since authorization is
     * already done by the time this is called.
     */
    public function activateConfirmedRazorpaySubscription(Order $order, User $user, string $paymentReference): void
    {
        if ($this->claimActivation($order, 'razorpay', $user, $paymentReference)) {
            new PhpMailController()->payment_log(
                $user->email, 'razorpay', 'success', $order->number, exception: null, amount: 0, payment_type: self::PAYMENT_LOG_NOTE
            );
        }

        Subscription::where('order_id', $order->id)->update([
            'is_subscribed' => '1',
            'rzp_subscription' => '3',
        ]);
    }

    /**
     * Atomically claims the Auto_renewal row for this order+gateway via the
     * DB's own unique constraint (auto_renewals_order_gateway_unique) —
     * a plain exists()-then-create() has a real race window: two
     * near-simultaneous triggers for the same order+gateway (a redirect-
     * confirm racing a webhook) could both pass the exists() check before
     * either insert landed, producing duplicate rows and, for Razorpay, two
     * real gateway subscriptions from one purchase. This actually happened in
     * production (duplicate rows found there) before the constraint existed.
     * Returns true only if THIS call created the row — false if it already
     * existed, or if it lost the race to a concurrent call.
     */
    private function claimActivation(Order $order, string $gateway, User $user, string $paymentReference): bool
    {
        try {
            $autoRenewal = Auto_renewal::firstOrCreate(
                ['order_id' => $order->id, 'payment_method' => $gateway],
                ['user_id' => $user->id, 'customer_id' => $paymentReference, 'payment_intent_id' => $paymentReference]
            );
        } catch (QueryException $queryException) {
            return false;
        }

        return $autoRenewal->wasRecentlyCreated;
    }

    /**
     * The Razorpay Plan resource created here fixes the amount charged on
     * every future automatic renewal — it must match, in full, what
     * {@see RenewalCron} would actually charge: base
     * renewal price, PLUS the gateway's processing fee, PLUS tax — exactly
     * the same three steps {@see SubscriptionController::processSubscriptionRenewal()}
     * applies before generating a renewal invoice. Skipping either the fee
     * or the tax here would under-charge every future auto-renewal forever
     * (and mismatch what a manually-renewed invoice for the same order would
     * total). No invoice is created here, unlike the cron — nothing is due
     * yet at enable time, so this only needs the *total*, computed the same
     * way, not an actual pending invoice sitting unpaid for months.
     *
     * @return array{unitCost: float, currency: string}
     */
    private function razorpayRecurringUnitCost(Subscription $subscription, Plan $plan, Order $order, User $user): array
    {
        $planDetails = userCurrencyAndPrice($user->id, $plan);
        $cost = resolve(SubscriptionController::class)->calculateRenewalCost($subscription, $planDetails, $order);
        $cost = ProcessingFee::addTo($cost, 'razorpay');

        $tax = $this->calculateTax($subscription->product_id, $user->state ?? '', $user->country ?? '');
        $cost = rounding($this->calculateTotal((string) $tax['value'], $cost));

        return [
            'unitCost' => calculateUnitCost($planDetails['currency'], $cost),
            'currency' => $planDetails['currency'],
        ];
    }

    /**
     * @return array{subscription: Subscription, plan: Plan, product: Product, invoice: Invoice}|null
     */
    private function resolveSubscriptionContext(Order $order): ?array
    {
        $subscription = Subscription::where('order_id', $order->id)->first();
        $plan = $subscription ? Plan::find($subscription->plan_id) : null;
        $product = $subscription ? Product::find($subscription->product_id) : null;
        $invoice = $order->planInvoices()->latest('invoices.id')->first();

        if (! $subscription || ! $plan || ! $product || ! $invoice) {
            return null;
        }

        return compact('subscription', 'plan', 'product', 'invoice');
    }
}
