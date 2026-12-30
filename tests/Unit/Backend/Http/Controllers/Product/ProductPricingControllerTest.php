<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Product;

use App\Model\Payment\Period;
use App\Model\Payment\Plan;
use App\Model\Product\Entitlement;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\DBTestCase;

class ProductPricingControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    private Product $product;

    private Entitlement $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
        $this->product = Product::factory()->create(['name' => 'Desk']);
        $this->chat = Entitlement::create(['code' => 'chat_'.uniqid(), 'label' => 'Chat', 'type' => 'boolean', 'default_value' => '0', 'is_active' => true]);
    }

    private function period(string $name): int
    {
        return (int) Period::where('name', $name)->value('id');
    }

    private function price(int $add, ?int $renew = null): array
    {
        return ['add_price' => $add, 'renew_price' => $renew ?? $add, 'offer_price' => null];
    }

    /** Monthly + Yearly + a 7-day trial; 5 agents (3 in the trial), chat an add-on priced per option. */
    private function payload(array $overrides = []): array
    {
        $agents = EntitlementService::agents()->id;

        return [
            'currencies' => ['USD'],
            'terms' => [
                ['id' => null, 'is_trial' => false, 'period_id' => $this->period('1 Month'), 'status' => true, 'price_description' => 'Per month', 'prices' => ['USD' => $this->price(10)]],
                ['id' => null, 'is_trial' => false, 'period_id' => $this->period('1 Year'), 'status' => true, 'prices' => ['USD' => $this->price(100, 90)]],
                ['id' => null, 'is_trial' => true, 'days' => 7, 'status' => true, 'prices' => ['USD' => ['add_price' => 50, 'renew_price' => 15]]],
            ],
            'features' => [
                // The trial sets its own: 3 agents, and chat included though the paid options sell it
                ['id' => $agents, 'mode' => 'included', 'value' => '5', 'prices' => [['USD' => ['unit_price' => 2]], ['USD' => ['unit_price' => 20]], []],
                    'terms' => [null, null, ['mode' => 'included', 'value' => '3']]],
                ['id' => $this->chat->id, 'mode' => 'optional', 'value' => null, 'prices' => [['USD' => ['unit_price' => 4]], ['USD' => ['unit_price' => 40]], []],
                    'terms' => [null, null, ['mode' => 'included', 'value' => '1']]],
            ],
            ...$overrides,
        ];
    }

    public function test_saving_creates_one_plan_per_option_with_the_same_features(): void
    {
        $this->putJson("/pricing/product/{$this->product->id}", $this->payload())->assertOk()
            ->assertJsonPath('data.terms.0.name', '1 Month')
            ->assertJsonPath('data.terms.2.is_trial', true);

        $plans = Plan::where('product', $this->product->id)->get();
        $this->assertCount(3, $plans);
        $monthly = $plans->firstWhere('days', '30');
        $yearly = $plans->firstWhere('days', '366');
        $trial = $plans->firstWhere('is_trial', true);

        $this->assertSame('Desk 1 Month', $monthly->name);
        $this->assertDatabaseHas('plan_prices', ['plan_id' => $yearly->id, 'currency' => 'USD', 'add_price' => 100, 'renew_price' => 90]);
        $this->assertDatabaseHas('plan_prices', ['plan_id' => $trial->id, 'currency' => 'USD', 'add_price' => 0, 'renew_price' => 0]); // free; the client picks a paid option after it
        $this->assertSame('7', $trial->days);

        // Features once, prices per option; the trial: included only, its own agents.
        $agents = EntitlementService::agents()->id;
        $this->assertSame('5', DB::table('plan_entitlements')->where(['plan_id' => $yearly->id, 'entitlement_id' => $agents])->value('value'));
        $this->assertSame('3', DB::table('plan_entitlements')->where(['plan_id' => $trial->id, 'entitlement_id' => $agents])->value('value'));
        $this->assertDatabaseHas('entitlement_prices', ['plan_id' => $monthly->id, 'entitlement_id' => $this->chat->id, 'unit_price' => 4]);
        $this->assertDatabaseHas('entitlement_prices', ['plan_id' => $yearly->id, 'entitlement_id' => $this->chat->id, 'unit_price' => 40]);
        $this->assertDatabaseMissing('entitlement_prices', ['plan_id' => $trial->id]);
        $this->assertDatabaseHas('plan_entitlements', ['plan_id' => $trial->id, 'entitlement_id' => $this->chat->id]); // the trial's own choice
        $this->assertDatabaseMissing('plan_entitlements', ['plan_id' => $monthly->id, 'entitlement_id' => $this->chat->id]); // an add-on there

        $data = $this->getJson("/pricing/product/{$this->product->id}")->assertOk()->json('data');
        $chat = collect($data['features'])->firstWhere('id', $this->chat->id);
        $this->assertSame('optional', $chat['mode']);
        $this->assertEquals(40, $chat['prices'][1]['USD']['unit_price']);
        // The trial's own settings come back in its place in `terms`
        $this->assertSame(['mode' => 'included', 'value' => '3'], collect($data['features'])->firstWhere('id', $agents)['terms'][2]);
        $this->assertSame('included', $chat['terms'][2]['mode']);
        $this->assertFalse($data['mixed']);
    }

    public function test_every_problem_is_refused_before_saving_each_on_its_own_box(): void
    {
        $payload = $this->payload(['currencies' => ['USD', 'INR']]);
        $payload['terms'][0]['prices']['INR'] = ['add_price' => 500, 'renew_price' => null, 'offer_price' => null]; // monthly: priced in both
        // Yearly: no INR price. Agents: a limit that isn't a number on monthly. Chat: an add-on with no INR price on monthly,
        // and a negative USD price on yearly. Updates: a custom length with no number on monthly.
        $payload['features'][0]['terms'] = [['mode' => 'included', 'value' => 'lots'], null, ['mode' => 'included', 'value' => '3']];
        $payload['features'][1]['prices'] = [['USD' => ['unit_price' => 4]], ['USD' => ['unit_price' => -1]], []];
        $updates = Entitlement::create(['code' => 'upd_'.uniqid(), 'label' => 'Updates', 'type' => 'date', 'is_active' => true]);
        $payload['terms'][0]['dates'] = [$updates->id => ['ends' => 'custom', 'every' => null, 'unit' => 'day']];

        // The app answers a refused form with 412 and { message: { field: [text] } }
        $fields = fn ($res): array => array_keys($res->assertStatus(412)->json('message'));

        $this->assertContains('features.1.prices.1.USD.unit_price', $fields($this->putJson("/pricing/product/{$this->product->id}", $payload))); // negative
        $this->assertSame(0, Plan::where('product', $this->product->id)->count()); // nothing was written

        // With the negative price fixed, the rest come back together
        $payload['features'][1]['prices'][1] = ['USD' => ['unit_price' => 40]];
        $this->assertEqualsCanonicalizing([
            'terms.1.prices.INR.add_price',            // yearly has no INR price
            'features.0.terms.0.value',                // "lots" agents
            'features.1.prices.0.INR.unit_price',      // the add-on has no INR price on monthly
            'features.1.prices.1.INR.unit_price',      // …nor on yearly
            "terms.0.dates.{$updates->id}",            // a custom length with no number
        ], $fields($this->putJson("/pricing/product/{$this->product->id}", $payload)));
        $this->assertSame(0, Plan::where('product', $this->product->id)->count());
    }

    public function test_each_option_can_set_a_feature_its_own_way(): void
    {
        $agents = EntitlementService::agents()->id;
        $payload = $this->payload();
        // Monthly: chat off, 5 agents. Yearly: chat included, 10 agents. Trial: as the feature says.
        $payload['features'][0]['terms'] = [['mode' => 'included', 'value' => '5'], ['mode' => 'included', 'value' => '10'], null];
        $payload['features'][1]['terms'] = [['mode' => 'none', 'value' => null], ['mode' => 'included', 'value' => '1'], null];
        $payload['features'][1]['prices'] = [[], [], []];

        $res = $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertOk();

        $plans = Plan::where('product', $this->product->id)->get();
        $monthly = $plans->firstWhere('days', '30');
        $yearly = $plans->firstWhere('days', '366');
        $this->assertDatabaseHas('plan_entitlements', ['plan_id' => $monthly->id, 'entitlement_id' => $agents, 'value' => '5']);
        $this->assertDatabaseHas('plan_entitlements', ['plan_id' => $yearly->id, 'entitlement_id' => $agents, 'value' => '10']);
        $this->assertDatabaseMissing('plan_entitlements', ['plan_id' => $monthly->id, 'entitlement_id' => $this->chat->id]);
        $this->assertDatabaseHas('plan_entitlements', ['plan_id' => $yearly->id, 'entitlement_id' => $this->chat->id]);

        // The editor gets each option's setting back, and chat counts as included because one option has it
        $chat = collect($res->json('data.features'))->firstWhere('id', $this->chat->id);
        $this->assertSame('included', $chat['mode']);
        $this->assertSame('none', $chat['terms'][0]['mode']);
        $this->assertSame('included', $chat['terms'][1]['mode']);
        $this->assertSame('none', $chat['terms'][2]['mode']); // the trial sent nothing: an add-on isn't on it
    }

    public function test_saving_again_updates_the_same_rows(): void
    {
        $this->putJson("/pricing/product/{$this->product->id}", $this->payload())->assertOk();
        $terms = $this->getJson("/pricing/product/{$this->product->id}")->json('data.terms');
        $ids = array_column($terms, 'id');
        $priceId = DB::table('plan_prices')->where('plan_id', $ids[0])->value('id');

        $payload = $this->payload();
        foreach ($payload['terms'] as $i => $term) {
            $payload['terms'][$i]['id'] = $ids[$i];
        }
        $payload['terms'][0]['prices']['USD'] = $this->price(12);
        $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertOk();

        $this->assertSame($ids, Plan::where('product', $this->product->id)->orderBy('id')->pluck('id')->all());
        $this->assertDatabaseHas('plan_prices', ['id' => $priceId, 'add_price' => 12]); // updated in place
    }

    public function test_an_option_on_sale_needs_every_price_and_options_cannot_repeat(): void
    {
        $missing = $this->payload();
        $missing['terms'][1]['prices'] = [];
        $this->putJson("/pricing/product/{$this->product->id}", $missing)->assertStatus(412)
            ->assertJsonFragment(['1 Year needs a price in USD to be on sale.']);

        // The renewal price may be left out: it is the price; a decimal price gets a readable message.
        $noRenew = $this->payload();
        $noRenew['terms'][1]['prices']['USD'] = ['add_price' => 70, 'renew_price' => null, 'offer_price' => null];
        $this->putJson("/pricing/product/{$this->product->id}", $noRenew)->assertOk();
        $this->assertDatabaseHas('plan_prices', ['add_price' => 70, 'renew_price' => 70]);
        $noRenew['terms'][1]['prices']['USD']['add_price'] = 9.5;
        $this->putJson("/pricing/product/{$this->product->id}", $noRenew)->assertStatus(412)
            ->assertJsonFragment(['Prices must be whole numbers of 0 or more.']);
        Plan::where('product', $this->product->id)->get()->each->delete();

        $offSale = $missing;
        $offSale['terms'][1]['status'] = false; // off sale: may lack a price
        $this->putJson("/pricing/product/{$this->product->id}", $offSale)->assertOk();

        $twice = $this->payload();
        $twice['terms'][1]['period_id'] = $this->period('1 Month');
        $this->putJson("/pricing/product/{$this->product->id}", $twice)->assertStatus(412);
        $twice['terms'][1]['status'] = false; // a retired plan may share the term of the one on sale
        $this->putJson("/pricing/product/{$this->product->id}", $twice)->assertOk();
        Plan::where('product', $this->product->id)->get()->each->delete();

        $trials = $this->payload();
        $trials['terms'][1] = $trials['terms'][2];
        $this->putJson("/pricing/product/{$this->product->id}", $trials)->assertStatus(412);
    }

    public function test_an_add_on_needs_a_price_and_the_error_names_the_option(): void
    {
        $payload = $this->payload();
        $payload['features'][1]['prices'] = [['USD' => ['unit_price' => 4]], [], []];

        // Said on the add-on's price box for that option, before anything is written
        $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertStatus(412)
            ->assertJsonPath('message', ['features.1.prices.1.USD.unit_price' => __('message.pricing_addon_price_required', ['feature' => 'Chat', 'term' => '1 Year', 'currencies' => 'USD'])]);
        $this->assertFalse(Plan::where('product', $this->product->id)->exists()); // all or nothing
    }

    public function test_a_removed_option_is_deleted_unless_orders_use_it(): void
    {
        $this->putJson("/pricing/product/{$this->product->id}", $this->payload())->assertOk();
        $terms = $this->getJson("/pricing/product/{$this->product->id}")->json('data.terms');
        $payload = $this->payload();
        foreach ($payload['terms'] as $i => $term) {
            $payload['terms'][$i]['id'] = $terms[$i]['id'];
        }
        $withoutYearly = $payload;
        unset($withoutYearly['terms'][1]);
        $withoutYearly['terms'] = array_values($withoutYearly['terms']);
        $withoutYearly['features'][0]['prices'] = [['USD' => ['unit_price' => 2]], []];
        $withoutYearly['features'][1]['prices'] = [['USD' => ['unit_price' => 4]], []];

        Subscription::factory()->create(['plan_id' => $terms[1]['id'], 'product_id' => $this->product->id]);
        $this->putJson("/pricing/product/{$this->product->id}", $withoutYearly)->assertStatus(412);
        $this->assertTrue(Plan::whereKey($terms[1]['id'])->exists());

        Subscription::where('plan_id', $terms[1]['id'])->delete();
        $this->putJson("/pricing/product/{$this->product->id}", $withoutYearly)->assertOk();
        $this->assertFalse(Plan::whereKey($terms[1]['id'])->exists());
    }

    public function test_warnings_and_the_list(): void
    {
        $payload = $this->payload(['currencies' => ['USD', 'INR']]);
        $payload['terms'][0]['prices']['INR'] = $this->price(800);
        $payload['terms'][1]['prices']['INR'] = $this->price(8000);
        $payload['features'][1]['prices'][0]['INR'] = ['unit_price' => 300]; // monthly chat in both, yearly only in USD
        // An add-on customers can't buy in INR isn't saved: the gap is said on its box
        $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertStatus(412)
            ->assertJsonPath('message', ['features.1.prices.1.INR.unit_price' => __('message.pricing_addon_price_required', ['feature' => 'Chat', 'term' => '1 Year', 'currencies' => 'INR'])]);
        $payload['features'][1]['prices'][1]['INR'] = ['unit_price' => 3000];
        $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertOk()->assertJsonPath('data.warnings', []);

        $row = collect($this->getJson('/pricing/products?limit=5&search-query=Desk')->assertOk()->json('data.data'))->firstWhere('id', $this->product->id);
        $this->assertSame(['1 Month', '1 Year', __('message.pricing_free_trial')], array_column($row['terms'], 'name'));

        $this->getJson('/pricing/plan/'.$row['terms'][0]['id'])->assertOk()->assertJsonPath('data.product_id', $this->product->id);
    }

    public function test_an_old_plan_with_no_term_saves_and_keeps_its_days(): void
    {
        $old = Plan::factory()->create(['product' => $this->product->id, 'days' => '365', 'status' => 1]);
        $old->planPrice()->create(['currency' => 'USD', 'add_price' => 50, 'renew_price' => 50]);

        $terms = $this->getJson("/pricing/product/{$this->product->id}")->assertOk()->json('data.terms');
        $this->assertNull($terms[0]['period_id']);
        $this->assertSame('1 Year', $terms[0]['name']);

        $this->putJson("/pricing/product/{$this->product->id}", [
            'currencies' => ['USD'], 'features' => [],
            'terms' => [['id' => $old->id, 'is_trial' => false, 'period_id' => null, 'status' => true, 'prices' => ['USD' => $this->price(60)]]],
        ])->assertOk();
        $this->assertSame('365', $old->fresh()->days);
        $this->assertDatabaseHas('plan_prices', ['plan_id' => $old->id, 'add_price' => 60]);

        // A new option needs its term.
        $this->putJson("/pricing/product/{$this->product->id}", [
            'currencies' => ['USD'], 'features' => [],
            'terms' => [['id' => null, 'is_trial' => false, 'period_id' => null, 'status' => true, 'prices' => ['USD' => $this->price(60)]]],
        ])->assertStatus(412);
    }

    public function test_the_list_filters_by_group_sale_and_currency(): void
    {
        $name = 'Zq'.uniqid();
        DB::table('products')->where('id', $this->product->id)->update(['name' => $name]);
        $found = fn (string $query): bool => $this->getJson("/pricing/products?search-query={$name}&{$query}")->assertOk()->json('data.total') === 1;

        $this->assertTrue($found('sale=off'));
        $this->putJson("/pricing/product/{$this->product->id}", $this->payload())->assertOk();

        $this->assertTrue($found('sale=on'));
        $this->assertFalse($found('sale=off'));
        $this->assertTrue($found('currency=USD'));
        $this->assertFalse($found('currency=INR'));
        $this->assertTrue($found('group='.$this->product->group));
        $this->assertFalse($found('group=999999'));
    }

    public function test_trials_that_are_off_do_not_count_and_need_no_days(): void
    {
        $url = "/pricing/product/{$this->product->id}";
        $terms = $this->payload();
        $terms['terms'][1] = ['id' => null, 'is_trial' => true, 'days' => null, 'status' => false, 'prices' => []];
        $this->putJson($url, $terms)->assertOk();
        $this->assertSame(2, Plan::where('product', $this->product->id)->where('is_trial', true)->count());

        $terms['terms'][2]['days'] = 0; // the one on offer
        $this->putJson($url, $terms)->assertStatus(412)->assertJsonFragment([__('message.pricing_trial_days_range')]);
    }

    public function test_the_editor_says_how_each_option_offers_a_feature(): void
    {
        $agents = EntitlementService::agents()->id;
        $extra = Entitlement::create(['code' => 'extra_'.uniqid(), 'label' => 'Extra', 'type' => 'boolean', 'default_value' => '0', 'is_active' => true]);
        $payload = $this->payload();
        // Chat only in the trial, Extra sold on both paid options; a yearly offer and a monthly price description.
        $payload['features'][1]['mode'] = 'included';
        $payload['features'][1]['terms'] = [['mode' => 'none', 'value' => null], ['mode' => 'none', 'value' => null], ['mode' => 'included', 'value' => '1']];
        $payload['features'][] = ['id' => $extra->id, 'mode' => 'optional', 'value' => null, 'prices' => [['USD' => ['unit_price' => 4]], ['USD' => ['unit_price' => 40]], []]];
        $payload['terms'][1]['prices']['USD']['offer_price'] = 10;

        $data = $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertOk()->json('data');
        $feature = fn (array $data, int $id): array => collect($data['features'])->firstWhere('id', $id);
        $modes = fn (array $f): array => [$f['mode'], ...array_column($f['terms'], 'mode')];
        $this->assertSame(['included', 'included', 'included', 'included'], $modes($feature($data, $agents)));
        $this->assertSame(['included', 'none', 'none', 'included'], $modes($feature($data, $this->chat->id))); // the trial alone gives it
        $this->assertSame('1', $feature($data, $this->chat->id)['value']);
        $this->assertSame(['optional', 'optional', 'optional', 'none'], $modes($feature($data, $extra->id)));
        $this->assertSame([true, false], [$data['terms'][2]['is_trial'], $data['mixed']]);
        $this->assertSame('Per month', $data['terms'][0]['price_description']);
        $this->assertEquals(10, $data['terms'][1]['prices']['USD']['offer_price']);
        $this->assertNull($data['terms'][0]['prices']['USD']['offer_price']);

        // Extra taken off yearly, Chat taken off the form: neither stays there
        $payload['features'][2]['terms'] = [null, ['mode' => 'none', 'value' => null], null];
        unset($payload['features'][1]);
        $payload['features'] = array_values($payload['features']);
        foreach ($payload['terms'] as $i => $term) {
            $payload['terms'][$i]['id'] = $data['terms'][$i]['id'];
        }
        $data = $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertOk()->json('data');
        $this->assertSame(['none', 'none', 'none', 'none'], $modes($feature($data, $this->chat->id)));
        $this->assertSame(['optional', 'optional', 'none', 'none'], $modes($feature($data, $extra->id)));
    }

    public function test_agents_must_fit_four_digits_and_a_trial_is_named_in_its_errors(): void
    {
        $agents = ['mode' => 'included', 'value' => '10000'];
        $payload = $this->payload();
        $payload['features'][0]['terms'] = [null, $agents, $agents];
        $message = fn (string $term): string => __('message.pricing_bad_value', ['feature' => EntitlementService::agents()->label, 'term' => $term]);

        $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertStatus(412)->assertJsonPath('message', [
            'features.0.terms.1.value' => $message('1 Year'),
            'features.0.terms.2.value' => $message(__('message.pricing_free_trial')),
        ]);
    }
}
