<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Invoicing;

use App\Billing\Invoicing\NoRenewalPrice;
use App\Billing\Invoicing\RenewalPricer;
use App\Http\Controllers\Order\BaseRenewController;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Subscription;
use App\Services\Payment\ProcessingFee;
use App\Services\Tax\TaxService;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

class RenewalPricerTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->app->instance(TaxService::class, Mockery::mock(TaxService::class, ['legacyCondition' => ['name' => 'GST', 'value' => '18%']]));
        ProcessingFee::store('stripe', 2);
    }

    private function sub(): Subscription
    {
        return $this->billingSubscription(price: 1000);
    }

    public function test_total_equals_net_plus_tax_plus_fee(): void
    {
        $price = resolve(RenewalPricer::class)->price($this->sub(), 'Stripe');

        $this->assertSame([100000, 18000, 2360, 120360, 'INR'], [$price->netMinor, $price->taxMinor, $price->feeMinor, $price->totalMinor, $price->currency]);
        $this->assertSame(['name' => 'GST', 'rate' => '18%'], $price->tax);
    }

    public function test_without_gateway_no_fee(): void
    {
        $price = resolve(RenewalPricer::class)->price($this->sub(), null);

        $this->assertSame(0, $price->feeMinor);
        $this->assertSame(118000, $price->totalMinor);
    }

    public function test_plan_line_is_listed(): void
    {
        $sub = $this->sub();

        $lines = resolve(RenewalPricer::class)->price($sub, null)->lines;

        $this->assertSame($sub->plan->name, $lines[0]['label']);
        $this->assertSame(100000, $lines[0]['amount_minor']);
    }

    public function test_no_price_throws(): void
    {
        $sub = $this->sub();
        PlanPrice::where('plan_id', $sub->plan_id)->delete();

        $this->expectException(NoRenewalPrice::class);
        resolve(RenewalPricer::class)->price($sub, null);
    }

    public function test_matches_legacy_renewal_cost_for_same_inputs(): void
    {
        $sub = $this->sub();
        $planPrice = PlanPrice::where('plan_id', $sub->plan_id)->where('currency', 'INR')->first();

        $legacy = (new BaseRenewController)->renewalCost((int) $sub->order_id, $planPrice);

        $this->assertSame((int) round($legacy * 100), resolve(RenewalPricer::class)->price($sub, null)->netMinor);
    }
}
