<?php

namespace Tests\Unit\Backend\Http\Controllers\Front;

use App\Model\Payment\AutoRenewal;
use App\User;
use Mockery;
use Tests\Concerns\BuildsAutoRenewalOrders;
use Tests\DBTestCase;
use Tests\Fakes\FakeSubscriptionGateway;

/** The v2 endpoints: turn on, confirm, change the payment method. */
class AutoRenewalV2ControllerTest extends DBTestCase
{
    use BuildsAutoRenewalOrders;

    private FakeSubscriptionGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->offerAutoRenewal();
        $this->stripe = FakeSubscriptionGateway::install('Stripe');
        $this->app->instance(\App\Services\Payment\AutoRenewal\AutoRenewalNotifier::class, Mockery::spy(\App\Services\Payment\AutoRenewal\AutoRenewalNotifier::class));
        $this->user = User::factory()->create(['country' => 'IN', 'role' => 'user']);
        $this->be($this->user);
    }

    public function test_enable_returns_approval_for_v2_gateway(): void
    {
        $order = $this->renewableOrder(user: $this->user);

        $data = $this->postJson("/auto-renewal/{$order->id}/enable", ['gateway' => 'stripe'])->assertOk()->json('data');

        $this->assertSame('stripe_setup_intent', $data['approval']['type']);
        $this->assertSame('seti_fake_secret', $data['approval']['client_config']['client_secret']);
        $this->assertSame('setting_up', $data['auto_renewal']['state']);
    }

    public function test_enable_refused_with_reason(): void
    {
        $order = $this->renewableOrder(expiry: now()->addDay(), user: $this->user);

        $response = $this->postJson("/auto-renewal/{$order->id}/enable", ['gateway' => 'stripe'])->assertStatus(422);

        $this->assertStringContainsString('within 2 days of expiry', (string) $response->json('message'));
        $this->assertSame([], $this->stripe->callsTo('createSubscription'));
    }

    public function test_confirm_returns_the_real_state(): void
    {
        $order = $this->renewableOrder(user: $this->user);
        $this->postJson("/auto-renewal/{$order->id}/enable", ['gateway' => 'stripe'])->assertOk();
        $subId = (string) AutoRenewal::where('order_id', $order->id)->value('gateway_subscription_id');
        $this->stripe->snapshots[$subId] = new \App\Plugins\Payment\Dto\SubscriptionSnapshot($subId, 'active', now()->addMonth()->getTimestamp());

        $data = $this->postJson("/auto-renewal/{$order->id}/confirm", ['setup_intent' => 'seti_fake'])->assertOk()->json('data');

        $this->assertSame('active', $data['auto_renewal']['state']);
    }

    public function test_confirm_rejects_another_orders_razorpay_subscription(): void
    {
        $order = $this->renewableOrder(user: $this->user);
        $this->autoRenewalRow($order, 'setting_up', 'razorpay', ['gateway_subscription_id' => 'sub_mine']);

        $this->postJson("/auto-renewal/{$order->id}/confirm", ['razorpay_subscription_id' => 'sub_someone_else', 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => 'sig'])
            ->assertStatus(422);

        $this->assertSame('setting_up', AutoRenewal::where('order_id', $order->id)->firstOrFail()->status?->value);
    }

    public function test_other_users_order_is_403(): void
    {
        $order = $this->renewableOrder(); // someone else's

        $this->postJson("/auto-renewal/{$order->id}/enable", ['gateway' => 'stripe'])->assertStatus(403);
        $this->postJson("/auto-renewal/{$order->id}/confirm", [])->assertStatus(403);
        $this->postJson("/auto-renewal/{$order->id}/payment-method", [])->assertStatus(403);
        $this->postJson("/auto-renewal/{$order->id}/payment-method/confirm", [])->assertStatus(403);
    }

    public function test_payment_method_change_round_trip(): void
    {
        $order = $this->renewableOrder(user: $this->user);
        $this->autoRenewalRow($order, 'active', 'stripe', ['gateway_customer_id' => 'cus_1']);

        $approval = $this->postJson("/auto-renewal/{$order->id}/payment-method", [])->assertOk()->json('data.approval');
        $this->assertSame('seti_change', $approval['reference']);

        $data = $this->postJson("/auto-renewal/{$order->id}/payment-method/confirm", ['setup_intent' => 'seti_change'])->assertOk()->json('data');
        $this->assertSame('Visa ending 4242', $data['auto_renewal']['payment_method_label']);
    }

    public function test_client_order_page_carries_the_auto_renewal_summary(): void
    {
        $order = $this->renewableOrder(user: $this->user);
        $this->autoRenewalRow($order, 'past_due', 'stripe', ['status_reason' => 'Card declined']);

        $summary = $this->getJson("/get-my-order/{$order->id}")->assertOk()->json('data.auto_renewal');

        $this->assertSame('past_due', $summary['state']);
        $this->assertSame('Card declined', $summary['status_reason']);
    }
}
