<?php

namespace App\License\tests\Backend\Controllers\AflCallbacks;

use App\License\Controllers\AflCallbacks\LicenseVerifyController;
use App\License\Controllers\AflCallbacks\UpdatesController;
use App\License\Helpers\LicenseValidator;
use App\License\Models\License;
use App\License\Services\BannedHostService;
use App\License\Services\Ed25519SigningService;
use App\License\Services\InstallationService;
use App\License\Services\LicenseService;
use App\License\tests\Backend\LicenseTestCase;
use App\Model\Configure\PluginCompatibleWithProducts;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Entitlement;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('license-callbacks')]
class UpdatesControllerTest extends LicenseTestCase
{
    /** A validator that lets the request through for $license (signatures and rules are tested elsewhere). */
    private function passingValidator(Product $product, License $license): LicenseValidator
    {
        $validator = Mockery::mock(LicenseValidator::class);
        $validator->shouldReceive('resolveIp')->andReturn('127.0.0.1');
        $validator->shouldReceive('isValidLicenseRequest', 'validateInstallationHash', 'verifyScriptSignature')->andReturn(true);
        $validator->shouldReceive('isBanned')->andReturn(false);
        $validator->shouldReceive('validateProduct')->andReturn($product);
        $validator->shouldReceive('findLicense')->andReturn($license);
        $validator->shouldReceive('validateLicense')->andReturn(['valid' => true, 'license' => $license]);
        $validator->shouldReceive('validateIntegerValue')->andReturn(true);

        return $validator;
    }

    /** @param array<string, mixed> $extra */
    private function request(Product $product, License $license, array $extra = []): \Illuminate\Http\Request
    {
        return $this->moduleRequest([
            'product_id' => $product->id, 'root_url' => 'https://example.test', 'client_email' => 'client@example.com',
            'license_code' => $license->license_code, 'installation_hash' => hash('sha256', 'installation'),
            'license_signature' => 'signature', 'client_id' => $license->user_id, ...$extra,
        ], 'POST');
    }

    private function release(Product $product, string $version): void
    {
        ProductUpload::create(['product_id' => $product->id, 'title' => "v$version", 'description' => 'Notes', 'version' => $version, 'file' => 'x.zip', 'status' => 1, 'release_type' => 'official']);
    }

    #[Test]
    public function it_answers_only_newer_versions_highest_first_signed_over_the_request(): void
    {
        $product = $this->createProduct();
        $license = $this->createLicense(['product_id' => $product->id]);
        $this->createInstallation(['license' => $license]);
        foreach (['1.0', '1.2', 'v1.10', '1.9'] as $version) { // written with and without a leading v
            $this->release($product, $version);
        }

        $response = new UpdatesController($this->passingValidator($product, $license), Mockery::mock(InstallationService::class), new BannedHostService, resolve(LicenseService::class))
            ->updates($this->request($product, $license, ['installed' => [$product->id => '1.2', 999999 => '0.1']]));

        $body = $response->getData(true);
        $data = json_decode($body['data'], true);
        $this->assertSame(1, $body['v']);
        $this->assertTrue(resolve(Ed25519SigningService::class)->verify($product->id.'|'.$license->license_code.'|https://example.test|'.$body['data'], $body['signature']));
        $this->assertSame([$product->id], array_column($data['products'], 'product_id'), 'products the license does not unlock are never listed');
        $this->assertSame(['v1.10', '1.9'], array_column($data['products'][0]['versions'], 'version')); // 4.10 is newer than 4.9
        $this->assertSame('v1.10', $data['products'][0]['latest']);
    }

    #[Test]
    public function it_refuses_an_installation_that_was_never_activated(): void
    {
        $product = $this->createProduct();
        $license = $this->createLicense(['product_id' => $product->id]);

        $response = new UpdatesController($this->passingValidator($product, $license), Mockery::mock(InstallationService::class), new BannedHostService, resolve(LicenseService::class))
            ->updates($this->request($product, $license));

        $this->assertSame('notification_installation_not_found', $response->headers->get('notification_case'));
    }

