<?php

namespace App\License\tests\Backend\Controllers\AflCallbacks;

use App\License\Controllers\AflCallbacks\LicenseInstallController;
use App\License\Helpers\LicenseValidator;
use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Services\BannedHostService;
use App\License\Services\InstallationService;
use App\License\tests\Backend\LicenseTestCase;
use App\Model\Product\Entitlement;
use App\Model\Product\Product;
use App\Services\EntitlementService;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A plugin bought on its own order works on the helpdesk its own license is installed on: the
 * installation attaches it, deleting it detaches it, and only the same customer's helpdesk counts.
 */
#[Group('license-callbacks')]
class PluginAttachTest extends LicenseTestCase
{
    private Product $helpdesk;

    private Product $plugin;

    private string $code;

    protected function setUp(): void
    {
        parent::setUp();
        $this->helpdesk = $this->createProduct();
        $this->plugin = $this->createProduct(['product_type' => 'addon', 'product_sku' => 'WHT-'.uniqid()]);
        $this->code = (string) Entitlement::whereKey($this->plugin->fresh()->unlocks_entitlement_id)->value('code');
    }

    private function installedOn(License $license, string $domain = 'example.test'): Installation
    {
        return $this->createInstallation(['license' => $license, 'installation_domain' => $domain]);
    }

    private function features(License $license): array
    {
        return resolve(EntitlementService::class)->payload($license->fresh());
    }

    #[Test]
    public function an_installed_plugin_license_of_the_same_customer_shows_in_the_helpdesk_record_until_its_end(): void
    {
        $main = $this->createLicense(['product_id' => $this->helpdesk->id]);
        $this->installedOn($main);
        $plugin = $this->createLicense(['product_id' => $this->plugin->id, 'user_id' => $main->user_id]);
        $installation = $this->installedOn($plugin);

        $record = $this->features($main);
        $this->assertContains($this->code, $record['features']);
        $this->assertSame($plugin->license_expire_date, $record['ends'][$this->code]); // the product switches it off after that day
        $this->assertContains($this->plugin->id, resolve(EntitlementService::class)->pluginIds($main->fresh())); // so the main code also works in the plugin box

        $installation->delete(); // removed from the helpdesk
        $this->assertNotContains($this->code, $this->features($main)['features']);
    }

    #[Test]
    public function another_customers_or_an_expired_plugin_license_never_attaches(): void
    {
        $main = $this->createLicense(['product_id' => $this->helpdesk->id]);
        $this->installedOn($main);
        $this->installedOn($this->createLicense(['product_id' => $this->plugin->id])); // someone else's
        $this->installedOn($this->createLicense(['product_id' => $this->plugin->id, 'user_id' => $main->user_id, 'license_expire_date' => now()->subDay()->format('Y-m-d')]));

        $this->assertNotContains($this->code, $this->features($main)['features']);
    }

    #[Test]
    public function activating_a_plugin_license_on_another_customers_helpdesk_is_refused(): void
    {
        $theirs = $this->createLicense(['product_id' => $this->helpdesk->id]);
        $this->installedOn($theirs);
        $plugin = $this->createLicense(['product_id' => $this->plugin->id]); // a different user
        $validator = Mockery::mock(LicenseValidator::class);
        $validator->shouldReceive('resolveIp')->andReturn('127.0.0.1');
        $validator->shouldReceive('isValidLicenseRequest', 'validateInstallationHash', 'verifyScriptSignature', 'validateIntegerValue')->andReturn(true);
        $validator->shouldReceive('isBanned')->andReturn(false);
        $validator->shouldReceive('validateProduct')->andReturn($this->plugin);
        $validator->shouldReceive('findLicense')->andReturn($plugin);
        $validator->shouldReceive('validateLicense')->andReturn(['valid' => true, 'license' => $plugin]);

        $response = new LicenseInstallController($validator, resolve(InstallationService::class), new BannedHostService)->licenseInstall($this->moduleRequest([
            'product_id' => $this->plugin->id, 'root_url' => 'https://example.test', 'client_email' => 'a@example.test',
            'license_code' => $plugin->license_code, 'installation_hash' => 'h', 'license_signature' => 's',
        ], 'POST'));

        $this->assertSame('notification_plugin_other_account', $response->headers->get('notification_case'));
        $this->assertFalse(Installation::where('license_code', $plugin->license_code)->exists());
    }

    #[Test]
    public function a_code_for_the_wrong_kind_of_product_says_so(): void
    {
        $main = $this->createLicense(['product_id' => $this->helpdesk->id]);
        $plugin = $this->createLicense(['product_id' => $this->plugin->id, 'user_id' => $main->user_id]);
        $answer = function (Product $product, License $typed): ?string {
            $validator = Mockery::mock(LicenseValidator::class);
            $validator->shouldReceive('resolveIp')->andReturn('127.0.0.1');
            $validator->shouldReceive('isValidLicenseRequest', 'validateInstallationHash', 'verifyScriptSignature')->andReturn(true);
            $validator->shouldReceive('isBanned')->andReturn(false);
            $validator->shouldReceive('validateProduct')->andReturn($product);
            $validator->shouldReceive('findLicense')->andReturn(null);

            return new LicenseInstallController($validator, resolve(InstallationService::class), new BannedHostService)->licenseInstall($this->moduleRequest([
                'product_id' => $product->id, 'root_url' => 'https://example.test', 'client_email' => 'a@example.test',
                'license_code' => $typed->license_code, 'installation_hash' => 'h', 'license_signature' => 's',
            ], 'POST'))->headers->get('notification_case');
        };

        $this->assertSame('notification_plugin_code', $answer($this->helpdesk, $plugin)); // plugin code in the helpdesk box
        $this->assertSame('notification_plugin_not_included', $answer($this->plugin, $main)); // helpdesk code without that plugin
    }
}
