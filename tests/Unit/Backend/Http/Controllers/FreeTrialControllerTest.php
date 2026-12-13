<?php

namespace Tests\Unit\Backend\Http\Controllers;

use App\Model\Payment\Plan;
use App\Model\Product\CloudProducts;
use App\Model\Product\Product;
use App\User;
use DB;
use Tests\DBTestCase;

class FreeTrialControllerTest extends DBTestCase
{
    private function trial(Product $product, int $status = 1): Plan
    {
        return Plan::create(['name' => 'Trial', 'product' => $product->id, 'days' => 14, 'status' => $status, 'is_trial' => true]);
    }

    public function test_a_used_trial_cannot_be_started_again(): void
    {
        $this->withoutMiddleware();
        $user = User::factory()->create(['role' => 'user', 'country' => 'IN']);
        $this->actingAs($user);
        $product = Product::create(['name' => 'Helpdesk']);
        $this->trial($product);
        DB::table('free_trial_allowed')->insert(['user_id' => $user->id, 'product_id' => $product->id, 'domain' => '']);

        $this->postJson('free-trial/start', ['domain' => 'testdomain', 'product_id' => $product->id])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'message' => __('message.limit_is_up')]);
    }

    public function test_only_products_with_a_trial_switched_on_are_listed_or_startable(): void
    {
        $this->withoutMiddleware();
        $user = User::factory()->create(['role' => 'user', 'country' => 'IN']);
        $this->actingAs($user);

        $cloud = Product::create(['name' => 'Trial Cloud']);
        $selfHosted = Product::create(['name' => 'Trial Download']);
        $off = Product::create(['name' => 'Trial Off']);
        CloudProducts::create(['cloud_product' => $cloud->id, 'cloud_product_key' => 'k']);
        $this->trial($cloud);
        $this->trial($selfHosted);
        $this->trial($off, status: 0);
        DB::table('free_trial_allowed')->insert(['user_id' => $user->id, 'product_id' => $selfHosted->id, 'domain' => '']);

        $products = collect($this->getJson('store/trial-products')->assertOk()->json('data.products'))->keyBy('id');
        $this->assertSame(['days' => 14, 'is_cloud' => true, 'used' => false], array_intersect_key($products[$cloud->id], array_flip(['days', 'is_cloud', 'used'])));
        $this->assertSame(['days' => 14, 'is_cloud' => false, 'used' => true], array_intersect_key($products[$selfHosted->id], array_flip(['days', 'is_cloud', 'used'])));
        $this->assertArrayNotHasKey($off->id, $products->all());

        $this->postJson('free-trial/start', ['product_id' => $off->id])
            ->assertStatus(400)
            ->assertJson(['message' => __('message.cannot_find_product')]);
    }
}
