<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Front;

use App\Billing\Payments\PaymentMethod;
use App\User;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

class PaymentMethodControllerTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private User $customer;

    private FakeRecurringGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->stripe = FakeRecurringGateway::install('Stripe');
        $this->customer = User::factory()->create(['role' => 'user', 'country' => 'IN']);
        $this->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class, \App\Http\Middleware\Install::class]);
    }

    public function test_guest_json_401(): void
    {
        $this->getJson('/client/payment-methods')->assertStatus(401);
    }

    public function test_completing_a_setup_never_started_here_is_refused(): void
    {
        $this->actingAs($this->customer);

        $this->postJson('/client/payment-methods/complete', ['gateway' => 'stripe', 'reference' => 'seti_someone_else'])
            ->assertStatus(422)->assertJsonPath('message', __('message.billing_payment_method_failed')); // not the gateway's words
    }

    public function test_setup_complete_round_trip_with_fake_gateway(): void
    {
        $this->actingAs($this->customer);

        $setup = $this->postJson('/client/payment-methods/setup', ['gateway' => 'stripe'])->assertOk()->json('data');
        $this->assertSame('setup_1', $setup['reference']);
        $this->assertSame('Stripe', $setup['gateway']);
        $this->assertArrayHasKey('flow', $setup);

        $this->postJson('/client/payment-methods/complete', ['gateway' => 'stripe', 'reference' => 'seti_9'])->assertOk();

        $list = $this->getJson('/client/payment-methods')->assertOk()->json('data');
        $this->assertCount(1, $list['methods']);
        $this->assertTrue($list['methods'][0]['is_default']);
        $this->assertSame('Visa •••• 4242', $list['methods'][0]['label']);
    }

    public function test_default_and_remove(): void
    {
        $this->actingAs($this->customer);
        $this->postJson('/client/payment-methods/setup', ['gateway' => 'stripe'])->assertOk();
        $this->postJson('/client/payment-methods/complete', ['gateway' => 'stripe', 'reference' => 'a'])->assertOk();
        $this->postJson('/client/payment-methods/complete', ['gateway' => 'stripe', 'reference' => 'b'])->assertOk();
        $second = PaymentMethod::where('gateway_method_ref', 'pm_b')->firstOrFail();

        $this->postJson('/client/payment-methods/'.$second->id.'/default')->assertOk();
        $this->assertTrue($second->fresh()->is_default);

        $this->deleteJson('/client/payment-methods/'.$second->id)->assertOk();
        $this->assertSame('removed', $second->fresh()->status);
        $this->assertSame(['pm_b'], $this->stripe->removed);
    }

    public function test_cannot_touch_another_users_method(): void
    {
        $this->actingAs($this->customer);
        $this->postJson('/client/payment-methods/setup', ['gateway' => 'stripe'])->assertOk();
        $this->postJson('/client/payment-methods/complete', ['gateway' => 'stripe', 'reference' => 'a'])->assertOk();
        $method = PaymentMethod::where('user_id', $this->customer->id)->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'user']));
        $this->deleteJson('/client/payment-methods/'.$method->id)->assertStatus(404);
    }
}
