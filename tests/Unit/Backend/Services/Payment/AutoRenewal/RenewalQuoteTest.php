<?php

namespace Tests\Unit\Backend\Services\Payment\AutoRenewal;

use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Services\Payment\AutoRenewal\RenewalQuote;
use App\Services\Payment\ProcessingFee;
use App\Services\Tax\TaxService;
use App\User;
use Mockery;
use Tests\DBTestCase;

class RenewalQuoteTest extends DBTestCase
{
    private function setUpQuote(string $tax = '18%', string $currency = 'USD'): array
    {
        $tax === '' ?: $this->app->instance(TaxService::class, Mockery::mock(TaxService::class, ['legacyCondition' => ['name' => 'GST', 'value' => $tax]]));
        \App\Model\Common\Setting::where('id', 1)->update(['default_currency' => 'USD']);
        \App\Model\Payment\TaxOption::where('id', 1)->update(['inclusive' => 0, 'rounding' => 0]);
        ProcessingFee::store('stripe', 3);
        $user = User::factory()->create(['country' => 'US']);
        $product = Product::factory()->create();
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => 365]);
        PlanPrice::create(['plan_id' => $plan->id, 'currency' => $currency, 'add_price' => 100, 'renew_price' => 100, 'no_of_agents' => 0]);
        $order = Order::create(['client' => $user->id, 'product' => $product->id, 'order_status' => 'executed', 'number' => mt_rand(100000, 999999)]);

        return [$order, $plan->fresh(), $user];
    }

    public function test_quote_adds_fee_after_tax(): void
    {
        [$order, $plan, $user] = $this->setUpQuote();

        $q = RenewalQuote::for($order, $plan, $user, 'stripe');

        $this->assertSame([100.0, 18.0, 18.0, 3.0, 3.54, 121.54, 'USD', 12], [$q->net, $q->taxRate, $q->taxAmount, $q->feePercent, $q->feeAmount, $q->total, $q->currency, $q->intervalMonths]);
        $this->assertSame(12154, $q->totalMinor());
    }

    public function test_no_price_in_currency_returns_null(): void
    {
        [$order, $plan, $user] = $this->setUpQuote(currency: 'EUR');

        $this->assertNull(RenewalQuote::for($order, $plan, $user, 'stripe'));
    }

    public function test_round_trips_through_array(): void
    {
        [$order, $plan, $user] = $this->setUpQuote();
        $q = RenewalQuote::for($order, $plan, $user, 'stripe');

        $this->assertEquals($q, RenewalQuote::fromArray($q->toArray()));
        $this->assertSame('usd-12154-12m-'.substr(md5('Helpdesk'), 0, 8), $q->priceKey('Helpdesk'));
    }

    public function test_tax_uses_the_order_owner_not_the_logged_in_user(): void
    {
        // Cron, webhooks and admin sessions price renewals too: the owner's zip, city and exemption decide the tax.
        $tax = Mockery::mock(TaxService::class);
        $tax->shouldReceive('legacyCondition')->andReturnUsing(fn (int $p, object $u): array => $u->is_tax_exempt
            ? ['name' => 'null', 'type' => 'tax', 'value' => '0%'] : ['name' => 'GST', 'value' => '18%']);
        [$order, $plan, $user] = $this->setUpQuote('');
        $this->app->instance(TaxService::class, $tax);
        $user->forceFill(['is_tax_exempt' => 1, 'zip' => '94016'])->save();
        $this->actingAs(User::factory()->create(['is_tax_exempt' => 0]));

        $this->assertSame(0.0, RenewalQuote::for($order, $plan, $user->fresh(), 'stripe')?->taxAmount);
        $tax->shouldHaveReceived('legacyCondition')->with(Mockery::any(), Mockery::on(fn (object $u): bool => $u->zip === '94016'), Mockery::any());
    }
}
