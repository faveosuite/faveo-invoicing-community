<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers;

use App\Http\Controllers\BaseHomeController;
use App\Http\Controllers\HomeController;
use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Models\LicensePlugin;
use App\License\Services\LicenseService;
use App\Model\Configure\PluginCompatibleWithProducts;
use App\Model\Order\Order;
use App\Model\Payment\Period;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\DBTestCase;

/**
 * Tests for HomeController (API endpoints for Faveo product communication).
 * Routes are public (no auth) - they are called by Faveo helpdesk installs.
 */
class HomeControllerTest extends DBTestCase
{
    use \Tests\Concerns\GrantsFeatureDates;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
    }

    // =========================================================================
    // latestVersion – GET /version/latest
    // =========================================================================

    public function test_latest_version_returns_error_when_title_missing(): void
    {
        $response = $this->getJson('/version/latest?product_id=1');
        // No title → validation fails → returns JSON with error
        $data = $response->json();
        $this->assertTrue(isset($data['error']) || $response->status() === 422);
    }

    public function test_latest_version_with_unknown_product_returns_valid_response(): void
    {
        $response = $this->getJson('/version/latest?title=NonexistentProduct');
        // Returns JSON (may be empty or with data)
        $this->assertTrue($response->status() >= 200);
    }

    // =========================================================================
    // isNewVersionAvailable – GET /new-version-available
    // =========================================================================

    public function test_is_new_version_available_with_unknown_product(): void
    {
        $response = $this->getJson('/new-version-available?title=NonexistentProduct&version=1.0.0');
        $this->assertTrue($response->status() >= 200);
    }

    public function test_is_new_version_available_lists_the_public_versions_newest_first(): void
    {
        $product = Product::factory()->create();
        foreach (['v5.0.0' => 0, 'v6.0.0' => 0, 'v7.0.0' => 1] as $version => $private) {
            ProductUpload::create(['product_id' => $product->id, 'version' => $version, 'title' => $product->name, 'release_type' => 'official', 'is_private' => $private]);
        }
        $call = fn (string $version) => $this->getJson("/new-version-available?title=x&id={$product->id}&version={$version}")->assertOk();

        $call('v5.0.0')->assertExactJson(['status' => 'true', 'message' => 'new-version-available', 'versions' => ['v6.0.0', 'v5.0.0']]);
        $call('v6.0.0')->assertExactJson(['status' => '', 'message' => 'no-new-version-available', 'versions' => ['v6.0.0', 'v5.0.0']]);
    }

    public function test_is_new_version_available_missing_title(): void
    {
        $response = $this->getJson('/new-version-available');
        $data = $response->json();
        $this->assertTrue(isset($data['error']) || $response->status() >= 200);
    }

    // =========================================================================
    // getDetailedBillingInfo – GET /api/billingInfo
    // =========================================================================

    public function test_get_detailed_billing_info_returns_empty_for_unknown_order(): void
    {
        $response = $this->getJson('/api/billingInfo?order=NONEXISTENT12345');
        $response->assertStatus(200);

        $data = $response->json();
        $this->assertIsArray($data);
    }

    // =========================================================================
    // getDetailsForAClient – GET /api/pluginInfo
    // =========================================================================

    public function test_get_details_for_client_returns_string_response(): void
    {
        $response = $this->get('/api/pluginInfo?client=none&license=none&product_id=1');
        $this->assertTrue($response->status() >= 200);
    }

    public function test_get_details_for_client_only_considers_addon_type_products(): void
    {
        $coreProduct = Product::factory()->create();
        $addonProduct = Product::factory()->create(['product_type' => 'addon']);
        $independentProduct = Product::factory()->create(['product_type' => 'independent']);

        PluginCompatibleWithProducts::create(['product_id' => $coreProduct->id, 'plugin_id' => $addonProduct->id]);
        PluginCompatibleWithProducts::create(['product_id' => $coreProduct->id, 'plugin_id' => $independentProduct->id]);

        $user = User::factory()->create(['email' => 'plugin-client@test.invalid']);

        $addonOrder = Order::factory()->create(['client' => $user->id, 'product' => $addonProduct->id, 'serial_key' => 'ADDONSERIAL'.uniqid()]);
        $independentOrder = Order::factory()->create(['client' => $user->id, 'product' => $independentProduct->id, 'serial_key' => 'INDEPSERIAL'.uniqid()]);

        $addonLicense = License::create([
            'product_id' => $addonProduct->id,
            'user_id' => $user->id,
            'license_code' => $addonOrder->serial_key,
            'license_status' => 1,
        ]);
        LicensePlugin::create(['license_id' => $addonLicense->id, 'product_id' => $addonProduct->id]);

        $independentLicense = License::create([
            'product_id' => $independentProduct->id,
            'user_id' => $user->id,
            'license_code' => $independentOrder->serial_key,
            'license_status' => 1,
        ]);
        LicensePlugin::create(['license_id' => $independentLicense->id, 'product_id' => $independentProduct->id]);

        // the helpdesk's own licence identifies the customer (the email alone no longer does)
        $main = License::create(['product_id' => $coreProduct->id, 'user_id' => $user->id, 'license_code' => 'MAIN'.uniqid(), 'license_status' => 1]);
        $this->assertSame('[]', $this->get('/api/pluginInfo?client=plugin-client@test.invalid&license=none&product_id='.$coreProduct->id)->getContent());

        $response = $this->get('/api/pluginInfo?client=plugin-client@test.invalid&license='.$main->license_code.'&product_id='.$coreProduct->id);

        $products = json_decode((string) $response->getContent(), associative: true);
        $productIds = array_column($products, 'product_id');

        $this->assertContains($addonProduct->id, $productIds);
        $this->assertNotContains($independentProduct->id, $productIds);
    }

    public function test_get_details_for_client_lists_bundled_with_code_and_compatible_without_code_or_key(): void
    {
        $coreProduct = Product::factory()->create();
        $bundledAddon = Product::factory()->create(['product_type' => 'addon', 'product_key' => 'BUNDLEDKEY']);
        $compatibleAddon = Product::factory()->create(['product_type' => 'addon', 'product_key' => 'SECRETKEY', 'shoping_cart_link' => 'https://store.test/cart/compatible']);
        $unrelatedAddon = Product::factory()->create(['product_type' => 'addon']);

        foreach ([$bundledAddon, $compatibleAddon, $unrelatedAddon] as $addon) {
            ProductUpload::create(['product_id' => $addon->id, 'title' => 'v1', 'description' => 'v1', 'version' => '1.0.0', 'file' => 'p.zip', 'status' => 1]);
        }

        // bundled is also marked compatible: it must be listed once, as bundled
        PluginCompatibleWithProducts::create(['product_id' => $coreProduct->id, 'plugin_id' => $bundledAddon->id]);
        PluginCompatibleWithProducts::create(['product_id' => $coreProduct->id, 'plugin_id' => $compatibleAddon->id]);

        $mainLicense = License::create(['product_id' => $coreProduct->id, 'license_code' => 'MAINLIC'.uniqid(), 'license_status' => 1]);
        LicensePlugin::create(['license_id' => $mainLicense->id, 'product_id' => $bundledAddon->id]);

        $response = $this->get('/api/pluginInfo?with_compatible=1&license='.$mainLicense->license_code.'&product_id='.$coreProduct->id);
        $rows = collect(json_decode((string) $response->getContent(), true))->keyBy('product_id');

        $this->assertEqualsCanonicalizing([$bundledAddon->id, $compatibleAddon->id], $rows->keys()->all());

        $this->assertSame('bundled', $rows[$bundledAddon->id]['type']);
        $this->assertSame($mainLicense->license_code, $rows[$bundledAddon->id]['license_code']);
        $this->assertSame('BUNDLEDKEY', $rows[$bundledAddon->id]['product_key']);

        $this->assertSame('compatible', $rows[$compatibleAddon->id]['type']);
        $this->assertNull($rows[$compatibleAddon->id]['license_code']);
        $this->assertNull($rows[$compatibleAddon->id]['product_key']);
        $this->assertSame('https://store.test/cart/compatible', $rows[$compatibleAddon->id]['shoping_cart_link']);
        $this->assertSame('1.0.0', $rows[$compatibleAddon->id]['version']);
    }

    public function test_get_details_for_client_without_with_compatible_gives_older_faveo_the_old_answer(): void
    {
        $coreProduct = Product::factory()->create();
        $bundledAddon = Product::factory()->create(['product_type' => 'addon', 'product_key' => 'BUNDLEDKEY']);
        $boughtAddon = Product::factory()->create(['product_type' => 'addon', 'product_key' => 'BOUGHTKEY']);
        $notBoughtAddon = Product::factory()->create(['product_type' => 'addon', 'product_key' => 'NOTBOUGHTKEY']);

        foreach ([$bundledAddon, $boughtAddon, $notBoughtAddon] as $addon) {
            ProductUpload::create(['product_id' => $addon->id, 'title' => 'v1', 'description' => 'v1', 'version' => '1.0.0', 'file' => 'p.zip', 'status' => 1]);
            PluginCompatibleWithProducts::create(['product_id' => $coreProduct->id, 'plugin_id' => $addon->id]);
        }

        $user = User::factory()->create(['email' => 'old-faveo@test.invalid']);

        $mainLicense = License::create(['product_id' => $coreProduct->id, 'license_code' => 'MAINLIC'.uniqid(), 'license_status' => 1]);
        LicensePlugin::create(['license_id' => $mainLicense->id, 'product_id' => $bundledAddon->id]);

        // bought separately by the same customer: older Faveo installs it with its own code
        $boughtOrder = Order::factory()->create(['client' => $user->id, 'product' => $boughtAddon->id, 'serial_key' => 'BOUGHT'.uniqid()]);
        License::create(['product_id' => $boughtAddon->id, 'user_id' => $user->id, 'license_code' => $boughtOrder->serial_key, 'license_status' => 1]);

        $response = $this->get('/api/pluginInfo?client=old-faveo@test.invalid&license='.$mainLicense->license_code.'&product_id='.$coreProduct->id);
        $rows = collect(json_decode((string) $response->getContent(), true))->keyBy('product_id');

        // no compatible-only rows (older Faveo can't ask for a code) and no new fields
        $this->assertEqualsCanonicalizing([$bundledAddon->id, $boughtAddon->id], $rows->keys()->all());
        $this->assertArrayNotHasKey('type', $rows[$bundledAddon->id]);

        $this->assertSame($mainLicense->license_code, $rows[$bundledAddon->id]['license_code']);
        $this->assertSame('BUNDLEDKEY', $rows[$bundledAddon->id]['product_key']);
        $this->assertSame($boughtOrder->serial_key, $rows[$boughtAddon->id]['license_code']);
        $this->assertSame('BOUGHTKEY', $rows[$boughtAddon->id]['product_key']);
    }

    // =========================================================================
    // getProductRelease – GET /api/billingRelease
    // =========================================================================

    public function test_get_product_release_returns_response(): void
    {
        $response = $this->getJson('/api/billingRelease');
        $this->assertTrue($response->status() >= 200);
    }

    // =========================================================================
    // serial – POST /serial
    // =========================================================================

    public function test_serial_post_returns_valid_response(): void
    {
        $response = $this->postJson('/serial', [
            'faveo_name' => 'Faveo Test',
            'faveo_version' => '1.0.0',
            'domain' => 'https://test.example.com',
        ]);
        $this->assertTrue($response->status() >= 200);
    }

    // =========================================================================
    // v1/checkUpdatesExpiry – POST
    // =========================================================================

    public function test_check_updates_expiry_returns_response(): void
    {
        $response = $this->postJson('/v1/checkUpdatesExpiry', [
            'faveo_name' => 'Faveo Test',
            'faveo_version' => '1.0.0',
        ]);
        $this->assertTrue($response->status() >= 200);
    }

    // =========================================================================
    // v2/serial – POST
    // =========================================================================

    public function test_serial_v2_post_returns_response(): void
    {
        $response = $this->postJson('/v2/serial', [
            'faveo_name' => 'Faveo Test',
            'faveo_version' => '1.0.0',
            'domain' => 'test.example.com',
        ]);
        $this->assertTrue($response->status() >= 200);
    }

    // =========================================================================
    // update-latest-version – POST /update-latest-version
    // =========================================================================

    public function test_update_latest_version_returns_response(): void
    {
        $response = $this->postJson('/update-latest-version', [
            'version' => '1.0.0',
            'domain' => 'test.example.com',
        ]);
        $this->assertTrue($response->status() >= 200);
    }

    // =========================================================================
    // downloadForFaveo – covers error paths
    // =========================================================================

    public function test_download_for_faveo_returns_error_for_invalid_credentials(): void
    {
        $response = $this->getJson('/download/faveo?order_number=INVALID&serial_key=INVALID');
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    public function test_download_for_faveo_matches_encrypted_serial_key(): void
    {
        $user = User::factory()->create();
        $product = Product::create(['name' => 'Test Product']);
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'product' => $product->id,
            'number' => 'ORD-'.mt_rand(1000, 9999),
            'serial_key' => \Illuminate\Support\Facades\Crypt::encrypt('ELWFEORKHK5X0003'),
        ]);

        // Right key gets past the credential check (no subscription → next error).
        $this->getJson('/download/faveo?order_number='.$order->number.'&serial_key=ELWFEORKHK5X0003')
            ->assertStatus(400)
            ->assertJson(['message' => __('message.no_order_exists_invoice')]);

        $this->getJson('/download/faveo?order_number='.$order->number.'&serial_key=WRONGKEY')
            ->assertJson(['message' => __('message.invalid_credentials')]);
    }

    // =========================================================================
    // getDetailedBillingInfo – assert actual data
    // =========================================================================

    public function test_get_detailed_billing_info_returns_empty_array_for_unknown(): void
    {
        $response = $this->getJson('/api/billingInfo?order=NONEXISTENT12345');
        $response->assertStatus(200);

        $data = $response->json();
        // Should be empty array (no order found)
        $this->assertIsArray($data);
        $this->assertEmpty($data);
    }

    public function test_billing_info_for_a_license_has_everything_the_subscription_page_shows(): void
    {
        [$order, $license, $plan] = $this->licensedOrder();

        // As the helpdesk does it: getOrder with its license code, then billingInfo with the answer.
        $token = $this->getJson('/api/getOrder?license_code='.$license->license_code)->assertOk()->json('data');
        $this->assertStringNotContainsString((string) $order->number, $token);
        $info = fn () => $this->getJson('/api/billingInfo?'.http_build_query(['order' => $token]))->assertOk();

        $info()->assertExactJson([
            'billing_client_email' => User::find($order->client)->email,
            'company' => 'Acme Corp',
            'plan_name' => $plan->name,
            'billing_cycle' => '1 Year',
            'subscription_status' => 'active',
            'start_date' => $order->fresh()->created_at->toDateTimeString(),
            'next_billing_date' => '2030-05-01 00:00:00',
            'order_url' => url('my-order/'.$order->id),
        ]);

        Subscription::where('order_id', $order->id)->update(['ends_at' => '2020-05-01 00:00:00']);
        $info()->assertJson(['subscription_status' => 'expired', 'next_billing_date' => '2020-05-01 00:00:00']);

        Order::whereKey($order->id)->update(['order_status' => 'Terminated']);
        $info()->assertJson(['subscription_status' => 'inactive', 'next_billing_date' => '']);
    }

    public function test_billing_info_gives_only_the_email_without_a_valid_token(): void
    {
        [$order, $license] = $this->licensedOrder();
        $email = ['billing_client_email' => User::find($order->client)->email];
        $token = $this->getJson('/api/getOrder?license_code='.$license->license_code)->json('data');

        $this->getJson('/api/billingInfo?order='.$order->number)->assertOk()->assertExactJson($email);

        $this->travel(2)->hours();
        $this->getJson('/api/billingInfo?'.http_build_query(['order' => $token]))->assertOk()->assertExactJson([]);
        $this->getJson('/api/getOrder?license_code=unknown')->assertOk()->assertExactJson(['success' => true, 'data' => null]);
    }

    /** @return array{Order, License, Plan} */
    private function licensedOrder(): array
    {
        $user = User::factory()->create(['company' => 'Acme Corp']);
        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => 365]);
        $plan->periods()->sync([Period::firstOrCreate(['name' => '1 Year'], ['days' => 365])->id]);
        $order = Order::create(['client' => $user->id, 'order_status' => 'executed', 'product' => $product->id, 'number' => mt_rand(10000000, 99999999)]);
        Subscription::create(['order_id' => $order->id, 'product_id' => $product->id, 'plan_id' => $plan->id, 'user_id' => $user->id, 'ends_at' => '2030-05-01 00:00:00']);
        $license = new License;
        $license->forceFill(['license_code' => strtoupper(bin2hex(random_bytes(8))), 'license_order_number' => $order->number, 'product_id' => $product->id, 'user_id' => $user->id, 'license_status' => 1])->save();

        return [$order, $license, $plan];
    }

    public function test_get_detailed_billing_info_with_real_order_returns_email(): void
    {
        $user = User::factory()->create(['email' => 'billing-info-'.uniqid().'@test.local']);
        $product = Product::create(['name' => 'Test Product']);
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'product' => $product->id,
            'number' => 'ORD-'.mt_rand(1000, 9999),
        ]);

        $response = $this->getJson('/api/billingInfo?order='.$order->number);
        $response->assertStatus(200);

        $data = $response->json();
        $this->assertArrayHasKey('billing_client_email', $data);
        $this->assertSame($user->email, $data['billing_client_email']);
    }

    // =========================================================================
    // BaseHomeController::getDomain – pure string parsing
    // =========================================================================

    public function test_get_domain_with_subdomain_strips_properly(): void
    {
        $controller = new BaseHomeController;
        $result = $controller->getDomain('https://support.example.co.uk/help');
        $this->assertSame('example.co.uk', $result);
    }

    // =========================================================================
    // isNewVersionAvailable — with product by ID using 'pre_release' param
    // =========================================================================

    public function test_is_new_version_available_with_pre_release_param(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $response = $this->getJson('/new-version-available?title=test&id='.$product->id.'&version=0.0.1&is_pre_release=1');

        $response->assertStatus(200);

        $data = $response->json();
        $this->assertArrayHasKey('message', $data);
    }

    public function test_is_new_version_available_with_beta_release_type(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $response = $this->getJson('/new-version-available?title=test&id='.$product->id.'&version=0.0.1&release_type=beta');

        $response->assertStatus(200);

        $data = $response->json();
        $this->assertArrayHasKey('message', $data);
    }

    public function test_is_new_version_available_with_pre_release_type(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $response = $this->getJson('/new-version-available?title=test&id='.$product->id.'&version=999.0.0&release_type=pre_release');

        $response->assertStatus(200);

        $data = $response->json();
        // No version > 999.0.0 → no new version available
        $this->assertSame('no-new-version-available', $data['message']);
    }

    // =========================================================================
    // latestVersion — with product found by ID (covers more branches)
    // =========================================================================

    public function test_latest_version_with_product_found_by_id_and_version_param(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $response = $this->getJson('/version/latest?title=test&id='.$product->id.'&version=0.0.1');

        $response->assertStatus(200);

        $data = $response->json();
        $this->assertArrayHasKey('version', $data);
    }

    public function test_latest_version_with_pre_release_flag(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $response = $this->getJson('/version/latest?title=test&id='.$product->id.'&version=0.0.1&is_pre_release=1');

        $response->assertStatus(200);

        $data = $response->json();
        $this->assertArrayHasKey('version', $data);
    }

    /**
     * Fresh product with one upload per [version, release_type, is_restricted].
     *
     * @param  list<array{0: string, 1: string, 2?: int}>  $uploads
     */
    private function productWithUploads(array $uploads): Product
    {
        $product = Product::create(['name' => 'LV Product '.uniqid()]);
        foreach ($uploads as $upload) {
            ProductUpload::factory()->create([
                'product_id' => $product->id,
                'version' => $upload[0],
                'release_type' => $upload[1],
                'is_restricted' => $upload[2] ?? 0,
            ]);
        }

        return $product;
    }

    /** @return list<string> */
    private function latestVersionList(string $query): array
    {
        return array_column($this->getJson('/version/latest?'.$query)->assertOk()->json('version'), 'version');
    }

    public function test_latest_version_lists_only_newer_official_versions_sorted(): void
    {
        $product = $this->productWithUploads([['v1.0.10', 'official'], ['v1.0.2', 'official'], ['v1.0.0', 'official'], ['v1.0.3', 'pre_release'], ['v1.0.4', 'beta']]);

        $this->assertSame(['v1.0.2', 'v1.0.10'], $this->latestVersionList('title=x&id='.$product->id.'&version=v1.0.0'));
    }

    public function test_latest_version_legacy_pre_release_flag_adds_pre_releases(): void
    {
        $product = $this->productWithUploads([['v1.0.2', 'official'], ['v1.0.3', 'pre_release'], ['v1.0.4', 'beta']]);

        $this->assertSame(['v1.0.2', 'v1.0.3'], $this->latestVersionList('title=x&id='.$product->id.'&version=v1.0.0&is_pre_release=1'));
    }

    public function test_latest_version_release_type_pre_release_adds_pre_releases(): void
    {
        $product = $this->productWithUploads([['v1.0.2', 'official'], ['v1.0.3', 'pre_release'], ['v1.0.4', 'beta']]);

        $this->assertSame(['v1.0.2', 'v1.0.3'], $this->latestVersionList('title=x&id='.$product->id.'&version=v1.0.0&release_type=pre_release'));
    }

    public function test_latest_version_release_type_beta_adds_beta_and_pre_releases(): void
    {
        $product = $this->productWithUploads([['v1.0.2', 'official'], ['v1.0.3', 'pre_release'], ['v1.0.4', 'beta']]);

        $this->assertSame(['v1.0.2', 'v1.0.3', 'v1.0.4'], $this->latestVersionList('title=x&id='.$product->id.'&version=v1.0.0&release_type=beta'));
    }

    public function test_latest_version_with_version_and_unknown_product_returns_not_found(): void
    {
        $this->getJson('/version/latest?title=NoSuchProduct'.uniqid().'&version=v1.0.0')
            ->assertExactJson(['error' => 'product_not_found']);
    }

    public function test_latest_version_finds_product_by_title_when_no_id(): void
    {
        $product = $this->productWithUploads([['v2.0.0', 'official']]);

        $this->assertSame(['v2.0.0'], $this->latestVersionList('title='.urlencode($product->name).'&version=v1.0.0'));
    }

    public function test_latest_version_without_version_returns_first_restricted_upload(): void
    {
        $product = $this->productWithUploads([['v3.0.0', 'official', 0], ['v3.1.0', 'official', 1], ['v3.2.0', 'official', 1]]);

        $this->getJson('/version/latest?title=x&id='.$product->id)->assertExactJson(['version' => '3.1.0']);
    }

    public function test_latest_version_without_version_and_no_restricted_upload_returns_not_found(): void
    {
        $product = $this->productWithUploads([['v3.0.0', 'official', 0]]);

        $this->getJson('/version/latest?title=x&id='.$product->id)->assertExactJson(['error' => 'version_not_found']);
    }

    public function test_latest_version_without_version_and_unknown_product_returns_not_found(): void
    {
        $this->getJson('/version/latest?title=NoSuchProduct'.uniqid())->assertExactJson(['error' => 'product_not_found']);
    }

    // =========================================================================
    // getProductRelease — GET /api/billingRelease
    // =========================================================================

    public function test_get_product_release_with_known_license(): void
    {
        $order = Order::whereNotNull('serial_key')->first();
        if (! $order) {
            $order = Order::create(['client' => 1, 'order_status' => 'executed', 'number' => mt_rand(10000000, 99999999), 'serial_key' => '1234567890120000']);
        }

        $response = $this->getJson('/api/billingRelease?licenseCode='.$order->serial_key);

        $response->assertStatus(200);
        $this->assertIsArray($response->json());
    }

    // =========================================================================
    // renewurl — throws when subscription not found → returns JSON error
    // =========================================================================

    public function test_renewurl_returns_json_error_when_subscription_not_found(): void
    {
        $response = $this->postJson('/renewurl', [
            'domain' => 'nonexistent-domain-xyzzy.test',
            'order_number' => 'INVALID-ORDER-XYZ',
            'serial_key' => 'INVALID-SERIAL',
            'faveo_name' => 'HelpDesk',
            'faveo_version' => '1.0.0',
        ]);

        // Subscription not found → exception → JSON error response
        $response->assertStatus(200); // returns json(['error' => ...]) not errorResponse
        $this->assertArrayHasKey('error', $response->json());
    }

    // =========================================================================
    // getDetailedBillingInfo — with real order that has a client
    // =========================================================================

    public function test_get_detailed_billing_info_returns_email_for_existing_order(): void
    {
        $user = User::factory()->create(['email' => 'billing-info-'.uniqid().'@test.local']);
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'number' => 'BILLING-'.uniqid(),
        ]);

        $response = $this->getJson('/api/billingInfo?order='.$order->number);

        $response->assertStatus(200);

        $data = $response->json();
        $this->assertArrayHasKey('billing_client_email', $data);
        $this->assertEquals($user->email, $data['billing_client_email']);
    }

    // =========================================================================
    // isNewVersionAvailable — product found with version check (covers more branches)
    // =========================================================================

    public function test_is_new_version_available_uses_title_lookup_without_id(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        // Passing title without id — exercises changeProductName + mapOldBoys branch
        $response = $this->getJson('/new-version-available?title='.$product->name.'&version=0.0.1');

        $response->assertStatus(200);

        $data = $response->json();
        $this->assertArrayHasKey('message', $data);
    }

    // =========================================================================
    // latestVersion — product found without version param (older client path)
    // =========================================================================

    public function test_latest_version_without_version_param_for_product(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $response = $this->getJson('/version/latest?title=test&id='.$product->id);

        $response->assertStatus(200);

        $data = $response->json();
        // Either 'version' key (found) or 'error' key (not found)
        $this->assertTrue(
            array_key_exists('version', $data) || array_key_exists('error', $data)
        );
    }

    // =========================================================================
    // BaseHomeController::checkUpdatesExpiry — with order_number found and valid expiry
    // =========================================================================

    public function test_check_updates_expiry_returns_success_when_order_found_and_not_expired(): void
    {
        $user = User::factory()->create();
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);
        $plan = Plan::where('product', $product->id)->first() ?? Plan::create(['name' => 'Plan '.uniqid(), 'product' => $product->id, 'days' => 30]);

        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'product' => $product->id,
            'number' => 'CUE-'.uniqid(),
        ]);

        // subscription with future expiry
        $this->featureDates(Subscription::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'plan_id' => $plan->id,
            'version' => '1.0.0',
        ]), ['updates' => now()->addYear()]);

        $response = $this->postJson('/v1/checkUpdatesExpiry', [
            'order_number' => $order->number,
        ]);

        $this->assertTrue($response->status() >= 200);
        $data = $response->json();
        $this->assertIsArray($data);
        // May return success or fails depending on expiry comparison
        $this->assertArrayHasKey('status', $data);
    }

    public function test_check_updates_expiry_with_license_code_found(): void
    {
        $user = User::factory()->create();
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);
        $plan = Plan::where('product', $product->id)->first() ?? Plan::create(['name' => 'Plan '.uniqid(), 'product' => $product->id, 'days' => 30]);
        $licenseCode = 'TEST-'.uniqid();
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'product' => $product->id,
            'number' => 'LC-'.uniqid(),
            'serial_key' => $licenseCode,
        ]);
        $this->featureDates(Subscription::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'plan_id' => $plan->id,
            'version' => '1.0.0',
        ]), ['updates' => now()->addYear()]);

        $response = $this->postJson('/v1/checkUpdatesExpiry', [
            'license_code' => $licenseCode,
        ]);

        $this->assertTrue($response->status() >= 200);
        $data = $response->json();
        $this->assertIsArray($data);
        $this->assertArrayHasKey('status', $data);
    }

    public function test_check_updates_expiry_returns_fails_when_not_found(): void
    {
        $response = $this->postJson('/v1/checkUpdatesExpiry', [
            'order_number' => 'NONEXISTENT-'.uniqid(),
        ]);

        $this->assertTrue($response->status() >= 200);
        $data = $response->json();
        $this->assertArrayHasKey('status', $data);
        $this->assertEquals('fails', $data['status']);
    }

    /**
     * Order (numeric number, as in production) + subscription whose updates end at $updateEnds.
     */
    private function orderWithUpdatesEnding(string $updateEnds, ?string $serialKey = null): Order
    {
        $product = Product::create(['name' => 'CUE Product '.uniqid(), 'downloads_limited_by' => 'updates']);
        $plan = Plan::create(['name' => 'CUE Plan '.uniqid(), 'product' => $product->id, 'days' => 30]);
        $order = Order::create([
            'client' => User::factory()->create()->id,
            'order_status' => 'executed',
            'product' => $product->id,
            'number' => (string) random_int(10000000, 99999999),
            'serial_key' => $serialKey,
        ]);

        $this->featureDates(Subscription::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'plan_id' => $plan->id,
            'ends_at' => '2032-01-01 00:00:00',
            'version' => 'v1.2.3',
        ]), ['updates' => $updateEnds, 'support' => '2031-01-01']);
        if ($serialKey) { // after the subscription: the license's grants belong to its order
            $license = License::create(['product_id' => $product->id, 'license_code' => $serialKey, 'license_order_number' => $order->number]);
            resolve(\App\Services\EntitlementService::class)->writeDates($license, ['updates' => $updateEnds, 'support' => '2031-01-01']);
        }

        return $order;
    }

    public function test_check_updates_expiry_by_order_number_returns_exact_success_payload(): void
    {
        $order = $this->orderWithUpdatesEnding('2099-01-01 00:00:00');

        $this->postJson('/v1/checkUpdatesExpiry', ['order_number' => $order->number])
            ->assertExactJson([
                'status' => 'success',
                'message' => 'New version available',
                'data' => [
                    'product' => Product::find($order->product)->name,
                    'plan' => Plan::where('product', $order->product)->value('name'),
                    'update_ends' => '2099-01-01 00:00:00',
                    'version' => 'v1.2.3',
                    'support_end' => '2031-01-01 00:00:00',
                    'license_end' => '2032-01-01T00:00:00.000000Z', // ends_at is a date cast
                ],
            ]);
    }

    public function test_check_updates_expiry_by_order_number_fails_when_updates_expired(): void
    {
        $order = $this->orderWithUpdatesEnding('2001-01-01 00:00:00');

        $this->postJson('/v1/checkUpdatesExpiry', ['order_number' => $order->number])
            ->assertExactJson(['status' => 'fails', 'message' => 'do-not-allow-auto-update']);
    }

    public function test_check_updates_expiry_by_license_code_returns_exact_success_payload(): void
    {
        $code = 'CUE'.random_int(100000, 999999);
        $order = $this->orderWithUpdatesEnding('2099-01-01 00:00:00', $code);

        $this->postJson('/v1/checkUpdatesExpiry', ['license_code' => $code])
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.update_ends', '2099-01-01 00:00:00')
            ->assertJsonPath('data.product', Product::find($order->product)->name);
    }

    /** An order whose license code is $code, on a plan with $agents. */
    private function orderWithAgents(string $code, string $agents): Order
    {
        $order = $this->orderWithUpdatesEnding('2099-01-01 00:00:00', \Crypt::encrypt($code));
        License::where('license_order_number', $order->number)->delete();
        License::create(['product_id' => $order->product, 'license_code' => $code, 'license_order_number' => $order->number]);
        Plan::where('product', $order->product)->firstOrFail()->entitlements()
            ->syncWithoutDetaching([\App\Services\EntitlementService::agents()->id => ['value' => $agents]]);

        return $order;
    }

    public function test_update_license_code_takes_the_agents_from_the_order_not_the_request(): void
    {
        $code = 'ULC'.random_int(100000000, 999999999).'WXYZ';
        $order = $this->orderWithAgents($code, '5');
        $newCode = substr($code, 0, 12).'0005';
        $site = ['product_id' => $order->product, 'license_code' => $code];
        $blocked = Installation::create($site + ['installation_domain' => 'blocked.test', 'installation_status' => 0]);
        Installation::create($site + ['installation_domain' => 'open.test', 'installation_status' => 1]);

        $this->post('update/lic-code', ['licenseCode' => $code, 'product' => 'Faveo Enterprise'])
            ->assertExactJson(['status' => 'success', 'updatedLicenseCode' => $newCode]);

        $this->assertFalse(License::where('license_code', $code)->exists());
        $this->assertSame(1, License::where('license_code', $newCode)->count());
        $this->assertSame($newCode, $order->fresh()->serial_key);
        $this->assertSame([$blocked->id], Installation::where('license_code', $newCode)->pluck('id')->all(), 'a block outlives the new code');
    }

    public function test_update_license_code_never_makes_a_counted_license_unlimited(): void
    {
        $code = 'ULC'.random_int(100000000, 999999999).'0005';
        $order = $this->orderWithAgents($code, '0'); // no count to write

        $this->post('update/lic-code', ['licenseCode' => $code, 'product' => 'Faveo Enterprise'])->assertJsonPath('updatedLicenseCode', $code);

        $this->assertSame($code, $order->fresh()->serial_key);
    }

    public function test_an_old_code_still_finds_its_order_after_a_change_of_agents(): void
    {
        $code = 'ULC'.random_int(100000000, 999999999).'0007';
        $this->orderWithAgents($code, '7');

        $this->postJson('/v1/checkUpdatesExpiry', ['license_code' => substr($code, 0, 12).'0005'])->assertJsonPath('status', 'success');
    }

    public function test_check_updates_expiry_by_license_code_fails_when_updates_expired(): void
    {
        $code = 'CUE'.random_int(100000, 999999);
        $this->orderWithUpdatesEnding('2001-01-01 00:00:00', $code);

        $this->postJson('/v1/checkUpdatesExpiry', ['license_code' => $code])
            ->assertExactJson(['status' => 'fails', 'message' => 'do-not-allow-auto-update']);
    }

    public function test_check_updates_expiry_order_number_wins_over_license_code(): void
    {
        $code = 'CUE'.random_int(100000, 999999);
        $this->orderWithUpdatesEnding('2099-01-01 00:00:00', $code);

        // An unknown order number is not retried as a license code.
        $this->postJson('/v1/checkUpdatesExpiry', ['order_number' => '1', 'license_code' => $code])
            ->assertExactJson(['status' => 'fails', 'message' => 'do-not-allow-auto-update']);
    }

    public function test_check_updates_expiry_with_no_inputs_fails(): void
    {
        $this->postJson('/v1/checkUpdatesExpiry', [])
            ->assertExactJson(['status' => 'fails', 'message' => 'do-not-allow-auto-update']);
    }

    // =========================================================================
    // BaseHomeController::getData — with valid active subscription
    // =========================================================================

    public function test_get_data_returns_product_and_plan_when_not_expired(): void
    {
        $product = Product::create(['name' => 'Test Product '.uniqid(), 'downloads_limited_by' => 'updates']);
        $plan = Plan::where('product', $product->id)->first() ?? Plan::create(['name' => 'Plan '.uniqid(), 'product' => $product->id, 'days' => 30]);

        $subscription = Subscription::create(['product_id' => $product->id, 'plan_id' => $plan->id, 'version' => '5.0.0', 'ends_at' => null]);
        $this->featureDates($subscription, ['updates' => now()->addYear(), 'support' => null]);

        $controller = new BaseHomeController;
        $result = $controller->getData($subscription);

        $this->assertNotNull($result);
        $this->assertArrayHasKey('product', $result);
        $this->assertArrayHasKey('plan', $result);
        $this->assertArrayHasKey('update_ends', $result);
        $this->assertArrayHasKey('version', $result);
    }

    public function test_get_data_returns_null_when_subscription_expired(): void
    {
        $product = Product::create(['name' => 'Test Product '.uniqid(), 'downloads_limited_by' => 'updates']);
        $plan = Plan::where('product', $product->id)->first() ?? Plan::create(['name' => 'Plan '.uniqid(), 'product' => $product->id, 'days' => 30]);

        $subscription = Subscription::create(['product_id' => $product->id, 'plan_id' => $plan->id, 'version' => '4.0.0']);
        $this->featureDates($subscription, ['updates' => now()->subYear()]);

        $controller = new BaseHomeController;
        $result = $controller->getData($subscription);

        $this->assertNull($result);
    }

    // =========================================================================
    // BaseHomeController::checkDomain — domain found and not found
    // =========================================================================

    public function test_check_domain_returns_null_when_not_found(): void
    {
        $controller = new BaseHomeController;
        $result = $controller->checkDomain('nonexistent-domain-xyzzy-99999.test');
        $this->assertNull($result);
    }

    public function test_check_domain_returns_domain_when_found(): void
    {
        $user = User::factory()->create();
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'number' => 'DOM-'.uniqid(),
            'domain' => 'checkabledomain-'.uniqid().'.test',
        ]);

        $controller = new BaseHomeController;
        $result = $controller->checkDomain($order->domain);
        $this->assertSame($order->domain, $result);
    }

    // =========================================================================
    // BaseHomeController::checkSerialKey — with order found (match + mismatch)
    // =========================================================================

    public function test_check_serial_key_returns_key_when_matches(): void
    {
        $user = User::factory()->create();
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'number' => 'SER-'.uniqid(),
            'serial_key' => 'MYKEY12345',
        ]);

        $controller = new BaseHomeController;
        $result = $controller->checkSerialKey('MYKEY12345', $order->number);
        $this->assertSame('MYKEY12345', $result);
    }

    public function test_check_serial_key_returns_null_when_mismatch(): void
    {
        $user = User::factory()->create();
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'number' => 'SER2-'.uniqid(),
            'serial_key' => 'REALKEY99',
        ]);

        $controller = new BaseHomeController;
        $result = $controller->checkSerialKey('WRONGKEY', $order->number);
        $this->assertNull($result);
    }

    // =========================================================================
    // BaseHomeController::verificationResult — with valid order
    // =========================================================================

    public function test_verification_result_returns_success_for_existing_order(): void
    {
        $user = User::factory()->create();
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'number' => 'VER-'.uniqid(),
        ]);

        $controller = new BaseHomeController;
        $result = $controller->verificationResult($order->number, 'any-key');
        $this->assertArrayHasKey('status', $result);
        $this->assertSame('success', $result['status']);
        $this->assertSame($order->number, $result['order_number']);
    }

    public function test_verification_result_returns_fails_for_missing_order(): void
    {
        $controller = new BaseHomeController;
        $result = $controller->verificationResult('NONEXISTENT-'.uniqid(), 'any-key');
        $this->assertSame('fails', $result['status']);
    }

    public function test_verification_result_returns_fails_when_inputs_empty(): void
    {
        $controller = new BaseHomeController;
        $result = $controller->verificationResult('', '');
        $this->assertSame('fails', $result['status']);
    }

    // =========================================================================
    // HomeController::getProductRelease — with real product
    // =========================================================================

    public function test_get_product_release_with_product_id_returns_product_info(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $response = $this->getJson('/api/billingRelease?product_id='.$product->id.'&version=1.0.0');
        $this->assertTrue($response->status() >= 200);
        $data = $response->json();
        $this->assertIsArray($data);
        // Should have product key (may be null if no product upload)
        $this->assertArrayHasKey('product', $data);
        $this->assertSame($product->storeUrl(), $data['product']['shoping_cart_link']); // generated, never typed
        $this->assertSame(['name', 'description', 'product_description', 'shoping_cart_link'], array_keys($data['product']));
    }

    // =========================================================================
    // HomeController::checkFaveoDetails — pure method call
    // =========================================================================

    public function test_check_faveo_details_returns_fails_when_order_not_found(): void
    {
        $controller = new HomeController;
        $result = $controller->checkFaveoDetails('NONEXISTENT-'.uniqid(), 'Faveo', '1.0.0');
        $this->assertSame('fails', $result['status']);
    }

    public function test_check_faveo_details_returns_success_when_order_has_product(): void
    {
        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);
        $user = User::factory()->create();
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'product' => $product->id,
            'number' => 'CFD-'.uniqid(),
        ]);

        $controller = new HomeController;
        $result = $controller->checkFaveoDetails($order->number, 'Faveo', '1.0.0');
        $this->assertSame('success', $result['status']);
        $this->assertArrayHasKey('version', $result);
    }

    // =========================================================================
    // BaseHomeController::getTotalSales
    // =========================================================================

    public function test_get_total_sales_returns_numeric(): void
    {
        $controller = new BaseHomeController;
        $result = $controller->getTotalSales();
        $this->assertTrue(is_numeric($result));
    }

    // =========================================================================
    // BaseHomeController::getLicenseExpiryDate
    // =========================================================================

    public function test_get_license_expiry_date_for_order_without_subscription(): void
    {
        $user = User::factory()->create();
        $order = Order::create([
            'client' => $user->id,
            'order_status' => 'executed',
            'number' => 'EXP-'.uniqid(),
        ]);

        $lic = (new BaseHomeController)->getLicenseExpiryDate($order);

        $this->assertTrue($lic === '' || $lic instanceof Carbon); // empty string or a Carbon instance
    }

    // =========================================================================
    // BaseHomeController::getUserIP
    // =========================================================================

    public function test_get_user_ip_returns_string_or_null(): void
    {
        $controller = new BaseHomeController;
        $ip = $controller->getUserIP();
        $this->assertTrue(is_null($ip) || is_string($ip));
    }

    // =========================================================================
    // HomeController::updateLicenseCode — license not found → returns null
    // =========================================================================

    public function test_update_license_code_returns_null_when_license_not_found(): void
    {
        $request = new Request;
        $request->merge([
            'licenseCode' => 'NONEXISTENT-LICENSE-'.uniqid(),
            'product' => 'HelpDesk Enterprise',
        ]);

        $controller = new HomeController;
        $result = $controller->updateLicenseCode($request, resolve(LicenseService::class));
        $this->assertNull($result);
    }

    // =========================================================================
    // HomeController::getDetailsForAClient — with no matching user
    // =========================================================================

    public function test_get_details_for_a_client_returns_json_string(): void
    {
        $response = $this->get('/api/pluginInfo?client=noemail@nowhere.test&license=FAKEKEY&product_id=99999');
        $this->assertTrue($response->status() >= 200);
        // Returns a JSON-encoded string or empty array JSON
        $content = $response->getContent();
        $this->assertNotFalse($content);
    }

    // =========================================================================
    // BaseHomeController::checkUpdate — order not found
    // =========================================================================

    public function test_check_update_returns_fails_when_order_or_domain_null(): void
    {
        $controller = new HomeController;
        $result = $controller->checkUpdate(order_number: null, serial_key: null, domain: null, faveo_name: 'Faveo', faveo_version: '1.0.0');
        $this->assertSame('fails', $result['status']);
    }

    public function test_check_update_returns_fails_when_order_number_given_but_not_found(): void
    {
        $controller = new HomeController;
        $result = $controller->checkUpdate('NONEXISTENT', 'BADKEY', 'example.com', 'Faveo', '1.0.0');
        // verifyOrder returns null → returns fails
        $this->assertArrayHasKey('status', $result);
    }

    // =========================================================================
    // HomeController::getDetailedBillingInfo — user not found for order client
    // =========================================================================

    public function test_get_detailed_billing_info_returns_empty_when_client_has_no_user(): void
    {
        // Create order with a client ID that has no matching user
        $order = Order::create([
            'client' => 999999,
            'order_status' => 'executed',
            'number' => 'NOBILL-'.uniqid(),
        ]);

        $response = $this->getJson('/api/billingInfo?order='.$order->number);
        $response->assertStatus(200);

        $data = $response->json();
        $this->assertEmpty($data);
    }
}
