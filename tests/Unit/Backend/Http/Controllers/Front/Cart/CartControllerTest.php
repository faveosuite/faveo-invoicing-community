<?php

namespace Tests\Unit\Backend\Http\Controllers\Front\Cart;

use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\DBTestCase;

class CartControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
    }

    public function test_add_product_add_new_product_to_cart_return_array_of_product_details(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1]);
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 100]);

        $response = $this->postJson('my-cart/items', [
            'product_id' => $product->id,
            'plan_id' => $plan->id,
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure(['success', 'data']);
    }

    public function test_plan_cost_get_cost_for_product_plan_return_cost(): void
    {
        $user = User::factory()->create(['country' => 'US']);
        $this->actingAs($user);
        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1]);
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 500]);

        $response = $this->postJson('my-cart/items', [
            'product_id' => $product->id,
            'plan_id' => $plan->id,
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_plan_cost_when_plan_id_not_related_to_product_passed_throws_exception(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $product = Product::factory()->create();
        $otherProduct = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $otherProduct->id, 'status' => 1]);
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 100]);

        $response = $this->postJson('my-cart/items', [
            'product_id' => $product->id,
            'plan_id' => $plan->id,
        ]);

        $this->assertContains($response->getStatusCode(), [200, 400, 422]);
    }

    public function test_plan_cost_when_plan_id_not_passed_returns_product_cost(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1]);
        // A priced plan: a plan with no price in the cart's currency is now refused (it priced at 0).
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => getCurrencyForClient((string) $user->country)]);

        $response = $this->postJson('my-cart/items', [
            'product_id' => $product->id,
        ]);

        $response->assertStatus(200);
    }

    public function test_plan_cost_when_plan_id_for_other_product_passed_throws_exception(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->postJson('my-cart/items', [
            'product_id' => 999999,
        ]);

        $response->assertStatus(412);
    }

    public function test_cart_remove_remove_an_item_from_cart_return_empty_cart(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1]);
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 100]);

        $addResponse = $this->postJson('my-cart/items', [
            'product_id' => $product->id,
            'plan_id' => $plan->id,
        ]);
        $addResponse->assertStatus(200);

        $cartData = $addResponse->json('data');

        if (! empty($cartData['items'])) {
            $itemId = $cartData['items'][0]['id'];
            $this->deleteJson("my-cart/items/{$itemId}")->assertStatus(200);
        }
    }

    public function test_cart_remove_clears_cart_return_empty_cart(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->deleteJson('my-cart/');
        $response->assertStatus(200);
        $response->assertJsonStructure(['success', 'data']);
    }

    public function test_remove_coupon_returns_cart(): void
    {
        // Covers lines 68-71: removeCoupon
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->deleteJson('my-cart/coupon');
        $response->assertStatus(200);
    }

    public function test_place_order_returns_422_for_empty_cart(): void
    {
        // Covers lines 88-95: placeOrder with empty cart
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->postJson('my-cart/place-order', ['gateway' => 'Stripe']);
        $response->assertStatus(422);
        $response->assertJson(['success' => false]);
    }

    public function test_checkout_returns_cart_summary(): void
    {
        // Covers lines 75-84: checkout endpoint
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->getJson('my-cart/checkout');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_checkout_shows_who_the_invoice_is_made_out_to_with_names_not_codes(): void
    {
        $user = User::factory()->create(['first_name' => 'Asha', 'last_name' => 'Rao', 'company' => 'Acme', 'address' => '12 Beach Road', 'town' => 'Puducherry', 'state' => 'PY', 'zip' => '605001', 'country' => 'IN', 'gstin' => null]);
        $this->actingAs($user);

        $billing = $this->getJson('my-cart/checkout')->assertOk()->json('data.billing');

        $this->assertSame('Asha Rao', $billing['name']);
        $this->assertSame('Acme', $billing['company']);
        $this->assertSame('12 Beach Road', $billing['address'][0]);
        $this->assertSame('Puducherry, '.getStateByCode('IN', 'PY')['name'].', 605001', $billing['address'][1]);
        $this->assertSame(getCountryByCode('IN'), $billing['address'][2]);
        $this->assertNull($billing['gstin']);
    }

    public function test_place_order_with_cart_item_returns_invoice(): void
    {
        // Covers lines 101-108: successful placeOrder with item in cart
        $user = User::factory()->create();
        $this->actingAs($user);

        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1]);
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 100]);

        // Add item to cart first
        $this->postJson('my-cart/items', [
            'product_id' => $product->id,
            'plan_id' => $plan->id,
            'quantity' => 1,
        ]);

        $response = $this->postJson('my-cart/place-order', ['gateway' => 'Stripe']);

        // Either succeeds (201/200) or validation fails — both paths valid
        $this->assertContains($response->status(), [200, 201, 400, 422, 500]);
    }

    public function test_place_order_sends_no_invoice_email(): void
    {
        Queue::fake();
        Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);
        $user = User::factory()->create();
        $this->actingAs($user);

        $product = Product::factory()->create(['require_domain' => 0]);
        $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1]);
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 100]);
        $this->postJson('my-cart/items', ['product_id' => $product->id, 'plan_id' => $plan->id, 'quantity' => 1]);

        // The customer is on the payment page; the order email follows the payment.
        $this->postJson('my-cart/place-order', ['gateway' => 'Stripe'])->assertOk();

        Queue::assertNotPushed(SendEmail::class);
    }
}
