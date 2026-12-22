<?php

namespace App\License\tests\Backend\Controllers\Admin;

use App\License\Controllers\Admin\LicenseController;
use App\License\Models\Installation;
use App\License\Models\InstallationLog;
use App\License\Models\LicenseCallback;
use App\License\Models\LicenseOption;
use App\License\Requests\LicenseRequest;
use App\License\Models\License;
use App\License\tests\Backend\LicenseTestCase;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class LicenseControllerTest extends LicenseTestCase
{
    private LicenseController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new LicenseController;
    }

    #[Test]
    #[Group('license-admin')]
    public function license_add_creates_a_license_with_a_manual_code(): void
    {
        $product = $this->createProduct();
        $code = 'MANUAL'.strtoupper(substr(uniqid(), -8));
        $request = LicenseRequest::create('/api/admin/license/add', 'POST', [
            'product_id' => $product->id,
            'license_code' => $code,
            'license_require_domain' => 0,
            'license_limit' => 3,
            'license_expire_date' => now()->addYear()->toDateString(),
            'license_comments' => 'Created from test',
            'license_status' => 1,
        ]);

        $response = $this->controller->licenseAdd($request);
        $json = $this->assertSuccessfulJson($response, 201);

        $this->assertSame($code, $json['data']);
        $this->assertDatabaseHas('licenses', [
            'product_id' => $product->id,
            'license_code' => $code,
            'license_limit' => 3,
            'license_status' => 1,
        ]);
    }

    #[Test]
    #[Group('license-admin')]
    public function license_add_generates_code_when_client_id_is_given(): void
    {
        $product = $this->createProduct();
        $user = $this->createUser();
        $request = LicenseRequest::create('/api/admin/license/add', 'POST', [
            'product_id' => $product->id,
            'client_id' => $user->id,
            'license_require_domain' => 0,
            'license_limit' => 1,
            'license_status' => 1,
        ]);

        $response = $this->controller->licenseAdd($request);
        $json = $this->assertSuccessfulJson($response, 201);

        $this->assertNotEmpty($json['data']);
        $this->assertDatabaseHas('licenses', [
            'product_id' => $product->id,
            'user_id' => $user->id,
            'license_status' => 1,
        ]);
    }

    #[Test]
    #[Group('license-admin')]
    public function license_add_rejects_invalid_guard_values(): void
    {
        $request = LicenseRequest::create('/api/admin/license/add', 'POST', [
            'product_id' => 'bad-product',
            'license_code' => 'BADCODE',
            'license_require_domain' => 7,
            'license_status' => 9,
        ]);

        $response = $this->controller->licenseAdd($request);

        $this->assertErrorJson($response, 412);
    }

    #[Test]
    #[Group('license-admin')]
    public function license_update_keeps_the_order_subscription_end_in_step(): void
    {
        $order = Order::factory()->create();
        $subscription = Subscription::factory()->create([
            'order_id' => $order->id,
            'ends_at' => '2027-01-01 10:30:00',
        ]);
        $license = $this->createLicense(['license_order_number' => $order->number]);

        $response = $this->controller->licenseUpdate($this->moduleRequest([
            'id' => $license->id,
            'license_code' => $license->license_code,
            'license_order_number' => $order->number,
            'license_ip' => '127.0.0.1',
            'license_domain' => 'example.test',
            'license_require_domain' => 0,
            'license_limit' => 2,
            'license_expire_date' => '2027-01-01', // same day — time must be kept
            'license_status' => 1,
        ], 'POST'));

        $this->assertSuccessfulJson($response);
        $subscription->refresh();
        $this->assertSame('2027-01-01 10:30:00', (string) $subscription->ends_at);
    }

    #[Test]
    #[Group('license-admin')]
    public function license_update_changes_mutable_fields_and_resets_the_expiry_email_date(): void
    {
        $license = $this->createLicense([
            'license_expire_date' => '2027-01-01',
            'license_expire_email_date' => '2027-01-01',
        ]);
        $order = Order::factory()->create(['product' => $license->product_id, 'client' => $license->user_id, 'serial_key' => $license->license_code]);

        $request = $this->moduleRequest([
            'id' => $license->id,
            'license_code' => $license->license_code,
            'license_order_number' => $order->number,
            'license_ip' => '127.0.0.2',
            'license_domain' => 'updated.example.com',
            'license_require_domain' => 1,
            'license_limit' => 5,
            'license_expire_date' => '2027-02-01',
            'license_comments' => 'Updated from test',
            'license_status' => 0,
        ], 'POST');

        $response = $this->controller->licenseUpdate($request);

        $this->assertSuccessfulJson($response);
        $license->refresh();
        $this->assertSame((string) $order->number, (string) $license->license_order_number);
        $this->assertSame('127.0.0.2', $license->license_ip);
        $this->assertSame('updated.example.com', $license->license_domain);
        $this->assertSame(5, $license->license_limit);
        $this->assertSame(0, $license->license_status);
        $this->assertNotNull($license->license_cancel_date);
        $this->assertNull($license->license_expire_email_date);
    }

    #[Test]
    #[Group('license-admin')]
    public function license_update_returns_error_for_unknown_license(): void
    {
        $response = $this->controller->licenseUpdate($this->moduleRequest([
            'id' => 99999999,
        ], 'POST'));

        $this->assertErrorJson($response, 400);
    }

    #[Test]
    #[Group('license-admin')]
    public function delete_license_removes_license_and_related_records(): void
    {
        $license = $this->createLicense();
        $this->createLicenseCallback(['license' => $license]);
        $this->createInstallation(['license' => $license]);
        $this->createInstallationLog(['license' => $license]);

        $response = $this->controller->deleteLicense($this->moduleRequest(['id' => $license->id], 'POST'));
        $this->assertSuccessfulJson($response);

        $this->assertDatabaseMissing('licenses', ['id' => $license->id]);
        $this->assertSame(0, LicenseCallback::where('license_code', $license->license_code)->count());
        $this->assertSame(0, Installation::where('license_code', $license->license_code)->count());
        $this->assertSame(0, InstallationLog::where('license_code', $license->license_code)->count());
    }

    #[Test]
    #[Group('license-admin')]
    public function delete_license_returns_zero_for_missing_record(): void
    {
        $response = $this->controller->deleteLicense($this->moduleRequest(['id' => 99999999], 'POST'));
        $json = $this->assertSuccessfulJson($response);

        $this->assertArrayNotHasKey('data', $json);
    }

    #[Test]
    #[Group('license-admin')]
    public function show_filters_sorts_and_formats_license_rows(): void
    {
        $product = $this->createProduct(['name' => 'Searchable License Product']);
        $user = $this->createUser(['email' => 'license-search-'.uniqid().'@example.test']);
        $license = $this->createLicense([
            'product_id' => $product->id,
            'user_id' => $user->id,
            'license_code' => 'SEARCH'.strtoupper(substr(uniqid(), -8)),
            'license_domain' => 'search-license.test',
        ]);
        $this->createInstallation(['license' => $license]);
        $this->createLicenseCallback(['license' => $license]);

        $response = $this->controller->show($this->moduleRequest([
            'search_query' => 'search-license.test',
            'sort_field' => 'license_code',
            'sort_order' => 'asc',
            'perPage' => 5,
        ]));
        $json = $this->assertSuccessfulJson($response);
        $row = $json['data']['data'][0];

        $this->assertSame($license->id, $row['id']);
        $this->assertSame($product->name, $row['product_title']);
        $this->assertSame($user->email, $row['client_email']);
        $this->assertSame(1, $row['installation_counts']);
        $this->assertSame(1, $row['call_backs_count']);
    }

    #[Test]
    #[Group('license-admin')]
    public function edit_returns_license_product_and_client_payload(): void
    {
        $product = $this->createProduct(['name' => 'Editable Product']);
        $user = $this->createUser([
            'first_name' => 'License',
            'last_name' => 'Client',
            'email' => 'editable-client-'.uniqid().'@example.test',
        ]);
        $license = $this->createLicense(['product_id' => $product->id, 'user_id' => $user->id]);

        $response = $this->controller->edit($license->id);
        $json = $this->assertSuccessfulJson($response);

        $this->assertSame($license->id, $json['data']['license']['id']);
        $this->assertSame($product->name, $json['data']['product_name'][0]['product_title']);
        $this->assertSame('License Client ('.$user->email.')', $json['data']['client_name'][0]['full_name']);
        $this->assertSame($user->email, $json['data']['license']['user']['email']);
    }

    #[Test]
    #[Group('license-admin')]
    public function cloud_reissue_deletes_installations_for_license_code(): void
    {
        $license = $this->createLicense();
        $this->createInstallation(['license' => $license]);

        $this->controller->reissueLicenseCloud($this->moduleRequest([
            'license_code' => $license->license_code,
        ], 'POST'));

        $this->assertSame(0, Installation::where('license_code', $license->license_code)->count());
    }

    #[Test]
    #[Group('license-admin')]
    public function license_deactivate_sets_status_to_inactive(): void
    {
        $license = $this->createLicense(['license_status' => 1]);

        $this->controller->licenseDeactivate($this->moduleRequest([
            'license_code' => $license->license_code,
        ], 'POST'));

        $this->assertSame(0, $license->refresh()->license_status);
    }

    #[Test]
    #[Group('license-admin')]
    public function update_the_license_code_changes_matching_code(): void
    {
        $license = $this->createLicense();
        $newCode = 'NEW'.strtoupper(substr(uniqid(), -8));

        $updated = $this->controller->updateTheLicenseCode($this->moduleRequest([
            'old_license_code' => $license->license_code,
            'license_code' => $newCode,
        ], 'POST'));

        $this->assertSame(1, $updated);
        $this->assertSame($newCode, $license->refresh()->license_code);
    }

    #[Test]
    #[Group('license-admin')]
    public function sync_creation_adds_plugins_and_options(): void
    {
        $license = $this->createLicense();
        $pluginOne = $this->createProduct(['product_type' => 'addon']);
        $pluginTwo = $this->createProduct(['product_type' => 'addon']);

        $response = $this->controller->syncTheCreationOfLicense($this->moduleRequest([
            'license_code' => $license->license_code,
            'ids' => $pluginOne->id.','.$pluginTwo->id,
            'options' => json_encode([
                ['key' => 'edition', 'value' => 'enterprise'],
                ['key' => '', 'value' => 'ignored'],
            ]),
        ], 'POST'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertEqualsCanonicalizing([$pluginOne->id, $pluginTwo->id], resolve(EntitlementService::class)->pluginIds($license->fresh()));
        $this->assertDatabaseHas('license_options', [
            'option_key' => 'edition',
            'option_group' => (string) $license->id,
            'option_value' => 'enterprise',
        ]);
    }

    #[Test]
    #[Group('license-admin')]
    public function sync_creation_returns_not_found_for_unknown_license(): void
    {
        $response = $this->controller->syncTheCreationOfLicense($this->moduleRequest([
            'license_code' => 'missing-license',
            'ids' => '1',
        ], 'POST'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('License not found', $this->jsonContent($response)['error']);
    }

    #[Test]
    #[Group('license-admin')]
    public function individual_license_info_returns_options_for_license(): void
    {
        $license = $this->createLicense();
        $option = LicenseOption::create([
            'option_key' => 'seat_count',
            'option_value' => '25',
            'option_group' => (string) $license->id,
        ]);

        $response = $this->controller->individualLicenseInfo($this->moduleRequest([
            'license_code' => $license->license_code,
        ]));
        $json = $this->assertSuccessfulJson($response);

        $this->assertSame($option->id, $json['data'][0]['id']);
        $this->assertSame('seat_count', $json['data'][0]['key']);
        $this->assertSame('25', $json['data'][0]['value']);
    }

    #[Test]
    #[Group('license-admin')]
    public function give_license_take_order_returns_order_number(): void
    {
        $license = $this->createLicense(['license_order_number' => 778899]);

        $response = $this->controller->giveLicenseTakeOrder($this->moduleRequest([
            'license_code' => $license->license_code,
        ]));
        $json = $this->assertSuccessfulJson($response);

        $this->assertSame(778899, (int) $json['data']);
    }

    #[Test]
    #[Group('license-admin')]
    public function get_plugin_info_returns_uninstalled_plugin_version_data(): void
    {
        $license = $this->createLicense(['license_expire_date' => null]);
        $plugin = $this->createProduct(['name' => 'Plugin Product']);
        $version = $this->createVersion($plugin, ['version' => '9.9.9', 'file' => 'plugin.zip']);
        $this->grantPlugin($license, $plugin);

        $response = $this->controller->getPluginInfo($this->moduleRequest([
            'license_code' => json_encode([$license->license_code]),
        ]));
        $json = $this->assertSuccessfulJson($response);
        $pluginData = $json['data'][0][0];

        $this->assertSame($plugin->id, $pluginData['id']);
        $this->assertSame($plugin->name, $pluginData['product_name']);
        $this->assertSame($version->version, $pluginData['version']);
        $this->assertSame($license->license_code, $pluginData['license_code']);
    }

    #[Test]
    #[Group('license-admin')]
    public function license_add_takes_a_client_with_a_code_but_never_a_code_twice(): void
    {
        $user = $this->createUser();
        $data = ['product_id' => $this->createProduct()->id, 'client_id' => $user->id, 'license_code' => 'BOTH'.strtoupper(uniqid()),
            'license_require_domain' => 0, 'license_limit' => 0, 'license_status' => 1];

        $this->assertSuccessfulJson($this->controller->licenseAdd(LicenseRequest::create('/', 'POST', $data)), 201);
        $this->assertDatabaseHas('licenses', ['license_code' => $data['license_code'], 'user_id' => $user->id, 'license_limit' => 0]);

        $this->assertErrorJson($this->controller->licenseAdd(LicenseRequest::create('/', 'POST', $data)), 412);
        $this->assertSame(1, License::where('license_code', $data['license_code'])->count());
    }

    #[Test]
    #[Group('license-admin')]
    public function license_update_never_turns_an_empty_limit_into_unlimited(): void
    {
        $license = $this->createLicense(['license_limit' => 3]);

        $this->assertErrorJson($this->controller->licenseUpdate($this->moduleRequest([
            'id' => $license->id, 'license_require_domain' => 0, 'license_status' => 1, 'license_limit' => '',
        ], 'POST')), 412);
        $this->assertSame(3, $license->refresh()->license_limit);
    }

    #[Test]
    #[Group('license-admin')]
    public function an_ended_license_is_listed_as_expired_from_the_next_day(): void
    {
        $license = $this->createLicense(['license_expire_date' => today()]);
        $this->assertFalse($license->refresh()->isExpired());
        $license->update(['license_expire_date' => today()->subDay()]);

        $rows = $this->jsonContent($this->controller->show($this->moduleRequest(['search_query' => $license->license_code])))['data']['data'];
        $this->assertTrue($rows[0]['license_expired']);
    }

    #[Test]
    #[Group('license-admin')]
    public function the_list_filters_by_status_expiry_and_installations(): void
    {
        $product = $this->createProduct();
        $make = fn (array $values): License => $this->createLicense(['product_id' => $product->id, 'license_limit' => 1, 'license_expire_date' => null, ...$values]);
        $never = $make([]);
        $today = $make(['license_expire_date' => today()->toDateString()]); // valid through its last day
        $ended = $make(['license_expire_date' => today()->subDay()->toDateString()]);
        $off = $make(['license_status' => 0]);
        $this->createInstallation(['license' => $never]);
        $this->createInstallation(['license' => $never, 'product_id' => $this->createProduct()->id]); // a plugin takes no place
        $today->update(['license_limit' => 0]);
        $this->createInstallation(['license' => $today]);

        $rows = fn (array $filter): array => $this->jsonContent($this->controller->show($this->moduleRequest(['product_id' => $product->id, 'sort-field' => 'id', 'sort-order' => 'asc', ...$filter])))['data']['data'];
        $ids = fn (array $filter): array => array_column($rows($filter), 'id');
        $this->assertSame([1, 1, 0, 0], array_column($rows([]), 'installation_counts'));
        $this->assertSame([$never->id, $today->id], $ids(['status' => 'active']));
        $this->assertSame([$ended->id], $ids(['status' => 'expired']));
        $this->assertSame([$off->id], $ids(['status' => 'inactive']));
        $this->assertSame([$ended->id], $ids(['till' => today()->subDay()->toDateString()]));
        $this->assertSame([$today->id], $ids(['from' => today()->toDateString()]));
        $this->assertSame([$ended->id, $off->id], $ids(['installs' => 'none']));
        $this->assertSame([$never->id], $ids(['installs' => 'full']));
        $this->assertSame([$today->id], $ids(['installs' => 'free'])); // no limit is never full
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function add(array $values, int $status = 201): mixed
    {
        $response = $this->controller->licenseAdd(LicenseRequest::create('/', 'POST', ['license_limit' => 1, 'license_status' => 1, ...$values]));
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return $status === 201 ? License::where('license_code', $this->jsonContent($response)['data'])->firstOrFail() : $this->jsonContent($response)['message'];
    }

    #[Test]
    #[Group('license-admin')]
    public function a_new_code_ends_with_the_agents(): void
    {
        $product = ['product_id' => $this->createProduct()->id];
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{12}0025$/', $this->add($product + ['agents' => 25])->license_code);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{12}0000$/', $this->add($product)->license_code); // unlimited
        $this->assertSame(['agents'], array_keys($this->add($product + ['agents' => 10000], 412)));
    }

    #[Test]
    #[Group('license-admin')]
    public function pasted_values_are_tidied_and_wrong_ones_named_by_field(): void
    {
        $product = ['product_id' => $this->createProduct()->id];
        $code = strtoupper(substr(uniqid(), -8)).'ABCD0005';
        $license = $this->add($product + [
            'license_code' => strtolower(implode('-', str_split($code, 4))),
            'license_domain' => 'https://acme.technology/, help.acme.com/support', 'license_ip' => '10.0.0.1, 10.0.0.2',
        ]);
        $this->assertSame([$code, 'acme.technology,help.acme.com/support', '10.0.0.1,10.0.0.2'], [$license->license_code, $license->license_domain, $license->license_ip]);

        $errors = $this->add($product + [
            'license_code' => 'AB*D', 'license_domain' => 'acme.com, not a domain', 'license_ip' => '10.0.0.999', 'license_expire_date' => today()->subDay()->toDateString(),
        ], 412);
        $this->assertEqualsCanonicalizing(['license_code', 'license_domain', 'license_ip', 'license_expire_date'], array_keys($errors));

        $service = $this->createProduct();
        \App\Model\Product\Product::whereKey($service->id)->update(['issues_license' => false]);
        $this->assertSame(['product'], array_keys($this->add(['product_id' => $service->id], 412)));
        $this->assertSame(['product'], array_keys($this->add(['product_id' => 99999999], 412)));
    }

    #[Test]
    #[Group('license-admin')]
    public function a_license_for_an_order_takes_what_is_empty_from_it(): void
    {
        $product = $this->createProduct();
        $code = strtoupper(substr(uniqid(), -8)).'WXYZ0003';
        $end = now()->addMonths(6);
        $order = Order::factory()->create(['product' => $product->id, 'client' => $this->createUser()->id, 'serial_key' => $code]);
        $subscription = Subscription::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'ends_at' => $end]);
        resolve(EntitlementService::class)->setDate($subscription, 'support', '2030-01-31');
        $values = ['product_id' => $product->id, 'license_order_number' => $order->number];

        $refused = fn (array $change): string => $this->add([...$values, ...$change], 412)['license_order_number'];
        $this->assertSame(__('license::lang.order_missing'), $refused(['license_order_number' => 'none']));
        $this->assertSame(__('license::lang.order_other_product'), $refused(['product_id' => $this->createProduct()->id]));
        $this->assertSame(__('license::lang.order_other_client'), $refused(['client_id' => $this->createUser()->id]));
        $this->assertSame(__('license::lang.order_other_code', ['code' => $code]), $refused(['license_code' => 'OTHER0001']));

        $license = $this->add($values);
        $this->assertSame([$code, (int) $order->client, $end->toDateString()], [$license->license_code, $license->user_id, EntitlementService::day($license->license_expire_date)]);
        $this->assertSame('2030-01-31', resolve(EntitlementService::class)->currentDates($license)['support']);

        $this->assertSame(__('license::lang.order_has_license'), $refused([]));
    }

    #[Test]
    #[Group('license-admin')]
    public function a_license_whose_order_is_gone_can_still_be_edited(): void
    {
        $license = $this->createLicense(['license_order_number' => '999000111']);
        $this->assertSuccessfulJson($this->controller->licenseUpdate($this->moduleRequest([
            'id' => $license->id, 'license_order_number' => 999000111, 'license_require_domain' => 0, 'license_status' => 1, 'license_limit' => 4,
        ], 'POST')));
        $this->assertSame(4, $license->refresh()->license_limit);
    }
}
