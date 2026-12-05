<?php

namespace Tests\Unit\Backend\Plugins\Payment;

use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Plugins\Payment\Gateways\RazorpayGateway;
use App\Plugins\Payment\Gateways\StripeGateway;
use App\Services\Payment\SubscriptionService;
use Tests\Fakes\FakeSubscriptionGateway;
use Tests\TestCase;

class SubscriptionCapabilitiesTest extends TestCase
{
    public function test_capabilities_are_declared_per_driver(): void
    {
        $this->assertTrue((new StripeGateway('sk_test'))->capabilities()->supportsInterval(36));
        $this->assertSame(730, (new StripeGateway('sk_test'))->capabilities()->maxFirstChargeDelayDays);
        $this->assertFalse((new RazorpayGateway('k', 's'))->capabilities()->supportsInterval(24));
        $this->assertSame(15, (new RazorpayGateway('k', 's'))->capabilities()->minFirstChargeDelayMinutes);
        $this->assertTrue((new RazorpayGateway('k', 's'))->capabilities()->needsApprovalOnCreate);
    }

    public function test_subscription_service_passes_through_to_the_fake(): void
    {
        $fake = FakeSubscriptionGateway::install('Stripe');
        $fake->snapshots['sub_1'] = new SubscriptionSnapshot('sub_1', 'active', 1_800_000_000);

        $service = resolve(SubscriptionService::class);
        $this->assertSame('active', $service->fetchSubscription('Stripe', 'sub_1')->status);
        $this->assertTrue($service->supports('Stripe'));
        $this->assertFalse($service->supports('Nope'));
        $this->assertSame([1, 3, 6, 12, 24, 36], $service->capabilities('Stripe')->intervalMonths);

        $service->cancelSubscription('Stripe', 'sub_1');
        $this->assertSame('cancelled', $service->cancelSubscription('Stripe', 'sub_1')->status); // idempotent
        $this->assertCount(2, $fake->callsTo('cancelSubscription'));
    }
}
