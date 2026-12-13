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
                ['id' => $agents, 'mode' => 'included', 'value' => '5', 'trial_value' => '3', 'prices' => [['USD' => ['unit_price' => 2]], ['USD' => ['unit_price' => 20]], []]],
                ['id' => $this->chat->id, 'mode' => 'optional', 'value' => null, 'prices' => [['USD' => ['unit_price' => 4]], ['USD' => ['unit_price' => 40]], []]],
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

        $data = $this->getJson("/pricing/product/{$this->product->id}")->assertOk()->json('data');
        $chat = collect($data['features'])->firstWhere('id', $this->chat->id);
        $this->assertSame('optional', $chat['mode']);
        $this->assertEquals(40, $chat['prices'][1]['USD']['unit_price']);
        $this->assertSame('3', collect($data['features'])->firstWhere('id', $agents)['trial_value']);
        $this->assertFalse($data['mixed']);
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

        $trials = $this->payload();
        $trials['terms'][1] = $trials['terms'][2];
        $this->putJson("/pricing/product/{$this->product->id}", $trials)->assertStatus(412);
    }

    public function test_an_add_on_needs_a_price_and_the_error_names_the_option(): void
    {
        $payload = $this->payload();
        $payload['features'][1]['prices'] = [['USD' => ['unit_price' => 4]], [], []];

        $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertStatus(412)
            ->assertJsonFragment(['1 Year: '.__('message.entitlement_optional_needs_price', ['key' => 'Chat'])]);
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

    public function test_warnings_and_the_lists(): void
    {
        $payload = $this->payload(['currencies' => ['USD', 'INR']]);
        $payload['terms'][0]['prices']['INR'] = $this->price(800);
        $payload['terms'][1]['prices']['INR'] = $this->price(8000);
        $payload['features'][1]['prices'][0]['INR'] = ['unit_price' => 300]; // monthly chat in both, yearly only in USD
        $this->putJson("/pricing/product/{$this->product->id}", $payload)->assertOk()
            ->assertJsonPath('data.warnings', [__('message.pricing_warn_addon_price', ['feature' => 'Chat', 'term' => '1 Year', 'currencies' => 'INR'])]);

        $row = collect($this->getJson('/pricing/products?limit=5&search-query=Desk')->assertOk()->json('data.data'))->firstWhere('id', $this->product->id);
        $this->assertSame(['1 Month', '1 Year', __('message.pricing_free_trial')], array_column($row['terms'], 'name'));

        $group = \App\Model\Product\ProductGroup::factory()->create();
        DB::table('products')->where('id', $this->product->id)->update(['group' => $group->id]);
        $this->getJson("/pricing/group/{$group->id}")->assertOk()
            ->assertJsonPath('data.products.0.product.id', $this->product->id)
            ->assertJsonPath('data.products.0.terms.1.prices.USD.add_price', '100');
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
}