    #[Test]
    public function verify_records_the_running_version_on_the_installation_and_only_moves_the_order_forward(): void
    {
        $product = $this->createProduct();
        $order = Order::factory()->create(['product' => $product->id]);
        $license = $this->createLicense(['product_id' => $product->id, 'license_order_number' => $order->number]);
        $installation = $this->createInstallation(['license' => $license]);
        $subscription = Subscription::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'version' => '4.9']);
        $verify = fn (string $version) => new LicenseVerifyController($this->passingValidator($product, $license), resolve(InstallationService::class), new BannedHostService)
            ->licenseVerify($this->request($product, $license, ['version_number' => $version]));

        $this->assertSame('notification_license_ok', $verify('4.10')->headers->get('notification_case'));
        $this->assertSame('4.10', $installation->fresh()->version);
        $this->assertSame('4.10', $subscription->fresh()->version);

        $verify('4.8'); // an older copy checking in never moves the order back
        $this->assertSame('4.10', $subscription->fresh()->version);
    }

    #[Test]
    public function owned_add_ons_come_with_their_code_and_the_rest_only_with_where_to_buy_them(): void
    {
        $product = $this->createProduct();
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => 30]);
        $order = Order::factory()->create(['product' => $product->id]);
        Subscription::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'plan_id' => $plan->id]);
        $license = $this->createLicense(['product_id' => $product->id, 'license_order_number' => $order->number]);
        $this->createInstallation(['license' => $license]);

        $addon = fn (array $attributes = []): Product => tap($this->createProduct(['product_type' => 'addon', 'product_sku' => 'ADD-'.uniqid(), ...$attributes]), function (Product $addon) use ($product): void {
            PluginCompatibleWithProducts::create(['product_id' => $product->id, 'plugin_id' => $addon->id]);
            $this->release($addon, '1.0');
        });
        $bought = $addon(); // on its own order of the same customer
        $boughtLicense = $this->createLicense(['product_id' => $bought->id, 'user_id' => $license->user_id]);
        Order::factory()->create(['client' => $order->client, 'product' => $bought->id, 'serial_key' => $boughtLicense->license_code]);
        $inStore = $addon();
        $asExtra = $addon();
        Entitlement::whereKey($asExtra->fresh()->unlocks_entitlement_id)->first()->prices()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'unit_price' => 5]);

        $data = json_decode(new UpdatesController($this->passingValidator($product, $license), Mockery::mock(InstallationService::class), new BannedHostService, resolve(LicenseService::class))
            ->updates($this->request($product, $license))->getData(true)['data'], true);

        $this->assertSame([$boughtLicense->license_code], array_column($data['plugins'], 'license_code'));
        $buy = array_column($data['purchasable'], 'buy_url', 'product_id');
        $this->assertEqualsCanonicalizing([$inStore->id, $asExtra->id], array_keys($buy)); // never the owned one
        $this->assertSame($inStore->storeUrl(), $buy[$inStore->id], 'not on the plan: the store page, where a plan is picked');
        $this->assertSame(url('my-order/'.$order->id).'?tab=extras', $buy[$asExtra->id], 'sold as an extra: bought on the order, joins this licence');
        foreach ($data['purchasable'] as $row) {
            $this->assertArrayNotHasKey('product_key', $row);
            $this->assertArrayNotHasKey('license_code', $row);
        }
    }

    #[Test]
    public function a_plugin_checking_in_on_the_helpdesk_licence_never_changes_the_helpdesks_version(): void
    {
        $product = $this->createProduct();
        $plugin = $this->createProduct(['product_type' => 'addon', 'product_sku' => 'PLG-'.uniqid()]);
        $order = Order::factory()->create(['product' => $product->id]);
        $license = $this->createLicense(['product_id' => $product->id, 'license_order_number' => $order->number]);
        $helpdesk = $this->createInstallation(['license' => $license]);
        $subscription = Subscription::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'version' => '4.9']);
        $asPlugin = $license->replicate(); // as findLicenseWithPlugins hands it over: the plugin's product, the helpdesk's row
        $asPlugin->id = $license->id;
        $asPlugin->setRawAttributes($license->getAttributes(), sync: true);
        $asPlugin->product_id = $plugin->id;

        new LicenseVerifyController($this->passingValidator($plugin, $asPlugin), resolve(InstallationService::class), new BannedHostService)
            ->licenseVerify($this->request($plugin, $asPlugin, ['version_number' => '1.2.0']));

        $this->assertNotSame('1.2.0', $helpdesk->fresh()->version);
        $this->assertSame('4.9', $subscription->fresh()->version);
    }

    #[Test]
    public function a_suspended_plugin_licence_of_the_customer_is_not_offered(): void
    {
        $product = $this->createProduct();
        $order = Order::factory()->create(['product' => $product->id]);
        $license = $this->createLicense(['product_id' => $product->id, 'license_order_number' => $order->number]);
        $plugin = $this->createProduct(['product_type' => 'addon', 'product_sku' => 'PLG-'.uniqid()]);
        PluginCompatibleWithProducts::create(['product_id' => $product->id, 'plugin_id' => $plugin->id]);
        $this->release($plugin, '1.0');
        $own = $this->createLicense(['product_id' => $plugin->id, 'user_id' => $license->user_id, 'license_status' => 2]);
        Order::factory()->create(['client' => $order->client, 'product' => $plugin->id, 'serial_key' => $own->license_code]);

        $this->assertSame([], resolve(LicenseService::class)->getLicensedPlugins($license));
    }
}
