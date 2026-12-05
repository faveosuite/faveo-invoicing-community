<?php

namespace Tests\Unit\Backend\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Model\Common\StatusSetting;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\SubscriptionCapabilities;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use App\Services\Payment\AutoRenewal\AutoRenewalNotifier;
use Mockery;
use Tests\Concerns\BuildsAutoRenewalOrders;
use Tests\DBTestCase;
use Tests\Fakes\FakeSubscriptionGateway;

class AutoRenewalManagerTest extends DBTestCase
{
    use BuildsAutoRenewalOrders;

    private FakeSubscriptionGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offerAutoRenewal();
        $this->stripe = FakeSubscriptionGateway::install('Stripe');
        $this->app->instance(AutoRenewalNotifier::class, Mockery::spy(AutoRenewalNotifier::class));
    }

    private function manager(): AutoRenewalManager
    {
        return resolve(AutoRenewalManager::class);
    }

    public function test_eligibility_refuses_with_reasons(): void
    {
        $this->assertSame("This plan's length can't renew automatically.", $this->manager()->eligibility($this->renewableOrder(days: 45), 'Stripe')->reason);
        $this->assertSame('This plan has no price to renew at.', $this->manager()->eligibility($this->renewableOrder(price: 0), 'Stripe')->reason);
        $this->assertSame('Auto-renewal can\'t be turned on within 2 days of expiry. Renew now and tick “Turn on auto-renewal”.',
            $this->manager()->eligibility($this->renewableOrder(expiry: now()->addDay()), 'Stripe')->reason);

        FakeSubscriptionGateway::install('Razorpay', new SubscriptionCapabilities([1, 3, 6, 12], 400, 15, false, true));
        $this->assertSame("Razorpay can't bill every 24 months.", $this->manager()->eligibility($this->renewableOrder(days: 730), 'Razorpay')->reason);

        StatusSetting::query()->update(['stripe_auto_renewal' => 0]);
        $this->assertSame('Auto-renewal is not available with Stripe.', $this->manager()->eligibility($this->renewableOrder(), 'Stripe')->reason);

        $terminated = $this->renewableOrder();
        $terminated->update(['order_status' => 'Terminated']);
        StatusSetting::query()->update(['stripe_auto_renewal' => 1]);
        $this->assertSame("This order can't renew.", $this->manager()->eligibility($terminated, 'Stripe')->reason);
    }

    public function test_eligibility_allows_three_year_stripe_plan(): void
    {
        $expiry = now()->addMonths(2)->startOfSecond();
        $e = $this->manager()->eligibility($this->renewableOrder(days: 1095, expiry: $expiry), 'stripe');

        $this->assertTrue($e->allowed);
        $this->assertSame(36, $e->intervalMonths);
        $this->assertSame($expiry->getTimestamp(), $e->firstChargeAt?->getTimestamp());
        $this->assertGreaterThan(0, $e->quote?->total);
    }

    public function test_disable_cancels_the_v2_row_at_gateway_and_locally(): void
    {
        $order = $this->renewableOrder();
        $row = $this->autoRenewalRow($order, 'active', extra: ['gateway_subscription_id' => 'sub_1']);
        $row->mirrorToSubscription();

        $this->manager()->disable($order, 'customer');

        $this->assertSame([['sub_1']], $this->stripe->callsTo('cancelSubscription'));
        $row->refresh();
        $this->assertSame([AutoRenewalStatus::Cancelled, 'customer'], [$row->status, $row->cancel_reason]);
        $this->assertSame(0, (int) Subscription::where('order_id', $order->id)->value('is_subscribed'));
        $this->assertTrue(AutoRenewalEvent::where('auto_renewal_id', $row->id)->where('type', 'cancelled')->where('source', 'manager')->exists());
        resolve(AutoRenewalNotifier::class)->shouldHaveReceived('stateChanged')->once();
    }

    public function test_gateway_cancel_error_still_cancels_locally_and_records_alert(): void
    {
        $order = $this->renewableOrder();
        $row = $this->autoRenewalRow($order);
        $this->stripe->failNext = new PaymentException('No such subscription');

        $this->manager()->disable($order, 'admin');

        $this->assertSame(AutoRenewalStatus::Cancelled, $row->fresh()->status);
        $this->assertTrue(AutoRenewalEvent::where('auto_renewal_id', $row->id)->where('type', 'alert')->exists());
        // The gateway may still charge: the admin must hear now, not after the charge.
        resolve(AutoRenewalNotifier::class)->shouldHaveReceived('admin')
            ->with(Mockery::on(fn ($r) => $r->id === $row->id), 'Auto-renewal could not be cancelled at the gateway', Mockery::type('string'))->once();
    }

    public function test_disable_gateway_cancels_only_v2_rows_of_that_gateway(): void
    {
        $a = $this->autoRenewalRow($this->renewableOrder());
        $b = $this->autoRenewalRow($this->renewableOrder(), 'active', 'razorpay');

        $this->assertSame(1, $this->manager()->disableGateway('stripe'));

        $this->assertSame([AutoRenewalStatus::Cancelled, 'gateway_disabled'], [$a->fresh()->status, $a->fresh()->cancel_reason]);
        $this->assertSame(AutoRenewalStatus::Active, $b->fresh()->status);
    }

    public function test_manual_renew_refused_while_v2_row_is_live(): void
    {
        $order = $this->renewableOrder();
        $this->autoRenewalRow($order);
        $user = \App\User::find($order->client);

        $response = (new \App\Policies\OrderPolicy)->renew($user, $order->fresh());

        $this->assertTrue($response->denied());
        $this->assertSame('Auto-renewal is on. Turn it off before renewing by hand.', $response->message());
        $this->assertSame('Auto-renewal is on. Turn it off before renewing by hand.', $order->fresh()->renewBlockedReason());
    }

    public function test_manual_renew_refused_while_auto_renewal_is_being_set_up(): void
    {
        // A setup approved after a manual renewal would charge again for the period just paid.
        $order = $this->renewableOrder();
        $this->autoRenewalRow($order, 'setting_up');

        $this->assertTrue((new \App\Policies\OrderPolicy)->renew(\App\User::find($order->client), $order->fresh())->denied());
        $this->assertNotNull($order->fresh()->renewBlockedReason());
    }

    public function test_enable_policy_on_v2_uses_eligibility(): void
    {
        $order = $this->renewableOrder(days: 45);
        $user = \App\User::find($order->client);

        $response = (new \App\Policies\OrderPolicy)->enableAutoRenew($user, $order, 'Stripe');

        $this->assertSame("This plan's length can't renew automatically.", $response->message());
    }

    public function test_summary_reports_the_live_row(): void
    {
        $order = $this->renewableOrder();
        $this->autoRenewalRow($order, 'active', extra: ['payment_method_label' => 'Visa •••• 4242', 'current_period_end' => '2027-01-02 00:00:00']);

        $s = $this->manager()->summary($order);

        $this->assertSame(['active', 'On', 'stripe', '2027-01-02', 'Visa •••• 4242', true, false],
            [$s['state'], $s['state_label'], $s['gateway'], $s['next_charge_at'], $s['payment_method_label'], $s['can_change_payment_method'], $s['pending_replacement']]);
        $this->assertStringContainsString('1,180', (string) $s['next_charge_amount']);
    }

    public function test_summary_without_a_row_is_inactive(): void
    {
        $this->assertSame('inactive', $this->manager()->summary($this->renewableOrder())['state']);
    }
}
