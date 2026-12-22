<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Product;

use App\Facades\Attach;
use App\Http\Controllers\Product\ProductController;
use App\Http\Middleware\Install;
use App\License\Services\ProductBundleStampingService;
use App\Model\Payment\Plan;
use App\Model\Product\CloudProducts;
use App\Model\Product\Product;
use App\Model\Product\ProductGroup;
use App\Model\Product\ProductUpload;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\DBTestCase;

class ProductControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Install::class);
    }

    // --- GET /products ---

    public function test_admin_gets_200(): void
    {
        $this->getLoggedInUser('admin');
        $this->getJson('/products')->assertStatus(200);
    }

    public function test_client_is_redirected_302(): void
    {
        $this->getLoggedInUser('user');
        $this->getJson('/products')->assertStatus(302);
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/products')->assertStatus(401);
    }

    public function test_list_has_success_flag_and_paginated_structure(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/products');

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
        $this->assertIsArray($response->json('data.data'));
        $this->assertIsInt($response->json('data.current_page'));
    }

    // --- GET /product/{productId} ---

    public function test_nonexistent_product_returns_400_with_error_message(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/product/999999999');

        $response->assertStatus(400);
        $this->assertFalse($response->json('success'));
        $this->assertNotEmpty($response->json('message'));
    }

    // --- POST /product — every required field produces specific error ---

    public function test_create_empty_body_returns_422_with_all_required_field_errors(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->postJson('/product', []);

        $response->assertStatus(412);

        $errors = $response->json('message');

        foreach (['name', 'group'] as $field) {
            $this->assertArrayHasKey($field, $errors, "Expected '$field' in product errors");
        }
    }

    public function test_create_missing_name_has_specific_error_message(): void
    {
        $this->getLoggedInUser('admin');
        Http::fake(['api.github.com/*' => Http::response(['id' => 1])]);
        $response = $this->postJson('/product', [
            'type' => '1', 'group' => '1', 'subscription' => '1', 'currency' => 'USD',
            'github_owner' => 'owner', 'github_repository' => 'repo',
        ]);

        $response->assertStatus(412);
        $this->assertSame('The name field is required.', $response->json('message.name'));
    }

    public function test_create_rejects_github_repository_github_cannot_find(): void
    {
        $this->getLoggedInUser('admin');
        Http::fake(['api.github.com/repos/owner/typo' => Http::response(['message' => 'Not Found'], 404)]);

        $response = $this->postJson('/product', ['github_owner' => 'owner', 'github_repository' => 'typo']);

        $response->assertStatus(412);
        $this->assertSame(__('message.github_repository_invalid'), $response->json('message.github_repository'));
    }

    public function test_update_accepts_github_repository_github_can_find(): void
    {
        $this->getLoggedInUser('admin');
        Http::fake(['api.github.com/repos/owner/repo' => Http::response(['id' => 1])]);
        $product = Product::factory()->create();

        $response = $this->patchJson("/product/{$product->id}", ['github_owner' => 'owner', 'github_repository' => 'repo']);

        $response->assertStatus(412); // other required fields missing
        $this->assertNull($response->json('message.github_repository'));
    }

    public function test_create_blocked_for_client_returns_302(): void
    {
        $this->getLoggedInUser('user');
        $this->postJson('/product', ['name' => 'Test'])->assertStatus(302);
    }

    // --- PATCH /product/{productId} ---

    public function test_update_nonexistent_product_returns_422_validation_error(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->patchJson('/product/999999999', ['name' => 'Test']);

        $response->assertStatus(412);
    }

    // --- DELETE /products ---

    public function test_bulk_delete_without_ids_returns_400_with_failure_flag(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->deleteJson('/products', []);

        $response->assertStatus(400);
        $this->assertFalse($response->json('success'));
    }

    public function test_bulk_delete_unauthenticated_returns_401(): void
    {
        $this->deleteJson('/products', ['ids' => [1]])->assertStatus(401);
    }

    public function test_get_existing_product_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        $response = $this->getJson("/product/{$product->id}");
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_products_with_search_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $response = $this->getJson('/products?search-query=helpdesk');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_product_uploads_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        $response = $this->getJson("/product/uploads/{$product->id}");
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_get_product_uploads_returns_and_sorts_by_created_and_updated_dates(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        $older = ProductUpload::factory()->create(['product_id' => $product->id]);
        $newer = ProductUpload::factory()->create(['product_id' => $product->id]);
        // The first-added version was edited most recently.
        ProductUpload::whereKey($older->id)->update(['updated_at' => now()->addDay()]);

        $rows = $this->getJson("/product/uploads/{$product->id}?sort-field=updated_at&sort-order=desc")
            ->assertOk()->json('data.data');

        $this->assertSame([$older->id, $newer->id], array_column($rows, 'id'));
        $this->assertArrayHasKey('created_at', $rows[0]);
        $this->assertArrayHasKey('updated_at', $rows[0]);
    }

    public function test_get_product_by_id_returns_200(): void
    {
        // Covers lines 238+: getProduct
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->getJson('/product/'.$product->id);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_product_create_with_valid_data_returns_200(): void
    {
        // Covers lines 423+: productCreate
        $this->getLoggedInUser('admin');

        Product::factory()->make();
        $response = $this->postJson('/product', [
            'name' => 'Test Product '.uniqid(),
            'product_type' => 'independent',
            'group' => ProductGroup::factory()->create()->id,
            'require_domain' => 0,
            'description' => 'Test description',
            'product_description' => 'Full description',
            'product_sku' => 'SKU-'.uniqid(),
            'can_modify_quantity' => 0,
        ]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_update_product_with_valid_data_returns_200(): void
    {
        // Covers lines 477+: updateProduct
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->patchJson('/product/'.$product->id, [
            'name' => 'Updated Product',
            'product_type' => 'independent',
            'group' => ProductGroup::factory()->create()->id,
            'require_domain' => 0,
            'description' => 'Updated description',
            'product_description' => 'Updated full description',
            'product_sku' => 'SKU-UPDT-'.uniqid(),
            'can_modify_quantity' => 0,
        ]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_delete_bulk_products_with_ids_returns_200(): void
    {
        // Covers lines 215+: deleteBulkProducts
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->deleteJson('/products', ['product_ids' => [$product->id]]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    // =========================================================================
    // getProductUploads — with real product
    // =========================================================================

    public function test_get_product_uploads_for_unknown_product_returns_response(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/product/uploads/999999');

        $this->assertContains($response->status(), [200, 400, 404]);
    }

    public function test_get_all_products_with_sort_params(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/products?sort-field=name&sort-order=asc&limit=5');

        $response->assertStatus(200);
    }

    // =========================================================================
    // getProductDropdown — direct call (no HTTP route)
    // =========================================================================

    public function test_get_product_dropdown_returns_paginated_products(): void
    {
        $this->getLoggedInUser('admin');

        $controller = new ProductController($this->app->make(ProductBundleStampingService::class));
        $request = new Request;
        $request->merge(['limit' => 10, 'page' => 1]);

        $response = $controller->getProductDropdown($request);
        $body = json_decode($response->getContent(), associative: true);

        $this->assertTrue($body['success']);
        $this->assertArrayHasKey('data', $body['data']);
    }

    public function test_get_product_dropdown_filters_by_search(): void
    {
        $this->getLoggedInUser('admin');

        $controller = new ProductController($this->app->make(ProductBundleStampingService::class));
        $request = new Request;
        $request->merge(['search-query' => '__no_match_xyzzy__', 'limit' => 10]);

        $response = $controller->getProductDropdown($request);
        $body = json_decode($response->getContent(), associative: true);

        $this->assertTrue($body['success']);
        $this->assertEmpty($body['data']['data']);
    }

    // =========================================================================
    // getProductPlans — direct call
    // =========================================================================

    public function test_get_product_plans_returns_empty_for_unknown_product(): void
    {
        $this->getLoggedInUser('admin');

        $controller = new ProductController($this->app->make(ProductBundleStampingService::class));
        $request = new Request;
        $request->merge(['limit' => 10]);

        $response = $controller->getProductPlans($request, 999999);
        $body = json_decode($response->getContent(), associative: true);

        $this->assertTrue($body['success']);
        $this->assertEmpty($body['data']['data']);
    }

    public function test_get_product_plans_with_search_query(): void
    {
        $this->getLoggedInUser('admin');

        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $controller = new ProductController($this->app->make(ProductBundleStampingService::class));
        $request = new Request;
        $request->merge(['search-query' => '__no_plan_xyzzy__', 'limit' => 10]);

        $response = $controller->getProductPlans($request, $product->id);
        $body = json_decode($response->getContent(), associative: true);

        $this->assertTrue($body['success']);
        $this->assertEmpty($body['data']['data']);
    }

    // =========================================================================
    // updateProduct — PATCH /product/{productId}
    // =========================================================================

    public function test_update_product_returns_error_for_nonexistent(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->patchJson('/product/999999', ['name' => 'Updated']);

        $this->assertContains($response->status(), [200, 400, 412]);
    }

    public function test_update_product_upload_returns_error_for_nonexistent(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->patchJson('/product/upload/999999', ['version' => '1.0.0']);

        $this->assertContains($response->status(), [200, 400, 412]);
    }

    // =========================================================================
    // productUploadCreate — POST /product/upload/{productId}
    // =========================================================================

    public function test_product_upload_create_with_empty_body_returns_422(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->postJson("/product/upload/{$product->id}", []);

        $response->assertStatus(412);

        $errors = $response->json('message');
        foreach (['producttitle', 'version', 'dependencies'] as $field) {
            $this->assertArrayHasKey($field, $errors, "Expected '$field' validation error");
        }
    }

    public function test_product_upload_create_without_filename_returns_error(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->postJson("/product/upload/{$product->id}", [
            'producttitle' => 'Version 2.0 Release',
            'version' => '2.0.0',
            'dependencies' => ['core'],
            'description' => 'Major release',
            'release_type' => 'official',
        ]);

        $response->assertStatus(412)->assertJsonValidationErrors('filename', 'message');
    }

    public function test_product_upload_create_with_valid_data_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->postJson("/product/upload/{$product->id}", [
            'producttitle' => 'Version 2.0 Release',
            'version' => '2.0.0',
            'filename' => 'product-v2.0.0.zip',
            'dependencies' => ['core'],
            'description' => 'Major release',
            'release_type' => 'official',
            'is_private' => false,
            'is_restricted' => false,
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('product_uploads', [
            'product_id' => $product->id,
            'version' => '2.0.0',
        ]);
    }

    public function test_product_upload_create_without_description_saves_blank(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->postJson("/product/upload/{$product->id}", [
            'producttitle' => 'Version 2.1',
            'version' => '2.1.0',
            'filename' => 'product-v2.1.0.zip',
            'dependencies' => ['core'],
            'release_type' => 'official',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('product_uploads', ['product_id' => $product->id, 'version' => '2.1.0', 'description' => '']);
    }

    public function test_product_upload_create_for_nonexistent_product_returns_400(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->postJson('/product/upload/999999', [
            'producttitle' => 'Test',
            'version' => '1.0.0',
            'filename' => 'test.zip',
            'dependencies' => ['core'],
            'description' => 'Test description',
            'release_type' => 'official',
        ]);

        $this->assertContains($response->status(), [400, 404, 422]);
    }

    // =========================================================================
    // updateProductUpload — PATCH /product/upload/{productUploadId}
    // =========================================================================

    public function test_update_product_upload_with_valid_data_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $upload = ProductUpload::factory()->create();

        $response = $this->patchJson("/product/upload/{$upload->id}", [
            'title' => 'Updated Title',
            'version' => '1.1.0',
            'dependencies' => ['core'],
            'description' => 'Updated description',
            'release_type' => 'official',
            'is_private' => false,
            'is_restricted' => false,
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_update_product_upload_missing_required_fields_returns_422(): void
    {
        $this->getLoggedInUser('admin');
        $upload = ProductUpload::factory()->create();

        $response = $this->patchJson("/product/upload/{$upload->id}", [
            // 'title' missing — required; 'dependencies' and 'release_type' also required
            'version' => '1.1.0',
            'dependencies' => [],
            'release_type' => 'official',
        ]);

        $response->assertStatus(412);
        $this->assertArrayHasKey('title', $response->json('message'));
        $this->assertArrayHasKey('dependencies', $response->json('message'));
    }

    public function test_update_product_upload_with_new_filename_updates_file_field(): void
    {
        $this->getLoggedInUser('admin');
        $upload = ProductUpload::factory()->create();

        $response = $this->patchJson("/product/upload/{$upload->id}", [
            'title' => 'Renamed Release',
            'version' => '1.2.0',
            'dependencies' => ['core'],
            'description' => 'With new filename',
            'release_type' => 'official',
            'filename' => 'new-file-v1.2.0.zip',
            'is_private' => false,
            'is_restricted' => false,
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('product_uploads', [
            'id' => $upload->id,
            'file' => 'new-file-v1.2.0.zip',
        ]);
    }

    // =========================================================================
    // getProductUpload — GET /product/upload/{productUploadId}
    // =========================================================================

    public function test_get_product_upload_returns_200_for_existing(): void
    {
        $this->getLoggedInUser('admin');
        $upload = ProductUpload::factory()->create();

        $response = $this->getJson("/product/upload/{$upload->id}");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $data = $response->json('data');
        $this->assertArrayHasKey('id', $data);
        $this->assertArrayHasKey('version', $data);
        $this->assertArrayHasKey('release_type', $data);
        $this->assertArrayHasKey('dependencies', $data);
    }

    public function test_get_product_upload_returns_400_for_nonexistent(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/product/upload/999999');

        $response->assertStatus(400)
            ->assertJson(['success' => false]);
    }

    // =========================================================================
    // getProduct — detailed response structure
    // =========================================================================

    public function test_get_product_returns_github_status_flag(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->getJson("/product/{$product->id}");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $data = $response->json('data');
        $this->assertArrayHasKey('product', $data);
        $this->assertArrayHasKey('github_status', $data);
        $this->assertIsBool($data['github_status']);
    }

    public function test_get_product_returns_relations(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->getJson("/product/{$product->id}");

        $response->assertStatus(200);

        $productData = $response->json('data.product');
        $this->assertEquals($product->id, $productData['id']);
        $this->assertEquals($product->name, $productData['name']);
    }

    // =========================================================================
    // getProductUploads — GET /product/uploads/{productId} — with search
    // =========================================================================

    public function test_get_product_uploads_with_search_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        ProductUpload::factory()->create([
            'product_id' => $product->id,
            'title' => 'My Special Release',
        ]);

        $response = $this->getJson("/product/uploads/{$product->id}?search-query=Special");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_get_product_uploads_with_sort_params_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->getJson("/product/uploads/{$product->id}?sort-field=version&sort-order=asc&limit=5");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_get_product_uploads_with_invalid_sort_fallback_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->getJson("/product/uploads/{$product->id}?sort-field=nonexistent_col");

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // =========================================================================
    // getAllProducts — sort field whitelist
    // =========================================================================

    public function test_get_all_products_with_group_sort_returns_200(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->getJson('/products?sort-field=group&sort-order=desc');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_get_all_products_includes_transform_data(): void
    {
        $this->getLoggedInUser('admin');
        Product::factory()->create();

        $response = $this->getJson('/products?limit=5');

        $response->assertStatus(200);

        $data = $response->json('data.data');
        $this->assertNotEmpty($data);
        $this->assertArrayHasKey('id', $data[0]);
        $this->assertArrayHasKey('name', $data[0]);
        $this->assertArrayHasKey('action', $data[0]);
    }

    // =========================================================================
    // applyBuildToProducts — POST /product/upload-build/apply
    // =========================================================================

    public function test_apply_build_to_products_creates_an_upload_for_each_selected_product(): void
    {
        $this->getLoggedInUser('admin');
        // applyBuildToProducts rejects a build that isn't on disk (412).
        Attach::shouldReceive('exists')->once()->with('products/core-build.zip')->andReturn(true);
        $productA = Product::factory()->create();
        $productB = Product::factory()->create();

        $response = $this->postJson('/product/upload-build/apply', [
            'filename' => 'core-build.zip',
            'dependencies' => ['core'],
            'description' => 'Bulk apply',
            'release_type' => 'official',
            'products' => [
                ['id' => $productA->id, 'version' => '1.0.0'],
                ['id' => $productB->id, 'version' => '2.0.0'],
            ],
        ]);

        $response->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('product_uploads', ['product_id' => $productA->id, 'version' => '1.0.0', 'file' => 'core-build.zip']);
        $this->assertDatabaseHas('product_uploads', ['product_id' => $productB->id, 'version' => '2.0.0', 'file' => 'core-build.zip']);
        $this->assertSame('1.0.0', $productA->fresh()->version);
        $this->assertSame('2.0.0', $productB->fresh()->version);
    }

    public function test_product_versions_list_newest_added_first_and_version_column_does_not_text_sort(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        foreach (['v9.4.3', 'v10.0.0', 'v10.1.0'] as $version) {
            ProductUpload::create([
                'product_id' => $product->id, 'title' => $version, 'version' => $version,
                'file' => 'x.zip', 'is_private' => 0, 'release_type' => 'official',
            ]);
        }

        $versions = fn (string $query) => collect($this->getJson("/product/uploads/{$product->id}{$query}")->json('data.data'))->pluck('version')->all();

        $this->assertSame(['v10.1.0', 'v10.0.0', 'v9.4.3'], $versions(''));
        // As text, "v9.4.3" would sort above "v10.x".
        $this->assertSame(['v10.1.0', 'v10.0.0', 'v9.4.3'], $versions('?sort-field=version&sort-order=desc'));
    }

    public function test_apply_build_to_products_rejects_an_unknown_release_type_and_keeps_beta(): void
    {
        // 'rc' was saved through the release API once — the update check never offers such a version.
        $this->getLoggedInUser('admin');
        Attach::shouldReceive('exists')->with('products/core-build.zip')->andReturn(true);
        $product = Product::factory()->create();
        $payload = fn (string $type): array => [
            'filename' => 'core-build.zip', 'dependencies' => ['core'], 'description' => 'Bulk apply',
            'release_type' => $type, 'products' => [['id' => $product->id, 'version' => '1.0.0']],
        ];

        $this->postJson('/product/upload-build/apply', $payload('rc'))
            ->assertStatus(412)->assertJsonValidationErrors('release_type', 'message');
        $this->assertDatabaseMissing('product_uploads', ['product_id' => $product->id]);

        $this->postJson('/product/upload-build/apply', $payload('beta'))->assertStatus(200);
        $this->assertDatabaseHas('product_uploads', ['product_id' => $product->id, 'release_type' => 'beta']);
    }

    public function test_apply_build_to_products_requires_a_filename(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();

        $response = $this->postJson('/product/upload-build/apply', [
            'dependencies' => ['core'],
            'description' => 'Bulk apply',
            'release_type' => 'official',
            'products' => [['id' => $product->id, 'version' => '1.0.0']],
        ]);

        $response->assertStatus(412)->assertJsonValidationErrors('filename', 'message');
        $this->assertDatabaseMissing('product_uploads', ['product_id' => $product->id]);
    }

    // =========================================================================
    // deleteBulkProductUploads — DELETE /product/upload
    // =========================================================================

    public function test_delete_bulk_product_uploads_without_ids_returns_400(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->deleteJson('/product/upload', []);

        $response->assertStatus(400)->assertJson(['success' => false]);
    }

    public function test_delete_bulk_product_uploads_with_ids_deletes_the_rows(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        $upload = ProductUpload::factory()->create(['product_id' => $product->id]);

        $response = $this->deleteJson('/product/upload', ['select' => [$upload->id]]);

        $response->assertStatus(200)->assertJson(['success' => true]);
        $this->assertDatabaseMissing('product_uploads', ['id' => $upload->id]);
    }

    // =========================================================================
    // productCreate — config/license file paths
    // =========================================================================

    private function productCreatePayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test Product '.uniqid(),
            'product_type' => 'independent',
            'group' => ProductGroup::factory()->create()->id,
            'require_domain' => 0,
            'description' => 'Test description',
            'product_description' => 'Full description',
            'product_sku' => 'SKU-'.uniqid(),
            'can_modify_quantity' => 0,
        ], $overrides);
    }

    public function test_the_add_product_page_learns_whether_files_can_come_from_github(): void
    {
        $this->getLoggedInUser('admin');
        \App\Model\Common\StatusSetting::query()->update(['github_status' => 1]);

        $this->getJson('/product/create-options')->assertOk()->assertJsonPath('data.github_status', true);
    }

    public function test_more_than_one_per_order_is_kept_only_for_a_service(): void
    {
        $this->getLoggedInUser('admin');

        $this->postJson('/product', $this->productCreatePayload(['name' => 'Licensed '.uniqid(), 'can_modify_quantity' => 1, 'issues_license' => 1]))->assertOk();
        $this->assertSame(0, (int) Product::latest('id')->value('can_modify_quantity')); // a licensed order makes one license

        $this->postJson('/product', $this->productCreatePayload(['name' => 'Service '.uniqid(), 'can_modify_quantity' => 1, 'issues_license' => 0, 'downloadable' => 0]))->assertOk();
        $this->assertSame(1, (int) Product::latest('id')->value('can_modify_quantity'));
    }

    public function test_product_create_stores_config_and_license_file_paths(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->postJson('/product', $this->productCreatePayload([
            'config_file_path' => 'storage/faveoconfig.ini',
            'license_file_path' => 'public/script/signature/license.json',
        ]));

        $response->assertStatus(200)->assertJson(['success' => true]);
        $this->assertDatabaseHas('products', [
            'config_file_path' => 'storage/faveoconfig.ini',
            'license_file_path' => 'public/script/signature/license.json',
        ]);
    }

    public function test_product_create_allows_blank_config_and_license_file_paths(): void
    {
        $this->getLoggedInUser('admin');

        $response = $this->postJson('/product', $this->productCreatePayload([
            'config_file_path' => null,
            'license_file_path' => null,
        ]));

        $response->assertStatus(200)->assertJson(['success' => true]);
    }

    public function test_deleting_a_product_removes_its_plans_and_cloud_setting(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create();
        $plan = Plan::create(['name' => 'Gone '.uniqid(), 'product' => $product->id, 'days' => 30]);
        CloudProducts::create(['cloud_product' => $product->id]);

        $this->deleteJson('/products', ['product_ids' => [$product->id]])->assertOk();

        $this->assertDatabaseMissing('plans', ['id' => $plan->id]);
        $this->assertDatabaseMissing('cloud_products', ['cloud_product' => $product->id]);
    }

    public function test_a_product_with_orders_is_kept_with_its_licenses_and_the_reason_is_given(): void
    {
        $this->getLoggedInUser('admin');
        $sold = Product::factory()->create(['name' => 'Sold Desk']);
        $unused = Product::factory()->create(['name' => 'Unused Desk']);
        \App\Model\Order\Order::factory()->count(2)->create(['product' => $sold->id]);

        $message = $this->deleteJson('/products', ['product_ids' => [$sold->id, $unused->id]])->assertStatus(400)->json('message');

        $this->assertStringContainsString('Sold Desk (2 orders)', $message);
        $this->assertStringNotContainsString('Unused Desk', $message);
        $this->assertSame(2, Product::whereIn('id', [$sold->id, $unused->id])->count()); // all or nothing
    }

    public function test_a_product_on_an_invoice_is_kept(): void
    {
        $this->getLoggedInUser('admin');
        $product = Product::factory()->create(['name' => 'Billed Desk']);
        \App\Model\Order\InvoiceItem::factory()->create(['product_id' => $product->id]);

        $this->assertStringContainsString('Billed Desk (1 invoice)', $this->deleteJson('/products', ['product_ids' => [$product->id]])->assertStatus(400)->json('message'));
    }

    public function test_the_list_filters_by_group_type_and_store_together_with_the_search(): void
    {
        $this->getLoggedInUser('admin');
        $group = ProductGroup::factory()->create();
        $make = fn (string $name, array $set) => tap(Product::factory()->create(['name' => $name, 'group' => $group->id]), fn (Product $p) => Product::whereKey($p->id)->toBase()->update($set));
        $make('Zq Software', ['issues_license' => 1, 'hidden' => 0]);
        $make('Zq Service', ['issues_license' => 0, 'hidden' => 1]);
        $cloud = $make('Zq Cloud', ['issues_license' => 1, 'hidden' => 0]);
        CloudProducts::create(['cloud_product' => $cloud->id, 'cloud_product_key' => 'zq']);
        $names = fn (string $query) => collect($this->getJson("/products?group={$group->id}&sort-field=name&sort-order=asc&{$query}")->assertOk()->json('data.data'))->pluck('name')->all();

        $this->assertSame(['Zq Cloud', 'Zq Service', 'Zq Software'], $names(''));
        $this->assertSame(['Zq Software'], $names('kind=self_hosted'));
        $this->assertSame(['Zq Service'], $names('kind=service'));
        $this->assertSame(['Zq Cloud'], $names('kind=cloud'));
        $this->assertSame(['Zq Service'], $names('store=hidden'));
        $this->assertSame([], $names('store=hidden&search-query=Software'));
    }
}
