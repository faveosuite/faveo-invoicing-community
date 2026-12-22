<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Payment;

use App\Http\Controllers\Payment\PromotionController;
use App\Http\Middleware\Install;
use App\Model\Order\Invoice;
use App\Model\Payment\PromoProductRelation;
use App\Model\Payment\Promotion;
use App\Model\Payment\PromotionType;
use App\Model\Product\Product;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class PromotionControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Install::class);
    }

    private function validPromoPayload(string $suffix = ''): array
    {
        return [
            'code' => 'PROMO'.$suffix.uniqid(),
            'type' => 1,
            'value' => 10,
            'uses' => 5,
            'start' => '2025-01-01',
            'expiry' => '2025-12-31',
            'applied' => Product::factory()->create()->id,
        ];
    }

    // =========================================================================
    // GET /promotions — role gates
    // =========================================================================

    public function test_admin_gets_200(): void
    {
        $this->getLoggedInUser('admin');
        $this->getJson('/promotions')->assertStatus(200);
    }

    public function test_client_is_redirected_302(): void
    {
        $this->getLoggedInUser('user');
        $this->getJson('/promotions')->assertStatus(302);
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/promotions')->assertStatus(401);
    }

    // =========================================================================
    // Response shape — list items have required fields
    // =========================================================================

    public function test_list_response_structure(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/promotions');

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
        $this->assertIsArray($response->json('data.data'));

        $items = $response->json('data.data');
        if (count($items) > 0) {
            $item = $items[0];
            // Verify item has expected fields
            foreach (['id', 'code', 'type', 'uses', 'value', 'start', 'expiry'] as $field) {
                $this->assertArrayHasKey($field, $item, "Promotion item missing field: $field");
            }
        }
    }

    // =========================================================================
    // GET /promotion/{id} — 400 error shape
    // =========================================================================

    public function test_nonexistent_promotion_returns_400_with_error_flag_and_message(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/promotion/999999999');

        $response->assertStatus(400);
        $this->assertFalse($response->json('success'));
        $this->assertNotEmpty($response->json('message'));
    }

    // =========================================================================
    // POST /promotionCreate — exact field errors
    // =========================================================================

    public function test_create_empty_body_returns_422_with_all_required_field_errors(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/promotionCreate', []);

        $response->assertStatus(412);

        $errors = $response->json('message');

        foreach (['code', 'type', 'applied', 'uses', 'start', 'expiry', 'value'] as $field) {
            $this->assertArrayHasKey($field, $errors, "Expected '$field' in promotion errors");
        }
    }

    public function test_create_missing_code_has_specific_error_message(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/promotionCreate', [
            'type' => '2', 'applied' => '2025-01-01', 'uses' => 10,
            'start' => '2025-01-01', 'expiry' => '2025-12-31', 'value' => 50,
        ]);

        $response->assertStatus(412);
        $this->assertSame('The coupon code field is required.', $response->json('message.code'));
    }

    public function test_create_expiry_before_start_has_expiry_error(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/promotionCreate', [
            'code' => 'PROMO', 'type' => '2', 'applied' => '2025-01-01',
            'uses' => 10, 'start' => '2025-12-31', 'expiry' => '2025-01-01', 'value' => 50,
        ]);

        $response->assertStatus(412);
        $this->assertArrayHasKey('expiry', $response->json('message'));
    }

    public function test_create_non_numeric_uses_has_uses_error(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/promotionCreate', [
            'code' => 'TEST', 'type' => '2', 'applied' => '2025-01-01',
            'uses' => 'many', 'start' => '2025-01-01', 'expiry' => '2025-12-31', 'value' => 50,
        ]);

        $response->assertStatus(412);
        $this->assertArrayHasKey('uses', $response->json('message'));
    }

    // =========================================================================
    // DELETE /promotions — shape
    // =========================================================================

    public function test_bulk_delete_without_ids_returns_400(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->deleteJson('/promotions', []);

        $response->assertStatus(400);
        $this->assertFalse($response->json('success'));
    }

    public function test_bulk_delete_unauthenticated_returns_401(): void
    {
        $this->deleteJson('/promotions', ['ids' => [1]])->assertStatus(401);
    }

    public function test_get_all_promotions_with_search_returns_200(): void
    {
        // Covers lines 179-192: searchable promotion list
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/promotions?search-query=TEST&sort-field=code&sort-order=asc');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_all_promotions_sorts_products_by_name(): void
    {
        $this->getLoggedInUser('admin');
        $type = PromotionType::first() ?? PromotionType::create(['name' => 'Fixed Amount']);
        // Created so the ids run opposite to the names.
        foreach (['Zzz Coupon Product', 'Aaa Coupon Product'] as $i => $name) {
            $product = Product::factory()->create(['name' => $name]);
            $promo = Promotion::create(['code' => 'SORTPROD'.$i, 'type' => $type->id, 'value' => '5', 'uses' => 1, 'start' => '2025-01-01', 'expiry' => '2025-12-31']);
            PromoProductRelation::create(['promotion_id' => $promo->id, 'product_id' => $product->id]);
        }

        $names = collect($this->getJson('/promotions?search-query=SORTPROD&sort-field=products&sort-order=asc')->json('data.data'))
            ->pluck('products.name')->all();

        $this->assertSame(['Aaa Coupon Product', 'Zzz Coupon Product'], $names);
    }

    public function test_get_all_promotions_ignores_an_unknown_sort_field(): void
    {
        $this->getLoggedInUser('admin');

        $this->getJson('/promotions?sort-field=no_such_column&sort-order=sideways')->assertStatus(200);
    }

    public function test_get_promotion_returns_data(): void
    {
        // Covers lines 194-208: getPromotion
        $this->getLoggedInUser('admin');
        $type = PromotionType::first() ?? PromotionType::create(['name' => 'Percent']);
        $promo = Promotion::create(['code' => 'GETME'.uniqid(), 'type' => $type->id, 'value' => '10%', 'uses' => 5, 'start' => '2025-01-01', 'expiry' => '2025-12-31']);

        $response = $this->getJson('/promotion/'.$promo->id);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_promotion_code_create_creates_promotion(): void
    {
        // Covers lines 248-271: promotionCodeCreate
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/promotionCreate', $this->validPromoPayload());
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_a_fixed_amount_coupon_needs_a_currency_and_keeps_it(): void
    {
        $this->getLoggedInUser('admin');
        $fixed = ['type' => 2, 'value' => 5] + $this->validPromoPayload();

        $this->postJson('/promotionCreate', $fixed)->assertStatus(412)->assertJsonValidationErrors(['currency'], 'message');

        $this->postJson('/promotionCreate', $fixed + ['currency' => 'USD'])->assertOk();
        $this->assertSame('USD', Promotion::where('code', $fixed['code'])->value('currency'));

        $percent = $this->validPromoPayload();                  // percentage: no currency, even if one is sent
        $this->postJson('/promotionCreate', $percent + ['currency' => 'USD'])->assertOk();
        $this->assertNull(Promotion::where('code', $percent['code'])->value('currency'));
    }

    public function test_update_promotion_code_updates_promotion(): void
    {
        // Covers lines 212-244: updatePromotionCode
        $this->getLoggedInUser('admin');
        $type = PromotionType::first() ?? PromotionType::create(['name' => 'Percent']);
        $promo = Promotion::create(['code' => 'UPDME'.uniqid(), 'type' => $type->id, 'value' => '10%', 'uses' => 5, 'start' => '2025-01-01', 'expiry' => '2025-12-31']);

        $response = $this->patchJson('/updatePromotion/'.$promo->id, $this->validPromoPayload());
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_bulk_delete_with_ids_returns_200(): void
    {
        // Covers lines 280-290: deleteBulkPromotions with IDs
        $this->getLoggedInUser('admin');
        $type = PromotionType::first() ?? PromotionType::create(['name' => 'Percent']);
        $promo = Promotion::create(['code' => 'DELME'.uniqid(), 'type' => $type->id, 'value' => '5%', 'uses' => 3, 'start' => '2025-01-01', 'expiry' => '2025-12-31']);

        $response = $this->deleteJson('/promotions', ['select' => [$promo->id]]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_check_number_of_uses_enforces_single_use_and_multi_use_limits(): void
    {
        $controller = resolve(PromotionController::class);
        $type = PromotionType::first() ?? PromotionType::create(['name' => 'Percent']);

        // Single-use coupon
        $codeSingle = 'SINGLE'.uniqid();
        Promotion::create([
            'code' => $codeSingle,
            'type' => $type->id,
            'value' => '10%',
            'uses' => 1,
            'start' => '2025-01-01',
            'expiry' => '2030-12-31',
        ]);

        // When unused, returns 'success'
        $this->assertSame('success', $controller->checkNumberOfUses($codeSingle));

        // An unpaid invoice with this code is only a reservation — the coupon is still usable
        $client = User::factory()->create(['role' => 'user']);
        $invoice = Invoice::factory()->create([
            'user_id' => $client->id,
            'coupon_code' => $codeSingle,
            'grand_total' => 50.0,
            'status' => 'pending',
        ]);
        $this->assertSame('success', $controller->checkNumberOfUses($codeSingle));

        // Once that invoice is paid it has been used once, so a single-use coupon must return 'fails'
        $invoice->update(['status' => 'success']);
        $this->assertSame('fails', $controller->checkNumberOfUses($codeSingle));
    }

    public function test_check_expiry_validates_dates_accurately(): void
    {
        $controller = resolve(PromotionController::class);
        $type = PromotionType::first() ?? PromotionType::create(['name' => 'Percent']);

        $codeActive = 'ACTIVE'.uniqid();
        Promotion::create([
            'code' => $codeActive,
            'type' => $type->id,
            'value' => '10%',
            'uses' => 10,
            'start' => '2020-01-01 00:00:00',
            'expiry' => '2035-12-31 23:59:59',
        ]);

        $this->assertSame('success', $controller->checkExpiry($codeActive));

        $codeExpired = 'EXPIRED'.uniqid();
        Promotion::create([
            'code' => $codeExpired,
            'type' => $type->id,
            'value' => '10%',
            'uses' => 10,
            'start' => '2020-01-01 00:00:00',
            'expiry' => '2021-01-01 00:00:00',
        ]);

        $this->assertNotSame('success', $controller->checkExpiry($codeExpired));
    }

    public function test_the_list_filters_by_type_product_and_status(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        $make = function (string $code, mixed $start, mixed $expiry, int $type = 1) use ($product): void {
            $promotion = Promotion::create(['code' => $code, 'type' => $type, 'uses' => 5, 'value' => 10, 'start' => $start, 'expiry' => $expiry]);
            PromoProductRelation::create(['promotion_id' => $promotion->id, 'product_id' => $product->id]);
        };
        $make('ZQ-OPEN', now()->subDay(), now()->addDay());
        $make('ZQ-NODATES', null, null, 2);
        $make('ZQ-SOON', now()->addDay(), now()->addWeek());
        $make('ZQ-OVER', now()->subWeek(), now()->subDay());
        $rows = fn (string $query) => collect($this->getJson("/promotions?product_id={$product->id}&sort-field=code&sort-order=asc&{$query}")->assertOk()->json('data.data'))->pluck('state', 'code')->all();

        $this->assertSame(['ZQ-NODATES' => 'active', 'ZQ-OPEN' => 'active'], $rows('state=active'));
        $this->assertSame(['ZQ-SOON' => 'upcoming'], $rows('state=upcoming'));
        $this->assertSame(['ZQ-OVER' => 'expired'], $rows('state=expired'));
        $this->assertSame(['ZQ-NODATES' => 'active'], $rows('type=2'));
    }
}
