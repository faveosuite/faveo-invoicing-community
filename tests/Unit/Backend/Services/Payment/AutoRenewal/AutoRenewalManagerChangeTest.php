<?php

namespace Tests\Unit\Backend\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\SubscriptionCapabilities;
use App\Plugins\Payment\Dto\SubscriptionResult;
use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use App\Services\Payment\AutoRenewal\AutoRenewalNotifier;
use App\Services\Payment\AutoRenewal\RenewalQuote;
use App\Services\Payment\AutoRenewal\RenewalReconciler;
use App\User;
use Mockery;
use Tests\Concerns\BuildsAutoRenewalOrders;
use Tests\DBTestCase;
use Tests\Fakes\FakeSubscriptionGateway;

class AutoRenewalManagerChangeTest extends DBTestCase
{
    use BuildsAutoRenewalOrders;

    private FakeSubscriptionGateway $stripe;

    private \Mockery\MockInterface $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offerAutoRenewal();
        $this->stripe = FakeSubscriptionGateway::install('Stripe');
        $this->notifier = Mockery::spy(AutoRenewalNotifier::class);
        $this->app->instance(AutoRenewalNotifier::class, $this->notifier);
    }

    private function manager(): AutoRenewalManager
    {
        return resolve(AutoRenewalManager::class);
    }

    private function razorpay(): FakeSubscriptionGateway
    {
        return FakeSubscriptionGateway::install('Razorpay', new SubscriptionCapabilities([1, 3, 6, 12], 400, 15, false, true));
    }

    private function owner(Order $order): User
    {
        return User::findOrFail($order->client);
    }

    private function liveRow(Order $order, string $gateway = 'stripe', array $extra = []): AutoRenewal
    {
        $row = $this->autoRenewalRow($order, 'active', $gateway, $extra + ['gateway_customer_id' => 'cus_1', 'current_period_end' => now()->addDays(20)->startOfSecond()]);
        $row->mirrorToSubscription();

        return $row;
    }

    private function replacementOf(AutoRenewal $row): AutoRenewal
    {
        return AutoRenewal::where('replaces_id', $row->id)->firstOrFail();
    }

    public function test_in_place_change_keeps_row_and_date(): void
    {
        $order = $this->renewableOrder();
        $row = $this->liveRow($order);
        $date = $row->current_period_end?->getTimestamp();

        $approval = $this->manager()->startPaymentMethodChange($order, $this->owner($order));
        $this->assertSame('seti_change', $approval?->reference);
        $this->assertSame('cus_1', $this->stripe->callsTo('startPaymentMethodChange')[0][0]);

        $changed = $this->manager()->completePaymentMethodChange($order, 'seti_change');

        $this->assertSame($row->id, $changed->id);
        $this->assertSame('pm_new', $changed->gateway_payment_method_id);
        $this->assertSame('Visa ending 4242', $changed->payment_method_label);
        $this->assertSame($date, $changed->fresh()->current_period_end?->getTimestamp());
        $this->assertSame((string) $row->gateway_subscription_id, $this->stripe->callsTo('completePaymentMethodChange')[0][1]);
        $this->assertTrue(AutoRenewalEvent::where('auto_renewal_id', $row->id)->where('type', 'payment_method_changed')->exists());
        $this->assertSame(0, AutoRenewal::where('order_id', $order->id)->where('id', '!=', $row->id)->count());
    }

    public function test_change_without_in_place_support_creates_replacement_with_same_charge_date(): void
    {
        $razorpay = $this->razorpay();
        $order = $this->renewableOrder();
        $row = $this->liveRow($order, 'razorpay');

        $this->assertNotNull($this->manager()->startPaymentMethodChange($order, $this->owner($order)));

        $new = $this->replacementOf($row);
        $this->assertSame(AutoRenewalStatus::SettingUp, $new->status);
        $this->assertSame($row->current_period_end?->getTimestamp(), $razorpay->callsTo('createSubscription')[0][0]->firstChargeAt);
        $this->assertSame(AutoRenewalStatus::Active, $row->fresh()->status);
    }

    public function test_past_due_razorpay_customer_can_change_payment_method(): void
    {
        // The payment-failed email sends them here, after expiry: the 2-day rule for turning it on must not block it.
        $razorpay = $this->razorpay();
        $order = $this->renewableOrder(expiry: now()->subDay());
        $row = $this->liveRow($order, 'razorpay', ['status' => 'past_due', 'current_period_end' => now()->subDay()->startOfSecond()]);

        $this->assertNotNull($this->manager()->startPaymentMethodChange($order, $this->owner($order)));

        $this->assertSame(AutoRenewalStatus::SettingUp, $this->replacementOf($row)->status);
        $this->assertCount(1, $razorpay->callsTo('createSubscription'));
    }

    public function test_card_change_drops_an_abandoned_gateway_switch(): void
    {
        $this->razorpay();
        $order = $this->renewableOrder();
        $row = $this->liveRow($order);
        $this->manager()->startPaymentMethodChange($order, $this->owner($order), 'razorpay');
        $abandoned = $this->replacementOf($row);

        $this->manager()->startPaymentMethodChange($order, $this->owner($order));
        $changed = $this->manager()->completePaymentMethodChange($order, 'seti_change');

        $this->assertSame([$row->id, 'pm_new'], [$changed->id, $changed->gateway_payment_method_id]);
        $this->assertSame(AutoRenewalStatus::Cancelled, $abandoned->fresh()->status);
    }

    public function test_old_row_cancelled_only_after_replacement_is_active(): void
    {
        $razorpay = $this->razorpay();
        $order = $this->renewableOrder();
        $row = $this->liveRow($order, 'razorpay');
        $this->manager()->startPaymentMethodChange($order, $this->owner($order));
        $new = $this->replacementOf($row);
        $this->assertSame(AutoRenewalStatus::Active, $row->fresh()->status);

        $razorpay->snapshots[(string) $new->gateway_subscription_id] = new SubscriptionSnapshot((string) $new->gateway_subscription_id, 'active', $row->current_period_end?->getTimestamp());
        $this->manager()->completePaymentMethodChange($order, 'ignored');

        $this->assertSame(AutoRenewalStatus::Active, $new->fresh()->status);
        $this->assertSame(AutoRenewalStatus::Cancelled, $row->fresh()->status);
        $this->assertSame('replaced', $row->fresh()->cancel_reason);
        $this->assertSame([(string) $row->gateway_subscription_id], array_column($razorpay->callsTo('cancelSubscription'), 0));
    }

    public function test_abandoned_replacement_leaves_old_row_live(): void
    {
        $this->razorpay();
        $order = $this->renewableOrder();
        $row = $this->liveRow($order, 'razorpay');
        $this->manager()->startPaymentMethodChange($order, $this->owner($order));
        $new = $this->replacementOf($row);

        $this->travel(8)->days();
        resolve(RenewalReconciler::class)->run();

        $this->assertSame(AutoRenewalStatus::Cancelled, $new->fresh()->status);
        $this->assertSame(AutoRenewalStatus::Active, $row->fresh()->status);
        $sub = Subscription::where('order_id', $order->id)->first();
        $this->assertSame(1, (int) $sub->is_subscribed);
    }

    public function test_plan_change_on_stripe_replaces_immediately(): void
    {
        $old = $this->renewableOrder();
        $row = $this->liveRow($old);
        $this->stripe->snapshots[(string) $row->gateway_subscription_id] = new SubscriptionSnapshot((string) $row->gateway_subscription_id, 'active', null, paymentMethodId: 'pm_old');
        $new = $this->renewableOrder(user: $this->owner($old), expiry: now()->addYear());
        $this->stripe->createResults = [new SubscriptionResult('Stripe', 'sub_new', 'trialing', [], null, now()->addYear()->getTimestamp(), 'cus_1', 'price_1')];

        $this->manager()->replaceForPlanChange($old, $new);

        $request = $this->stripe->callsTo('createSubscription')[0][0];
        $this->assertSame('pm_old', $request->paymentMethodReference);
        $this->assertSame('cus_1', $request->customerReference);
        $this->assertSame((int) AutoRenewalManager::expiry(Subscription::where('order_id', $new->id)->first())?->getTimestamp(), $request->firstChargeAt);
        $this->assertSame(AutoRenewalStatus::Active, AutoRenewal::liveFor($new->id)?->status);
        $this->assertSame('replaced', $row->fresh()->cancel_reason);
    }

    public function test_plan_change_to_ineligible_plan_cancels_and_emails(): void
    {
        $old = $this->renewableOrder();
        $row = $this->liveRow($old);
        $new = $this->renewableOrder(days: 45, user: $this->owner($old));

        $this->manager()->replaceForPlanChange($old, $new);

        $this->assertSame(AutoRenewalStatus::Cancelled, $row->fresh()->status);
        $this->notifier->shouldHaveReceived('notStarted')->with(Mockery::on(fn ($o) => $o->id === $new->id), "This plan's length can't renew automatically.")->once();
        $this->assertSame([], $this->stripe->callsTo('createSubscription'));
    }

    public function test_plan_change_replacement_refused_by_gateway_stops_the_retired_orders_billing(): void
    {
        $old = $this->renewableOrder();
        $row = $this->liveRow($old, extra: ['gateway_subscription_id' => null, 'gateway_payment_method_id' => 'pm_old']);
        $new = $this->renewableOrder(user: $this->owner($old), expiry: now()->addYear());
        $this->stripe->failNext = new \App\Plugins\Payment\Exceptions\PaymentException('card declined');

        $this->manager()->replaceForPlanChange($old, $new);

        $this->assertNull(AutoRenewal::liveFor($new->id));
        $this->assertSame([AutoRenewalStatus::Cancelled, 'replaced'], [$row->fresh()->status, $row->fresh()->cancel_reason]);
        $this->notifier->shouldHaveReceived('notStarted')->once();
        $this->notifier->shouldHaveReceived('admin')->once();
    }

    public function test_abandoned_plan_change_replacement_closes_the_terminated_orders_row(): void
    {
        $this->razorpay();
        $old = $this->renewableOrder();
        $row = $this->liveRow($old, 'razorpay');
        $new = $this->renewableOrder(user: $this->owner($old), expiry: now()->addYear());
        $this->manager()->replaceForPlanChange($old, $new);
        $this->notifier->shouldHaveReceived('finishSetup')->once();
        $old->update(['order_status' => 'Terminated']);

        $this->travelTo(now()->addDays(8)->setTime(3, 0));
        resolve(RenewalReconciler::class)->run();

        $this->assertSame(AutoRenewalStatus::Cancelled, $this->replacementOf($row)->status);
        $this->assertSame('order_closed', $row->fresh()->cancel_reason);
    }

    public function test_new_order_shows_and_resumes_the_pending_plan_change(): void
    {
        $razorpay = $this->razorpay();
        $old = $this->renewableOrder();
        $row = $this->liveRow($old, 'razorpay');
        $new = $this->renewableOrder(user: $this->owner($old), expiry: now()->addYear());
        $this->manager()->replaceForPlanChange($old, $new);
        $pending = $this->replacementOf($row);
        $razorpay->snapshots[(string) $pending->gateway_subscription_id] = new SubscriptionSnapshot((string) $pending->gateway_subscription_id, 'created', null);

        // The "finish setup" email links to the new order: it must show the setup, and Turn on must resume it.
        $this->assertSame('setting_up', $this->manager()->summary($new)['state']);
        $this->manager()->enable($new, $this->owner($new), 'razorpay');

        $this->assertCount(1, $razorpay->callsTo('createSubscription'));
        $this->assertSame(AutoRenewalStatus::SettingUp, $pending->fresh()->status);
    }

    private function syncedRow(Order $order): AutoRenewal
    {
        $sub = Subscription::where('order_id', $order->id)->firstOrFail();
        $quote = RenewalQuote::for($order, Plan::findOrFail($sub->plan_id), $this->owner($order), 'stripe');

        return $this->liveRow($order, 'stripe', ['quote' => $quote?->toArray()]);
    }

    public function test_reprice_only_when_total_changed(): void
    {
        $order = $this->renewableOrder();
        $row = $this->syncedRow($order);

        $this->manager()->reprice($row);
        $this->assertSame([], $this->stripe->callsTo('updateSubscriptionPrice'));

        PlanPrice::where('plan_id', Subscription::where('order_id', $order->id)->value('plan_id'))->update(['renew_price' => 2000]);
        $this->manager()->reprice($row->fresh());

        $calls = $this->stripe->callsTo('updateSubscriptionPrice');
        $this->assertCount(1, $calls);
        $row->refresh();
        $this->assertSame((int) round($row->quote['total'] * 100), $calls[0][1]->amountMinor);
        $this->assertGreaterThan(2000, (float) $row->quote['total'] + 0.001);
        $this->assertTrue(AutoRenewalEvent::where('auto_renewal_id', $row->id)->where('type', 'repriced')->exists());
    }

    public function test_amount_change_emails_the_customer_old_and_new_amount(): void
    {
        $order = $this->renewableOrder();
        $row = $this->syncedRow($order);
        $old = (float) $row->quote['total'];
        PlanPrice::where('plan_id', Subscription::where('order_id', $order->id)->value('plan_id'))->update(['renew_price' => 2000]);

        $this->manager()->reprice($row->fresh());

        $this->notifier->shouldHaveReceived('amountChanged')->with(Mockery::on(fn ($r) => $r->id === $row->id),
            Mockery::on(fn ($q) => $q->total === $old))->once();
    }

    public function test_price_the_gateway_cannot_change_yet_is_replaced_once_with_approval(): void
    {
        $razorpay = $this->razorpay();
        $razorpay->priceChangeWaits = true; // Razorpay before the first charge
        $order = $this->renewableOrder();
        $row = $this->syncedRow($order)->forceFill(['gateway' => 'razorpay']);
        $row->save();
        PlanPrice::where('plan_id', Subscription::where('order_id', $order->id)->value('plan_id'))->update(['renew_price' => 2000]);

        $this->manager()->reprice($row->fresh());
        $this->manager()->reprice($row->fresh()); // the next night: still waiting, no second subscription

        $new = $this->replacementOf($row);
        $this->assertSame(AutoRenewalStatus::SettingUp, $new->status);
        $this->assertSame($row->current_period_end?->getTimestamp(), $new->current_period_end?->getTimestamp());
        $this->assertGreaterThan((float) $row->quote['total'], (float) $new->quote['total']);
        $this->assertCount(1, $razorpay->callsTo('createSubscription'));
        $this->assertSame(AutoRenewalStatus::Active, $row->fresh()->status);
        $this->notifier->shouldHaveReceived('amountChanged')->with(Mockery::on(fn ($r) => $r->id === $new->id), Mockery::any(), Mockery::type('string'))->once();
    }

    public function test_unapproved_price_replacement_is_dropped_quietly_and_not_asked_again(): void
    {
        $razorpay = $this->razorpay();
        $razorpay->priceChangeWaits = true;
        $order = $this->renewableOrder(expiry: now()->addMonths(2));
        $row = $this->syncedRow($order)->forceFill(['gateway' => 'razorpay', 'current_period_end' => now()->addMonths(2)]);
        $row->save();
        PlanPrice::where('plan_id', Subscription::where('order_id', $order->id)->value('plan_id'))->update(['renew_price' => 2000]);
        $this->manager()->reprice($row->fresh());
        $new = $this->replacementOf($row);

        $this->travel(8)->days();
        resolve(RenewalReconciler::class)->run();
        $this->manager()->reprice($row->fresh());

        $this->assertSame(AutoRenewalStatus::Cancelled, $new->fresh()->status);
        $this->assertSame(AutoRenewalStatus::Active, $row->fresh()->status); // still on, at the old amount
        $this->notifier->shouldNotHaveReceived('stateChanged', [Mockery::on(fn ($r) => $r->id === $new->id), Mockery::any()]);
        $this->assertCount(1, $razorpay->callsTo('createSubscription'));
    }

    public function test_missing_price_keeps_auto_renewal_and_tells_the_admin(): void
    {
        // A plan with no price in the customer's currency is a setup gap to fix, not the customer's choice to stop.
        $order = $this->renewableOrder();
        $row = $this->syncedRow($order);
        PlanPrice::where('plan_id', Subscription::where('order_id', $order->id)->value('plan_id'))->delete();

        $this->manager()->reprice($row);

        $this->assertSame(AutoRenewalStatus::Active, $row->fresh()->status);
        $this->assertSame([], $this->stripe->callsTo('cancelSubscription'));
        $this->notifier->shouldHaveReceived('admin')->with(Mockery::on(fn ($r) => $r->id === $row->id), 'Auto-renewal price could not be worked out', Mockery::type('string'))->once();
    }

    public function test_zero_price_cancels(): void
    {
        $order = $this->renewableOrder();
        $row = $this->syncedRow($order);
        PlanPrice::where('plan_id', Subscription::where('order_id', $order->id)->value('plan_id'))->update(['renew_price' => 0]);

        $this->manager()->reprice($row);

        $this->assertSame('price_zero', $row->fresh()->cancel_reason);
    }
}
