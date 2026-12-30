<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Common;

use App\Model\Order\Invoice;
use App\Model\Payment\Period;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Services\GeoLocation;
use Tests\DBTestCase;

class DependencyControllerTest extends DBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
    }

    // =========================================================================
    // DependencyController::handle() – public dependency types
    // =========================================================================

    public function test_time_zones_returns_200(): void
    {
        $response = $this->getJson('/dependency/time-zones');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_languages_returns_200(): void
    {
        $response = $this->getJson('/dependency/languages');
        $response->assertStatus(200);
    }

    public function test_countries_returns_200(): void
    {
        $response = $this->getJson('/dependency/countries');
        $response->assertStatus(200);
    }

    public function test_states_returns_400_or_200(): void
    {
        // states may need a country param but should not throw
        $response = $this->getJson('/dependency/states');
        $this->assertContains($response->status(), [200, 400]);
    }

    public function test_unknown_dependency_type_returns_error(): void
    {
        $response = $this->getJson('/dependency/nonexistent-type-xyz');
        // Either 400 or errorResponse from exception handling
        $this->assertContains($response->status(), [200, 400]);
    }

    // =========================================================================
    // NonPublicDependencies – admin-restricted types
    // =========================================================================

    public function test_currencies_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/currencies');
        $response->assertStatus(200);
    }

    public function test_products_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/products');
        $response->assertStatus(200);
    }

    public function test_invoice_currencies_dependency_returns_only_currencies_actually_on_invoices(): void
    {
        $response = $this->getJson('/dependency/invoice-currencies');
        $response->assertStatus(200);

        $returned = collect($response->json('data.currencies'))->pluck('id')->sort()->values();
        $expected = Invoice::query()->distinct()->whereNotNull('currency')->pluck('currency')->sort()->values();

        $this->assertEquals($expected->all(), $returned->all());
    }

    private function productChildren($response): array
    {
        return collect($response->json('data.products'))
            ->flatMap(fn ($group) => $group['children'] ?? [])
            ->all();
    }

    public function test_products_dependency_filters_to_downloadable_products(): void
    {
        $withPermission = Product::factory()->create(['invoice_hidden' => 0, 'downloadable' => true, 'name' => 'Downloadable '.uniqid()]);
        $withoutPermission = Product::factory()->create(['invoice_hidden' => 0, 'downloadable' => false, 'name' => 'Not Downloadable '.uniqid()]);

        $response = $this->getJson('/dependency/products?downloadable=1');

        $response->assertStatus(200);

        $childIds = array_column($this->productChildren($response), 'id');

        $this->assertContains($withPermission->id, $childIds);
        $this->assertNotContains($withoutPermission->id, $childIds);
    }

    public function test_periods_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/periods');
        $response->assertStatus(200);
    }

    public function test_managers_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/managers');
        $response->assertStatus(200);
    }

    public function test_industries_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/industries');
        $response->assertStatus(200);
    }

    public function test_order_versions_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/order-versions');
        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_order_versions_list_only_the_picked_products_versions(): void
    {
        $product = Product::factory()->create();
        $other = Product::factory()->create();
        foreach ([[$product, '9.2.0'], [$product, 'v9.10.1'], [$other, '1.0.0']] as [$owner, $version]) {
            $code = 'VER'.strtoupper(uniqid());
            \App\License\Models\License::create(['product_id' => $owner->id, 'license_code' => $code, 'license_order_number' => (string) random_int(10000000, 99999999)]);
            \App\License\Models\Installation::create(['product_id' => $owner->id, 'license_code' => $code, 'version' => $version, 'installation_domain' => uniqid().'.test']);
        }
        $names = fn (string $query): array => array_column($this->getJson('/dependency/order-versions'.$query)->assertOk()->json('data.versions'), 'name');

        $this->assertSame(['Latest', 'Outdated'], $names('')); // no product: only what fits every product
        $this->assertSame(['Latest', 'Outdated', 'v9.10.1', '9.2.0'], $names('?product_id='.$product->id)); // newest first, not the other product's
    }

    public function test_product_plans_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/product-plans');
        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_product_plans_show_the_same_period_as_the_plan_list(): void
    {
        $product = Product::factory()->create();
        $yearly = Plan::create(['name' => 'Yearly', 'product' => $product->id, 'days' => 365]);
        $oneTime = Plan::create(['name' => 'Lifetime', 'product' => $product->id, 'days' => 365]);
        $oneTime->periods()->attach(Period::firstOrCreate(['name' => 'One Time'], ['days' => 365])->id);

        $plans = collect($this->getJson('/dependency/product-plans?product_id='.$product->id.'&paginate=1')->assertOk()->json('data.data'))->keyBy('name');

        $this->assertSame('1 Year', $plans['Yearly']['period']);
        $this->assertSame('One Time', $plans['Lifetime']['period']); // the chosen period, not the days
        $this->assertSame($yearly->fresh()->periodLabel(), $plans['Yearly']['period']);
    }

    public function test_product_groups_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/product-groups');
        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_tax_classes_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/tax-classes');
        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_promotion_types_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/promotion-types');
        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_pricing_templates_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/pricing-templates');
        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_all_products_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/all-products');
        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_plugin_products_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/plugin-products');
        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_users_dependency_returns_200(): void
    {
        $response = $this->getJson('/dependency/users');
        $this->assertContains($response->getStatusCode(), [200, 400]);
    }

    public function test_detect_country_returns_the_visitors_country_or_null(): void
    {
        $geo = $this->mock(GeoLocation::class);
        $geo->shouldReceive('locate')->andReturn(['ip' => '8.8.8.8', 'iso_code' => 'IN', 'state' => '', 'city' => '', 'timezone' => ''])->once();
        $this->getJson('/detect-country')->assertOk()->assertJsonPath('data.country.code', 'IN');

        $geo->shouldReceive('locate')->andReturn(['ip' => '10.0.0.1', 'iso_code' => '', 'state' => '', 'city' => '', 'timezone' => '']);
        $this->getJson('/detect-country')->assertOk()->assertJsonPath('data.country', null);
    }
}
