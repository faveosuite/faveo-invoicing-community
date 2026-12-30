<?php

namespace Tests\Unit\Backend\Services;

use App\License\Models\License;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Entitlement;
use App\Model\Product\Grant;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use Tests\DBTestCase;

class EntitlementServiceTest extends DBTestCase
{
    private EntitlementService $service;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new EntitlementService;
        $this->product = Product::factory()->create();
    }

    private function item(string $code, string $type, ?string $default, array $extra = []): Entitlement
    {
        // A fresh install already has agents, updates and support.
        return Entitlement::updateOrCreate(['code' => $code], [
            'label' => ucfirst($code), 'type' => $type, 'default_value' => $default, ...$extra,
        ]);
    }

    private function license(int $orderNumber, ?string $code = null): License
    {
        return License::create([
            'product_id' => $this->product->id,
            'license_code' => $code ?? 'ENT'.uniqid().'X', // ends in a letter: no agent count in the code
            'license_order_number' => (string) $orderNumber,
            'license_limit' => 1,
            'license_status' => 1,
        ]);
    }

    public function test_a_plan_gives_only_the_features_it_includes_typed(): void
    {
        $sla = $this->item('sla', 'boolean', '0');
        $region = $this->item('region', 'select', 'US', ['options' => ['US', 'EU']]);
        $storage = $this->item('storage', 'number', '10');
        $old = $this->item('old', 'boolean', '1', ['is_active' => false]);
        $this->item('chat', 'boolean', '1'); // not on the plan: not sent

        $plan = Plan::factory()->create(['product' => $this->product->id]);
        $plan->entitlements()->attach([$sla->id => ['value' => '1'], $region->id => ['value' => 'EU'], $storage->id => ['value' => null], $old->id => ['value' => '1'],
            EntitlementService::agents()->id => ['value' => '5']]);

        $this->assertSame(
            ['sla' => true, 'region' => 'EU', 'storage' => null, 'agents' => 5], // an empty number is unlimited
            $this->service->forPlan($plan->id),
        );
    }

    public function test_license_keeps_its_copy_when_the_plan_changes_later(): void
    {
        $storage = $this->item('storage', 'number', '5');
        $plan = Plan::factory()->create(['product' => $this->product->id]);
        $plan->entitlements()->attach($storage->id, ['value' => '25']);

        $license = $this->license(111111);
        $this->service->grant($license, $plan->id);

        $plan->entitlements()->updateExistingPivot($storage->id, ['value' => '50']);
        $chat = $this->item('chat', 'boolean', '1');
        $plan->entitlements()->attach($chat->id); // added to the plan after the sale

        $this->assertSame(
            ['storage' => 25],
            $this->service->resolve($license->fresh()),
        );
    }

    public function test_apply_plan_updates_live_licenses_only(): void
    {
        $storage = $this->item('storage', 'number', '5');
        $plan = Plan::factory()->create(['product' => $this->product->id]);

        $live = Order::factory()->create(['product' => $this->product->id, 'number' => 222222, 'order_status' => 'executed']);
        $dead = Order::factory()->create(['product' => $this->product->id, 'number' => 333333, 'order_status' => 'Terminated']);
        foreach ([$live, $dead] as $order) {
            Subscription::factory()->create(['plan_id' => $plan->id, 'order_id' => $order->id, 'product_id' => $this->product->id]);
        }
        $liveLicense = $this->license(222222);
        $deadLicense = $this->license(333333);

        $plan->entitlements()->attach($storage->id, ['value' => '40']);

        $this->assertSame(1, $this->service->applyPlanToOrders($plan));
        $this->assertEquals(['storage' => '40'], $this->grantsOf($liveLicense, 'plan'));
        $this->assertSame([], $this->grantsOf($deadLicense, 'plan'));
    }

    public function test_a_plan_update_also_reaches_orders_without_a_license(): void
    {
        $storage = $this->item('storage', 'number', '5');
        $agents = EntitlementService::agents();
        $plan = Plan::factory()->create(['product' => $this->product->id]);
        $plan->entitlements()->attach([$storage->id => ['value' => '40'], $agents->id => ['value' => '3']]);
        $planGrants = fn (Subscription $s): array => \App\Model\Product\Grant::where('subscription_id', $s->id)->whereNull('license_id')
            ->where('source', 'plan')->pluck('value', 'code')->all();

        $never = Subscription::factory()->create(['plan_id' => $plan->id, 'product_id' => $this->product->id,
            'order_id' => Order::factory()->create(['product' => $this->product->id, 'order_status' => 'executed'])->id]);
        $bought = Subscription::factory()->create(['plan_id' => $plan->id, 'product_id' => $this->product->id,
            'order_id' => Order::factory()->create(['product' => $this->product->id, 'order_status' => 'executed'])->id]);
        \App\Model\Product\Grant::create(['subscription_id' => $bought->id, 'code' => 'agents', 'value' => '7', 'source' => 'plan']);

        $this->assertSame(2, $this->service->liveOrderCount($plan));
        $this->assertSame(2, $this->service->applyPlanToOrders($plan));
        $this->assertEquals(['storage' => '40', 'agents' => '3'], $planGrants($never)); // never got them: takes the plan's agents
        $this->assertEquals(['storage' => '40', 'agents' => '7'], $planGrants($bought)); // agents stay as bought
    }

    public function test_override_wins_until_its_end_date_and_agents_come_from_the_code(): void
    {
        $chat = $this->item('chat', 'boolean', '0');
        $storage = $this->item('storage', 'number', '10');
        EntitlementService::agents();

        $license = $this->license(555555, 'ABCDEFGHIJKL0040');
        $this->service->grant($license, null);
        $this->service->setOverride($license, $chat, '1', null);
        $this->service->setOverride($license, $storage, '50', now()->subDay()->toDateString()); // already ended

        $this->assertSame(
            ['agents' => 40, 'chat' => true],
            $this->sorted($this->service->resolve($license->fresh())),
        );

        $this->service->removeOverride($license, $chat);
        $this->assertArrayNotHasKey('chat', $this->service->resolve($license->fresh())); // not on the plan
        $this->assertArrayNotHasKey('storage', $this->service->resolve($license->fresh()));
    }

    public function test_overrides_carry_to_the_replacing_license(): void
    {
        $chat = $this->item('chat', 'boolean', '0');
        $old = $this->license(666666);
        $new = $this->license(777777);
        $this->service->setOverride($old, $chat, '1', null);

        $this->service->carryOverrides($old->fresh(), $new);

        $this->assertEquals(['chat' => ['value' => '1', 'until' => null]], $this->grantsOf($new, 'admin'));
    }

    public function test_bought_extras_add_to_the_plan_and_overrides_still_win(): void
    {
        $storage = $this->item('storage', 'number', '10');
        $chat = $this->item('chat', 'boolean', '0');
        $sla = $this->item('sla', 'boolean', '0');

        $order = Order::factory()->create(['product' => $this->product->id, 'number' => 999001]);
        $license = $this->license(999001);
        $this->planGrants($license, ['storage' => '10']); // the plan includes 10 GB
        foreach ([[$storage, 15], [$chat, 1], [$sla, 1]] as [$item, $qty]) {
            \App\Model\Order\OrderEntitlement::create([
                'order_id' => $order->id, 'entitlement_id' => $item->id, 'quantity' => $qty, 'unit_price' => 2, 'currency' => 'USD',
            ]);
        }
        $this->service->setOverride($license, $sla, '0', null);

        $this->assertSame(
            ['storage' => 25, 'chat' => true, 'sla' => false],
            $this->service->resolve($license->fresh()),
        );
    }

    public function test_an_unlimited_plan_stays_unlimited_with_bought_units_and_an_unlimited_override_wins(): void
    {
        $storage = $this->item('storage', 'number', '10');
        $mailboxes = $this->item('mailboxes', 'number', '1');
        $order = Order::factory()->create(['product' => $this->product->id, 'number' => 999003]);
        $license = $this->license(999003);
        $this->planGrants($license, ['storage' => null, 'mailboxes' => '2']); // storage unlimited on the plan
        \App\Model\Order\OrderEntitlement::create(['order_id' => $order->id, 'entitlement_id' => $storage->id, 'quantity' => 5, 'unit_price' => 2, 'currency' => 'USD']);
        $this->service->setOverride($license, $mailboxes, null, null);

        $this->assertSame(['storage' => null, 'mailboxes' => null], $this->service->resolve($license->fresh()));
        $this->assertSame(['storage' => null, 'mailboxes' => null], $this->service->payload($license->fresh())['limits']);
    }

    public function test_unlimited_agents_on_the_code_resolve_as_unlimited(): void
    {
        EntitlementService::agents();
        $license = $this->license(123456, 'ABCDEFGHIJKL0000');
        $this->assertNull($this->service->resolve($license)['agents']); // 0000: unlimited
    }

    public function test_normalize_rejects_values_that_do_not_fit_the_type(): void
    {
        $number = $this->item('agents', 'number', null);
        $select = $this->item('region', 'select', null, ['options' => ['US', 'EU']]);
        $bool = $this->item('sla', 'boolean', null);

        $this->assertSame('7', $number->normalize('7'));
        $this->assertFalse($number->normalize('-1'));
        $this->assertFalse($select->normalize('APAC'));
        $this->assertSame('0', $bool->normalize(false));
        $this->assertNull($bool->normalize(''));
    }

    public function test_a_number_feature_not_on_the_plan_counts_only_what_was_bought(): void
    {
        $storage = $this->item('storage', 'number', '10');
        $order = Order::factory()->create(['product' => $this->product->id, 'number' => 999002]);
        $license = $this->license(999002);
        \App\Model\Order\OrderEntitlement::create(['order_id' => $order->id, 'entitlement_id' => $storage->id, 'quantity' => 5, 'unit_price' => 2, 'currency' => 'USD']);

        $this->assertSame(['storage' => 5], $this->service->resolve($license));
    }

    public function test_payload_signs_the_licence_status_and_a_change_raises_the_version(): void
    {
        $license = $this->license(999010);
        $license->update(['license_status' => 1, 'license_expire_date' => now()->addMonth()->toDateString()]);
        $this->assertSame('active', $this->service->payload($license->fresh())['status']);

        $version = (int) $license->fresh()->version;
        $license->fresh()->update(['license_status' => 2]);
        $this->assertSame('suspended', $this->service->payload($license->fresh())['status']);
        $this->assertGreaterThan($version, (int) $license->fresh()->version, 'a product takes it only with a higher version');

        $license->fresh()->update(['license_status' => 1, 'license_expire_date' => now()->subDay()->toDateString()]);
        $this->assertSame('expired', $this->service->payload($license->fresh())['status']);
    }

    public function test_payload_sorts_each_type_into_its_own_list_and_dates_a_temporary_feature(): void
    {
        $sla = $this->item('sla', 'boolean', '0');
        $chat = $this->item('chat', 'boolean', '0');
        $reports = $this->item('reports', 'boolean', '0');
        $storage = $this->item('storage', 'number', null);
        $region = $this->item('region', 'select', null, ['options' => ['us', 'eu']]);
        EntitlementService::agents();

        $license = $this->license(999003, 'ABCDEFGHIJKL0025');
        $this->planGrants($license, ['sla' => '1', 'reports' => '0', 'storage' => null, 'region' => 'eu']);
        $license->update(['license_expire_date' => '2027-01-31 00:00:00']);
        $this->service->writeDates($license, ['updates' => null, 'support' => null]); // never end
        $until = now()->addDays(30)->toDateString();
        $this->service->setOverride($license, $chat, '1', $until); // a 30-day trial

        $payload = $this->service->payload($license->fresh());

        $this->assertSame(1, $payload['v']);
        $this->assertEqualsCanonicalizing(['sla', 'chat'], $payload['features']); // reports is off: not listed
        $this->assertSame(['agents' => 25, 'storage' => null], $this->sorted($payload['limits'])); // empty number = unlimited
        $this->assertSame(['region' => 'eu'], $payload['values']);
        $this->assertSame(['chat' => $until], $payload['ends']); // sla comes from the plan: no end
        $this->assertSame(['license' => '2027-01-31', 'support' => null, 'updates' => null], $this->sorted($payload['expires']));
        $this->assertNotEmpty($payload['issued_at']);

        // The record: renew in a day, keep working 30 days without billing, newest version, signing key.
        $this->assertSame((int) $license->fresh()->version, $payload['version']);
        $this->assertSame(now()->addDay()->toDateString(), substr($payload['renew_after'], 0, 10));
        $this->assertSame(now()->addDays(30)->toDateString(), substr($payload['valid_until'], 0, 10));
        $this->assertSame(resolve(\App\License\Services\Ed25519SigningService::class)->keyId(), $payload['kid']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $payload['kid']);

        // An offline file can't renew: it holds until the license's last day.
        $offline = $this->service->payload($license->fresh(), offline: true);
        $this->assertNull($offline['renew_after']);
        $this->assertStringStartsWith('2027-01-31T23:59:59', (string) $offline['valid_until']);
    }

    public function test_each_date_change_counts_the_version_up(): void
    {
        $chat = $this->item('chat', 'boolean', '0');
        $license = $this->license(999004);
        $this->service->writeDates($license, ['updates' => '2027-05-01', 'support' => null]);

        $this->assertSame(['support' => null, 'updates' => '2027-05-01'], $this->sorted($this->service->currentDates($license))); // null = never
        $version = (int) $license->fresh()->version;

        $license->update(['license_comments' => 'no date change']);
        $this->service->setOverride($license, $chat, '1', null);
        $this->service->setOverride($license, $chat, '1', null); // same again: nothing changed
        $this->assertSame($version + 1, (int) $license->fresh()->version);

        $this->service->setDate($license, 'updates', '2028-05-01');
        $this->assertSame($version + 2, (int) $license->fresh()->version);
        $this->assertSame('2028-05-01', $this->service->payload($license->fresh())['expires']['updates']);
    }

    public function test_plan_date_rules_set_every_date_feature_and_its_renewal(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-19 10:00:00');
        $support = $this->item('support', 'date', null);
        $priority = $this->item('priority_sla', 'date', null); // a new date feature: no code knows it
        $plan = Plan::factory()->create(['product' => $this->product->id]);
        $plan->entitlements()->attach($support->id, ['value' => '{"ends":"custom","every":90,"unit":"day"}']);
        $plan->entitlements()->attach($priority->id, ['value' => '{"ends":"fixed","date":"2027-03-31"}']);

        $ends = $this->service->dateEnds($plan->id, 'purchase', '2027-11-19 10:00:00');
        $this->assertSame(['priority_sla' => '2027-03-31', 'support' => '2027-02-17'], $this->sorted($ends));
        $this->assertArrayNotHasKey('support', $this->service->forPlan($plan->id)); // dates aren't plan values

        $license = $this->license(999006);
        $this->service->writeDates($license, $ends);
        $expires = $this->service->payload($license->fresh())['expires'];
        $this->assertSame('2027-03-31', $expires['priority_sla']);
        $this->assertSame('2027-02-17', $expires['support']);

        // A renewal keeps a custom length as given (it's given once) and a fixed date as it is.
        $renewed = $this->service->dateEnds($plan->id, 'renewal', null, $this->service->currentDates($license));
        $this->assertSame(['priority_sla' => '2027-03-31', 'support' => '2027-02-17'], $this->sorted($renewed));
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_downloads_stop_at_the_end_of_the_date_the_product_limits_them_by(): void
    {
        $order = Order::factory()->create(['product' => $this->product->id, 'number' => 999007]);
        $license = $this->license(999007);
        $this->service->writeDates($license, ['updates' => '2027-03-01']);

        Product::whereKey($this->product->id)->update(['downloads_limited_by' => null]);
        $this->assertNull($this->service->downloadsEndAt($order->fresh()));

        Product::whereKey($this->product->id)->update(['downloads_limited_by' => 'updates']);
        $this->assertSame('2027-03-01 23:59:59', $this->service->downloadsEndAt($order->fresh())?->toDateTimeString());

        $this->service->writeDates($license, ['updates' => null]); // never ends
        $this->assertNull($this->service->downloadsEndAt($order->fresh()));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }

    public function test_extras_follow_order_entitlements(): void
    {
        $storage = $this->item('storage', 'number', '10');
        $order = Order::factory()->create(['product' => $this->product->id, 'number' => 999005]);
        $license = $this->license(999005);

        $extra = \App\Model\Order\OrderEntitlement::create([
            'order_id' => $order->id, 'entitlement_id' => $storage->id, 'quantity' => 5, 'unit_price' => 2, 'currency' => 'USD',
        ]);
        $this->assertSame(['storage' => '5'], $this->grantsOf($license, Grant::EXTRA));

        $extra->update(['quantity' => 8]);
        $this->assertSame(['storage' => '8'], $this->grantsOf($license, Grant::EXTRA));

        $extra->delete();
        $this->assertSame([], $this->grantsOf($license, Grant::EXTRA));
    }

    /** A plan with the Agents row of $value, or without the row when $value is false. */
    private function agentsPlan(string|false|null $value): Plan
    {
        $plan = Plan::factory()->create(['product' => $this->product->id]);
        if ($value !== false) {
            $plan->entitlements()->attach(EntitlementService::agents()->id, ['value' => $value]);
        }

        return $plan;
    }

    public function test_included_agents_come_from_the_plans_agents_row(): void
    {
        $five = $this->agentsPlan('5');
        $this->assertSame(5, EntitlementService::includedAgents($five));
        $this->assertTrue(EntitlementService::perAgent($five));
        $this->assertFalse(EntitlementService::unlimitedAgents($five));

        $this->assertSame(0, EntitlementService::includedAgents($this->agentsPlan('0')));

        $unlimited = $this->agentsPlan(null);
        $this->assertNull(EntitlementService::includedAgents($unlimited));
        $this->assertTrue(EntitlementService::unlimitedAgents($unlimited));

        $flat = $this->agentsPlan(false);
        $this->assertFalse(EntitlementService::perAgent($flat));
        $this->assertNull(EntitlementService::includedAgents($flat));
        $this->assertFalse(EntitlementService::unlimitedAgents($flat));
    }

    public function test_for_plan_gives_agents_only_to_per_agent_plans(): void
    {
        $this->assertSame(['agents' => 5], $this->service->forPlan($this->agentsPlan('5')->id));
        $this->assertSame(['agents' => null], $this->service->forPlan($this->agentsPlan(null)->id));
        $this->assertArrayNotHasKey('agents', $this->service->forPlan($this->agentsPlan(false)->id));
    }

    public function test_the_customer_list_says_what_each_feature_is_and_where_it_comes_from(): void
    {
        $sla = $this->item('sla', 'boolean', '0', ['description' => 'Response and resolution targets.']);
        $chat = $this->item('chat', 'boolean', '0');
        $reports = $this->item('reports', 'boolean', '0');
        $plan = Plan::factory()->create(['product' => $this->product->id]);
        $plan->entitlements()->attach([$sla->id => ['value' => '1']]);
        $license = $this->license(424242);
        $this->service->grant($license, $plan->id);
        $this->service->setOverride($license, $chat, '1', now()->addDays(14)->toDateString()); // a trial
        $this->service->setOverride($license, $reports, '1', null); // given for good

        $rows = collect($this->service->forDisplay($license))->keyBy('code');

        $this->assertSame(['plan', 'Response and resolution targets.', null], [$rows['sla']['source'], $rows['sla']['description'], $rows['sla']['until']]);
        $this->assertSame(['trial', now()->addDays(14)->toDateString()], [$rows['chat']['source'], $rows['chat']['until']]);
        $this->assertSame('gift', $rows['reports']['source']);
    }
}
