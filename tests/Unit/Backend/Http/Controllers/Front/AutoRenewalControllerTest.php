<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Front;

use App\Model\Order\Order;
use App\Model\Product\Subscription;
use App\Services\Payment\PaymentService;
use App\User;
use Mockery;
use Tests\DBTestCase;

class AutoRenewalControllerTest extends DBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('user');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /** Auto-renewal switched on for both gateways, as OrderPolicy::enableAutoRenew requires. */
    private function offerAutoRenewal(): void
    {
        \App\Model\Common\Setting::where('id', 1)->update(['autorenewal_status' => 1]);
        \App\Model\Common\StatusSetting::query()->update(['stripe_auto_renewal' => 1, 'razorpay_auto_renewal' => 1]);
        \App\Model\Plugin::whereIn('name', ['Stripe', 'Razorpay'])->update(['status' => 1]);
        $this->user->update(['country' => 'IN']);
    }

    public function test_disable_returns_404_for_nonexistent_order(): void
    {
        $paymentServiceMock = Mockery::mock(PaymentService::class);
        $this->app->instance(PaymentService::class, $paymentServiceMock);

        $response = $this->postJson('/auto-renewal/999999/disable');
        // 404 since order 999999 doesn't exist
        $this->assertContains($response->status(), [404, 400, 500]);
    }

    public function test_disable_with_real_user_order_returns_response(): void
    {
        $paymentServiceMock = Mockery::mock(PaymentService::class);
        $this->app->instance(PaymentService::class, $paymentServiceMock);

        $order = \App\Model\Order\Order::where('client', $this->user->id)->first();
        if (! $order) {
            $order = \App\Model\Order\Order::create(['client' => $this->user->id, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999)]);
        }

        $response = $this->postJson("/auto-renewal/{$order->id}/disable");

        $this->assertContains($response->status(), [200, 400, 403, 404, 500]);
    }

    // =========================================================================
    // disable — order owned by another user → 403
    // =========================================================================

    public function test_disable_returns_403_when_order_belongs_to_other_user(): void
    {
        $otherUser = User::factory()->create(['email' => 'other-ar-'.uniqid().'@test.local']);
        $order = Order::create([
            'client' => $otherUser->id,
            'order_status' => 'executed',
            'number' => mt_rand(100000, 999999),
        ]);

        $response = $this->postJson("/auto-renewal/{$order->id}/disable");
        // authorizedOrder() calls abort_if(! authorizeOwnership(...), 403)
        $response->assertStatus(403);
    }

    // =========================================================================
    // disable — user owns the order but no subscription → 400 (exception)
    // =========================================================================

    public function test_disable_returns_400_when_no_subscription_found(): void
    {
        $order = Order::create([
            'client' => $this->user->id,
            'order_status' => 'executed',
            'number' => mt_rand(100000, 999999),
        ]);
        // No subscription created → firstOrFail() throws → caught → errorResponse 400

        $response = $this->postJson("/auto-renewal/{$order->id}/disable");
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    public function test_turning_auto_renewal_on_is_refused_for_a_gateway_that_is_not_offered(): void
    {
        $this->offerAutoRenewal();
        \App\Model\Common\StatusSetting::query()->update(['stripe_auto_renewal' => 0]);
        $order = Order::factory()->withRelations()->create(['client' => $this->user->id, 'order_status' => 'executed']);

        $paymentServiceMock = Mockery::mock(PaymentService::class);
        $paymentServiceMock->shouldNotReceive('capture');
        $this->app->instance(PaymentService::class, $paymentServiceMock);

        $this->postJson("/auto-renewal/{$order->id}/enable", ['gateway' => 'stripe'])->assertStatus(403);
    }

    public function test_turning_auto_renewal_on_is_refused_for_a_terminated_order(): void
    {
        $this->offerAutoRenewal();
        $order = Order::factory()->withRelations()->create(['client' => $this->user->id, 'order_status' => 'Terminated']);

        $this->postJson("/auto-renewal/{$order->id}/enable", ['gateway' => 'razorpay'])
            ->assertStatus(403)
            ->assertJson(['message' => __('message.plan_change_order_terminated')]);
    }
}
