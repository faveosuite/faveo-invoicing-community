<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Front;

use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Model\Product\ProductGroup;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\DBTestCase;

class StoreProductsTest extends DBTestCase
{
    public function test_the_store_lists_each_products_plans_by_term_with_offers_and_a_page_term(): void
    {
        $this->withoutMiddleware();
        $this->actingAs(User::factory()->create(['country' => 'US']));
        $currency = (string) getCurrencyForClient('US');
        $group = ProductGroup::create(['name' => 'Test store group', 'hidden' => 0, 'pricing_templates_id' => 1]);
        $plan = function (Product $product, string $period, int $days, float $price, int $offer = 0, ?float $renew = null) use ($currency): Plan {
            $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1, 'days' => $days]);
            $plan->periods()->attach((int) DB::table('periods')->insertGetId(['name' => $period, 'days' => (string) $days]));
            PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => $currency, 'add_price' => $price, 'offer_price' => $offer, 'renew_price' => $renew ?? $price]);

            return $plan;
        };
        $both = Product::factory()->create(['group' => $group->id, 'hidden' => 0, 'add_to_contact' => 0]);
        $monthly = $plan($both, 'Test Month', 30, 100);
        $yearly = $plan($both, 'Test Year', 360, 1200, offer: 25, renew: 1100);
        $free = $plan($both, 'Test Trial', 14, 0); // a free trial is not a term to pick
        $yearOnly = Product::factory()->create(['group' => $group->id, 'hidden' => 0, 'add_to_contact' => 0]);
        $plan($yearOnly, 'Test Year', 360, 600);

        $data = $this->getJson("store/{$group->id}/products")->assertOk()->json('data');

        // only the terms every product sells: Month isn't, as one product is sold yearly only
        $this->assertSame(['Test Year'], $data['terms']);
        $this->assertSame('Test Year', $data['default_term']);

        $card = collect($data['products'])->firstWhere('id', $both->id);
        $this->assertSame([$monthly->id, $yearly->id], array_column(array_filter($card['plans'], fn ($p) => ! $p['free']), 'id'));
        $year = collect($card['plans'])->firstWhere('id', $yearly->id);
        $this->assertSame(25, $year['offer_pct']);
        $this->assertSame(900.0, (float) $year['price_raw']);                 // 1200 less 25%, what the cart charges
        $this->assertSame(currencyFormat(1100, $currency, includeSymbol: false), $year['renew']);
        $this->assertSame(currencyFormat(75, $currency, includeSymbol: false), $year['per_month']); // 900 / 12
        $this->assertSame(currencyFormat(100, $currency, includeSymbol: false), $year['original_per_month']);
        $this->assertSame($free->id, $card['fallback_plan_id']); // the card opens on its cheapest plan, a free one first
    }

    public function test_a_plan_with_no_period_or_days_is_sold_one_time_not_as_a_blank_term(): void
    {
        $plan = Plan::factory()->create(['days' => 0]); // a service sold per issue
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 50, 'offer_price' => 0, 'renew_price' => 50]);

        $offer = $plan->load('planPrice', 'periods')->offer('USD');

        $this->assertSame('One Time', $offer['term']);
        $this->assertTrue($offer['one_time']);
        $this->assertNull($offer['per_month']);
        $this->assertNull($offer['renew']);
    }

    public function test_the_admins_price_note_goes_to_the_store_card(): void
    {
        $plan = Plan::factory()->create(['days' => 365]);
        PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 50, 'offer_price' => 0, 'renew_price' => 50, 'price_description' => 'Billed yearly']);

        $this->assertSame('Billed yearly', $plan->load('planPrice', 'periods')->offer('USD')['note']);
    }

    public function test_a_plan_with_unlimited_agents_can_be_renewed_without_an_agent_price(): void
    {
        $product = Product::factory()->create();
        $agents = \App\Services\EntitlementService::agents();
        $plan = function (?string $included) use ($product, $agents): Plan {
            $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1, 'days' => 365]);
            PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 100, 'renew_price' => 100]);
            $plan->entitlements()->attach($agents->id, ['value' => $included]);

            return $plan;
        };
        $unlimited = $plan(null); // empty Agents value: any number of agents, none charged
        $plan('5');               // charges per agent above 5, but has no USD agent price

        $this->assertSame([$unlimited->id], Plan::renewableFor($product->id, false, 'USD')->pluck('id')->all());
    }

    public function test_the_page_offers_shared_terms_shortest_first_and_none_when_products_differ(): void
    {
        $this->withoutMiddleware();
        $this->actingAs(User::factory()->create(['country' => 'US']));
        $currency = (string) getCurrencyForClient('US');
        $plan = function (Product $product, string $period, int $days) use ($currency): void {
            $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1, 'days' => $days]);
            $plan->periods()->attach((int) DB::table('periods')->insertGetId(['name' => $period, 'days' => (string) $days]));
            PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => $currency, 'add_price' => 100, 'offer_price' => 0, 'renew_price' => 100]);
        };
        $group = fn (): ProductGroup => ProductGroup::create(['name' => 'Test store group', 'hidden' => 0, 'pricing_templates_id' => 1]);
        $product = fn (ProductGroup $g): Product => Product::factory()->create(['group' => $g->id, 'hidden' => 0, 'add_to_contact' => 0]);

        // every product sells both: both buttons, opening on the longer
        $same = $group();
        foreach ([$product($same), $product($same)] as $p) {
            $plan($p, 'Test Month', 30);
            $plan($p, 'Test Year', 360);
        }
        $data = $this->getJson("store/{$same->id}/products")->assertOk()->json('data');
        $this->assertSame(['Test Month', 'Test Year'], $data['terms']);
        $this->assertSame('Test Year', $data['default_term']);

        // nothing shared: no page-wide term, each card picks its own
        $mixed = $group();
        $plan($product($mixed), 'Test Month', 30);
        $plan($product($mixed), 'Test Year', 360);
        $data = $this->getJson("store/{$mixed->id}/products")->assertOk()->json('data');
        $this->assertSame([], $data['terms']);
        $this->assertNull($data['default_term']);
    }

    public function test_the_year_button_says_how_much_cheaper_a_month_it_is_than_paying_monthly(): void
    {
        $this->withoutMiddleware();
        $this->actingAs(User::factory()->create(['country' => 'US']));
        $currency = (string) getCurrencyForClient('US');
        $group = ProductGroup::create(['name' => 'Test store group', 'hidden' => 0, 'pricing_templates_id' => 1]);
        $sell = function (float $month, float $year) use ($group, $currency): void {
            $product = Product::factory()->create(['group' => $group->id, 'hidden' => 0, 'add_to_contact' => 0]);
            foreach (['Test Month' => [30, $month], 'Test Year' => [360, $year]] as $period => [$days, $price]) {
                $plan = Plan::factory()->create(['product' => $product->id, 'status' => 1, 'days' => $days]);
                $plan->periods()->attach((int) DB::table('periods')->insertGetId(['name' => $period, 'days' => (string) $days]));
                PlanPrice::factory()->create(['plan_id' => $plan->id, 'currency' => $currency, 'add_price' => $price, 'offer_price' => 0, 'renew_price' => $price]);
            }
        };
        $sell(10, 96);   // 8 a month against 10: 20% cheaper
        $sell(20, 216);  // 18 a month against 20: 10% cheaper

        $savings = $this->getJson("store/{$group->id}/products")->assertOk()->json('data.term_savings');

        // the base term gets none; the year shows the most any product saves, as "up to"
        $this->assertSame(['Test Year' => ['pct' => 20, 'up_to' => true]], $savings);
    }
}
