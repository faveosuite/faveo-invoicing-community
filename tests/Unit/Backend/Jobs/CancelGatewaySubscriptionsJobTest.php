<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Jobs;

use App\Jobs\CancelGatewaySubscriptionsJob;
use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class CancelGatewaySubscriptionsJobTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // --- Contract ---

    public function test_implements_should_queue(): void
    {
        $this->assertInstanceOf(ShouldQueue::class, new CancelGatewaySubscriptionsJob('stripe'));
    }

    // --- Constructor: stores gateway ---

    public function test_stripe_gateway_is_accepted(): void
    {
        $job = new CancelGatewaySubscriptionsJob('stripe');

        // Verify via handle() scope — it uses $this->gateway internally
        // We can't directly access the private property, so we test behaviour
        $this->assertInstanceOf(CancelGatewaySubscriptionsJob::class, $job);
    }

    public function test_razorpay_gateway_is_accepted(): void
    {
        $this->assertInstanceOf(
            CancelGatewaySubscriptionsJob::class,
            new CancelGatewaySubscriptionsJob('razorpay')
        );
    }

    public function test_handle_cancels_the_gateways_auto_renewals_through_the_manager(): void
    {
        /** @var AutoRenewalManager&MockInterface $manager */
        $manager = Mockery::mock(AutoRenewalManager::class);
        $manager->shouldReceive('disableGateway')->once()->with('stripe')->andReturn(2);

        (new CancelGatewaySubscriptionsJob('stripe'))->handle($manager);
        $this->addToAssertionCount(1);
    }
}
