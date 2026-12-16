<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Migration;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Migration\LegacyChargeRecorder;
use App\Model\Order\Payment;
use App\Plugins\Payment\Dto\LegacySubscriptionCharge;
use App\Services\Payment\ProcessingFee;
use App\Services\Tax\TaxService;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

class LegacyChargeRecorderTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->app->instance(TaxService::class, Mockery::mock(TaxService::class, ['legacyCondition' => ['name' => 'GST', 'value' => '18%']]));
        ProcessingFee::store('razorpay', 0);
    }

    public function test_old_subscription_charge_pays_the_renewal_and_advances_once(): void
    {
        $sub = $this->billingSubscription('2027-01-30', price: 1000);
        $sub->update(['legacy_gateway_subscription_id' => 'razorpay:sub_R1']);
        $charge = new LegacySubscriptionCharge('sub_R1', 'pay_9', 118000, 'INR');

        $this->assertTrue(resolve(LegacyChargeRecorder::class)->record('razorpay', $charge));
        resolve(LegacyChargeRecorder::class)->record('razorpay', $charge); // the same webhook again

        $this->assertSame(1, Payment::where('gateway_reference', 'pay_9')->count());
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
        $this->assertFalse(BillingEvent::where('type', BillingEventType::NeedsAttention)->where('subject_id', $sub->id)->exists());
    }

    public function test_different_amount_is_recorded_and_flagged(): void
    {
        $sub = $this->billingSubscription('2027-01-30', price: 1000);
        $sub->update(['legacy_gateway_subscription_id' => 'stripe:sub_1']);

        resolve(LegacyChargeRecorder::class)->record('stripe', new LegacySubscriptionCharge('sub_1', 'in_1', 99900, 'INR'));

        $this->assertSame(1, Payment::where('gateway_reference', 'in_1')->count());
        $this->assertTrue(BillingEvent::where('type', BillingEventType::NeedsAttention)->exists());
    }

    public function test_unknown_subscription_is_ignored(): void
    {
        $this->assertFalse(resolve(LegacyChargeRecorder::class)->record('razorpay', new LegacySubscriptionCharge('sub_none', 'pay_x', 100, 'INR')));
    }
}
