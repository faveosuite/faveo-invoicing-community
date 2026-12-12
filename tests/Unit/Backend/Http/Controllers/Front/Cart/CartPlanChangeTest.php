<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Front\Cart;

use App\Model\Cart\Cart;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Entitlement;
use App\Model\Product\Product;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\DBTestCase;

class CartPlanChangeTest extends DBTestCase
{
    private string $currency;

    private function plan(Product $product, string $period, int $days, float $price, int $offer = 0, int $status = 1): Plan
    {
        $plan = Plan::factory()->create(['product' => $product->id, 'status' => $status, 'days' => $days]);
        $plan->periods()->attach((int) DB::table('periods')->insertGetId(['name' => $period, 'days' => (string) $days]));
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => $this->currency, 'add_price' => $price, 'offer_price' => $offer, 'renew_price' => $price]);

        return $plan;
    }

    public function test_a_cart_line_switches_to_another_plan_of_its_product_and_lists_its_choices(): void
    {
        $this->withoutMiddleware();
        $this->actingAs(User::factory()->create(['country' => 'US']));
        $this->currency = (string) getCurrencyForClient('US');
        $product = Product::factory()->create();
        $monthly = $this->plan($product, 'Test Month', 30, 100);
        $yearly = $this->plan($product, 'Test Year', 365, 1000, offer: 10);
        $hidden = $this->plan($product, 'Test Hidden', 60, 5, status: 0);
        $otherProduct = $this->plan(Product::factory()->create(), 'Test Other', 30, 1);

        // only the yearly plan sells Chat: switching to monthly drops it, and says so
        $chat = Entitlement::create(['code' => 'chat_t', 'label' => 'Chat', 'type' => 'boolean']);
        $chat->prices()->create(['plan_id' => $yearly->id, 'currency' => $this->currency, 'unit_price' => 10]);

        $this->postJson('my-cart/items', ['product_id' => $product->id, 'plan_id' => $yearly->id])->assertOk();
        $line = Cart::where('user_id', auth()->id())->firstOrFail()->items()->firstOrFail();
        $this->putJson("my-cart/items/{$line->id}", ['extras' => [$chat->id => 1]])->assertOk();

        $res = $this->putJson("my-cart/items/{$line->id}", ['plan_id' => $monthly->id])->assertOk();
        $line->refresh();
        $this->assertSame($monthly->id, (int) $line->plan_id);
        $this->assertSame([], (array) $line->extras);
        $this->assertSame(__('message.cart_plan_changed_extras_removed'), $res->json('message'));

        $row = collect($res->json('data.items'))->firstWhere('id', $line->id);
        $this->assertSame([$monthly->id, $yearly->id], array_column($row['plans'], 'id')); // active plans only, shortest first
        $this->assertSame(10, $row['plans'][1]['offer_pct']);
        $this->assertSame($monthly->id, $row['plan_offer']['id']);

        // another product's plan or one not on sale is refused, and the line keeps its plan
        $this->putJson("my-cart/items/{$line->id}", ['plan_id' => $otherProduct->id])->assertStatus(422);
        $this->putJson("my-cart/items/{$line->id}", ['plan_id' => $hidden->id])->assertStatus(422);
        $this->assertSame($monthly->id, (int) $line->fresh()->plan_id);
    }

    public function test_a_guest_cart_line_switches_plan_too(): void
    {
        $this->withoutMiddleware();
        $this->currency = (string) getCurrencyForClient('');
        $product = Product::factory()->create();
        $monthly = $this->plan($product, 'Test Month', 30, 100);
        $yearly = $this->plan($product, 'Test Year', 365, 1000);

        $id = collect($this->postJson('my-cart/items', ['product_id' => $product->id, 'plan_id' => $monthly->id])->assertOk()->json('data.items'))->first()['id'];
        $row = collect($this->putJson("my-cart/items/{$id}", ['plan_id' => $yearly->id])->assertOk()->json('data.items'))->first();
        $this->assertSame($yearly->id, (int) $row['plan_id']);
    }

    public function test_the_cart_shows_each_plans_price_before_its_offer_and_the_total_saving(): void
    {
        $this->withoutMiddleware();
        $this->actingAs(User::factory()->create(['country' => 'US']));
        $this->currency = (string) getCurrencyForClient('US');
        $yearly = $this->plan(Product::factory()->create(), 'Test Year', 365, 1000, offer: 10);
        $plain = $this->plan(Product::factory()->create(), 'Test Month', 30, 100);

        $this->postJson('my-cart/items', ['product_id' => $yearly->product, 'plan_id' => $yearly->id])->assertOk();
        $cart = $this->postJson('my-cart/items', ['product_id' => $plain->product, 'plan_id' => $plain->id])->assertOk()->json('data');

        $rows = collect($cart['items'])->keyBy('plan_id');
        $this->assertSame(currencyFormat(1000, $this->currency, includeSymbol: false), $rows[$yearly->id]['plan_original_total']);
        $this->assertNull($rows[$plain->id]['plan_original_total']); // no offer, nothing struck through
        $this->assertSame(currencyFormat(100, $this->currency, includeSymbol: false), $cart['savings']); // 10% of 1000
    }
}
