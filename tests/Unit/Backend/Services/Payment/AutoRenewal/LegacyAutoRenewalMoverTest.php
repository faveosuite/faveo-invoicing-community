<?php

namespace Tests\Unit\Backend\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\SubscriptionCapabilities;
use App\Plugins\Payment\Dto\SubscriptionResult;
use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use App\Services\Payment\AutoRenewal\AutoRenewalNotifier;
use App\Services\Payment\AutoRenewal\LegacyAutoRenewalMover;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\BuildsAutoRenewalOrders;
use Tests\DBTestCase;
use Tests\Fakes\FakeSubscriptionGateway;

/** The v4.0.2.8 update moves every old-engine auto-renewal to the new engine or turns it off; nothing is left for later. */
class LegacyAutoRenewalMoverTest extends DBTestCase
{
    use BuildsAutoRenewalOrders;

    private FakeSubscriptionGateway $stripe;

    private \Mockery\MockInterface $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasColumn('auto_renewals', 'payment_method')) {
            $this->markTestSkipped('The old auto-renewal columns are already dropped on this database.');
        }
        $this->offerAutoRenewal();
        $this->stripe = FakeSubscriptionGateway::install('Stripe');
        $this->notifier = Mockery::spy(AutoRenewalNotifier::class);
        $this->app->instance(AutoRenewalNotifier::class, $this->notifier);
        DB::table('subscriptions')->update(['autoRenew_status' => '0', 'rzp_subscription' => '0']); // only this test's orders
    }

    /** An old-engine auto-renewal as production has it: a row with payment_method set and no status. */
    private function legacy(string $code, ?Order $order = null, ?string $subId = null, string $gateway = 'stripe'): Order
    {
        $order ??= $this->renewableOrder();
        $column = $gateway === 'stripe' ? 'autoRenew_status' : 'rzp_subscription';
        DB::table('subscriptions')->where('order_id', $order->id)->update(['is_subscribed' => 1, $column => $code, 'subscribe_id' => (string) $subId]);
        AutoRenewal::create(['order_id' => $order->id, 'user_id' => $order->client, 'payment_method' => $gateway, 'gateway' => $gateway,
            'customer_id' => 'cus_legacy', 'payment_intent_id' => $gateway === 'stripe' ? 'pi_legacy' : null]);

        return $order;
    }

    private function row(Order $order): ?AutoRenewal
    {
        return AutoRenewal::where('order_id', $order->id)->whereNull('payment_method')->latest('id')->first();
    }

    private function snapshot(string $id, int $periodEnd): void
    {
        $this->stripe->snapshots[$id] = new SubscriptionSnapshot($id, 'active', $periodEnd, 'Visa •••• 4242', customerReference: 'cus_legacy');
    }

    /** @return list<array{string, string, string, string}> */
    private function move(): array
    {
        return resolve(LegacyAutoRenewalMover::class)->run();
    }

    public function test_status_3_keeps_the_subscription_and_takes_the_gateway_dates(): void
    {
        $order = $this->legacy('3', subId: 'sub_live');
        $updates = \App\Model\Product\Entitlement::firstOrCreate(['code' => 'updates'], ['label' => 'Updates', 'type' => 'date', 'category' => 'Dates', 'is_active' => true]);
        \DB::table('plan_entitlements')->insertOrIgnore(['plan_id' => (int) Subscription::where('order_id', $order->id)->value('plan_id'), 'entitlement_id' => $updates->id, 'value' => json_encode(['ends' => 'subscription'])]); // updates follow the subscription end
        $periodEnd = now()->addDays(40)->startOfSecond();
        $this->snapshot('sub_live', $periodEnd->getTimestamp());

        $report = $this->move();

        $row = $this->row($order);
        $this->assertSame([AutoRenewalStatus::Active, 'sub_live', 'Visa •••• 4242'], [$row?->status, $row->gateway_subscription_id, $row->payment_method_label]);
        $this->assertNotNull($row->quote);
        $this->assertSame($periodEnd->toDateString(), substr((string) Subscription::where('order_id', $order->id)->value('update_ends_at'), 0, 10));
        $this->assertStringContainsString($periodEnd->toDateString(), $report[0][3]);
    }

    public function test_saved_card_gets_a_subscription_charging_at_expiry(): void
    {
        $order = $this->legacy('1');
        $expiry = (int) AutoRenewalManager::expiry(Subscription::where('order_id', $order->id)->first())?->getTimestamp();
        $this->stripe->createResults = [new SubscriptionResult('Stripe', 'sub_new', 'trialing', [], null, $expiry, 'cus_legacy', 'price_1')];

        $this->move();

        $request = $this->stripe->callsTo('createSubscription')[0][0];
        $this->assertSame(['pi_legacy', $expiry], [$request->paymentMethodReference, $request->firstChargeAt]);
        $this->assertSame(AutoRenewalStatus::Active, AutoRenewal::liveFor($order->id)?->status);
        $this->notifier->shouldNotHaveReceived('stateChanged');
    }

    public function test_stuck_stripe_setup_is_cancelled_with_email(): void
    {
        $order = $this->legacy('2', subId: 'sub_stuck');

        $this->move();

        $this->assertSame([AutoRenewalStatus::Cancelled, 'setup_expired'], [$this->row($order)?->status, $this->row($order)->cancel_reason]);
        $this->assertSame(['sub_stuck'], array_column($this->stripe->callsTo('cancelSubscription'), 0));
        $this->notifier->shouldHaveReceived('stateChanged')->once();
    }

    public function test_seven_year_plan_is_turned_off_with_the_reason(): void
    {
        $order = $this->legacy('1', $this->renewableOrder(days: 2555, expiry: now()->addYears(3)));

        $this->move();

        $this->assertSame(AutoRenewalStatus::Cancelled, $this->row($order)?->status);
        $this->assertSame("This plan's length can't renew automatically.", $this->row($order)->status_reason);
        $this->assertSame([], $this->stripe->callsTo('createSubscription'));
        $this->notifier->shouldHaveReceived('stateChanged')->once();
    }

    public function test_expired_order_is_turned_off_and_its_subscription_cancelled_quietly(): void
    {
        // No old code is left after the update to look at it later, and an expired order must not be charged.
        $order = $this->legacy('3', $this->renewableOrder(expiry: now()->subDays(5)), 'sub_expired_live');

        $this->move();

        $this->assertSame(AutoRenewalStatus::Cancelled, $this->row($order)?->status);
        $this->assertSame(['sub_expired_live'], array_column($this->stripe->callsTo('cancelSubscription'), 0));
        $this->notifier->shouldNotHaveReceived('stateChanged');
    }

    public function test_expiry_within_two_days_is_turned_off_asking_to_renew_by_hand(): void
    {
        $order = $this->legacy('1', $this->renewableOrder(expiry: now()->addDay()));

        $this->move();

        $this->assertSame(AutoRenewalStatus::Cancelled, $this->row($order)?->status);
        $this->assertStringContainsString('Renew now', (string) $this->row($order)->status_reason);
        $this->assertSame([], $this->stripe->callsTo('createSubscription'));
        $this->notifier->shouldHaveReceived('stateChanged')->once();
    }

    public function test_no_renewal_price_is_turned_off(): void
    {
        $order = $this->legacy('1', $this->renewableOrder(price: 0));

        $this->move();

        $this->assertSame(AutoRenewalStatus::Cancelled, $this->row($order)?->status);
        $this->notifier->shouldHaveReceived('stateChanged')->once();
    }

    public function test_gateway_error_turns_that_order_off_and_the_rest_continue(): void
    {
        $failing = $this->legacy('3', subId: 'sub_gone');
        $this->stripe->failNext = new PaymentException('No such subscription');
        $fine = $this->legacy('3', subId: 'sub_live');
        $this->snapshot('sub_live', now()->addDays(40)->getTimestamp());

        $report = $this->move();

        $this->assertSame(AutoRenewalStatus::Cancelled, $this->row($failing)?->status);
        $this->assertStringContainsString('turn it on again', (string) $this->row($failing)->status_reason);
        $this->assertStringContainsString('FAILED', $report[0][2]);
        $this->assertSame(AutoRenewalStatus::Active, $this->row($fine)?->status);
    }

    public function test_second_run_skips_moved_orders(): void
    {
        $this->legacy('3', subId: 'sub_live');
        $this->snapshot('sub_live', now()->addDays(40)->getTimestamp());
        $this->move();
        $calls = count($this->stripe->calls);

        $this->assertSame('skip: already moved', $this->move()[0][2]);
        $this->assertSame($calls, count($this->stripe->calls));
    }

    public function test_order_with_rows_for_both_gateways_keeps_the_stripe_one(): void
    {
        $order = $this->legacy('3', subId: 'sub_live');
        $this->snapshot('sub_live', now()->addDays(40)->getTimestamp());
        $other = AutoRenewal::create(['order_id' => $order->id, 'user_id' => $order->client, 'payment_method' => 'razorpay', 'gateway' => 'razorpay', 'created_at' => now()->subYear()]);

        $this->move();

        $this->assertSame(AutoRenewalStatus::Active, $this->row($order)?->status);
        $this->assertSame('replaced', $other->fresh()->cancel_reason);
    }

    public function test_leftover_live_old_rows_stop_looking_live(): void
    {
        $order = $this->renewableOrder();
        $stray = AutoRenewal::create(['order_id' => $order->id, 'user_id' => $order->client, 'payment_method' => 'stripe', 'gateway' => 'stripe', 'status' => 'active']);

        $this->move();

        $this->assertSame(AutoRenewalStatus::Cancelled, $stray->fresh()->status);
    }

    public function test_razorpay_states(): void
    {
        $razorpay = FakeSubscriptionGateway::install('Razorpay', new SubscriptionCapabilities([1, 3, 6, 12], 400, 15, false, true));
        $active = $this->legacy('3', subId: 'sub_R3', gateway: 'razorpay');
        $razorpay->snapshots['sub_R3'] = new SubscriptionSnapshot('sub_R3', 'active', now()->addDays(30)->getTimestamp());
        $waiting = $this->legacy('2', subId: 'sub_R2', gateway: 'razorpay');
        $cardOnly = $this->legacy('1', gateway: 'razorpay');

        $this->move();

        $this->assertSame(AutoRenewalStatus::Active, $this->row($active)?->status);
        $this->assertSame([AutoRenewalStatus::SettingUp, 'sub_R2'], [$this->row($waiting)?->status, $this->row($waiting)->gateway_subscription_id]);
        $this->assertSame([], $razorpay->callsTo('cancelSubscription'));
        $this->assertSame(AutoRenewalStatus::SettingUp, $this->row($cardOnly)?->status);
        $this->assertCount(1, $razorpay->callsTo('createSubscription'));
        $this->notifier->shouldHaveReceived('finishSetup')->once();
    }
}
