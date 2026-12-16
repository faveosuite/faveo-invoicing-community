<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Listeners;

use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Billing\Listeners\SyncEntitlement;
use App\Services\SubscriptionRenewalService;
use Carbon\CarbonImmutable;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

class SyncEntitlementTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
    }

    public function test_renewed_sets_license_end_to_period_end_with_grace(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $sub->update(['current_period_end' => '2027-03-01']);
        $dates = Mockery::mock(SubscriptionRenewalService::class);
        $dates->shouldReceive('setPeriodEnd')->once()->withArgs(fn ($s, $end, $grace): bool => $s->id === $sub->id
            && CarbonImmutable::parse($end)->toDateString() === '2027-03-01' && $grace === 8)->andReturn([]);
        $this->app->instance(SubscriptionRenewalService::class, $dates);

        $event = resolve(Recorder::class)->record(BillingEventType::SubscriptionRenewed, $sub, ['period_end' => '2027-03-01']);
        resolve(SyncEntitlement::class)->handle($event);
    }

    public function test_cancelled_syncs_license(): void
    {
        $sub = $this->billingSubscription();
        $dates = Mockery::mock(SubscriptionRenewalService::class);
        $dates->shouldReceive('syncLicense')->once();
        $this->app->instance(SubscriptionRenewalService::class, $dates);

        resolve(SyncEntitlement::class)->handle(resolve(Recorder::class)->record(BillingEventType::SubscriptionCancelled, $sub));
    }

    public function test_suspend_and_resume_change_license_status_for_cloud_only(): void
    {
        $sub = $this->billingSubscription();
        $licenses = [];
        $listener = Mockery::mock(SyncEntitlement::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $listener->shouldReceive('isCloud')->andReturn(true, false);
        $listener->shouldReceive('setLicenseStatus')->andReturnUsing(function ($s, int $status) use (&$licenses): void {
            $licenses[] = $status;
        });

        $listener->handle(resolve(Recorder::class)->record(BillingEventType::SubscriptionSuspended, $sub));
        $listener->handle(resolve(Recorder::class)->record(BillingEventType::SubscriptionSuspended, $sub)); // not cloud: nothing

        $this->assertSame([0], $licenses);
    }

    public function test_resume_reactivates_cloud_license(): void
    {
        $sub = $this->billingSubscription();
        $licenses = [];
        $listener = Mockery::mock(SyncEntitlement::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $listener->shouldReceive('isCloud')->andReturn(true);
        $listener->shouldReceive('setLicenseStatus')->andReturnUsing(function ($s, int $status) use (&$licenses): void {
            $licenses[] = $status;
        });

        $listener->handle(resolve(Recorder::class)->record(BillingEventType::SubscriptionResumed, $sub));

        $this->assertSame([1], $licenses);
    }
}
