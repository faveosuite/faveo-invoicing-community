<?php

namespace Tests\Unit\Backend\Services;

use App\Model\Product\Entitlement;
use App\Model\Product\Grant;
use App\Services\FeatureEndReminders;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

class FeatureEndRemindersTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private string $date = '2027-03-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
    }

    private function oneTimeSub(): \App\Model\Product\Subscription
    {
        $sub = $this->billingSubscription('2027-01-30');
        $sub->update(['current_period_end' => null]); // not renewed by billing: a one-time purchase

        return $sub->fresh();
    }

    private function grant(int $subId, string $code, ?string $endsAt): void
    {
        Grant::create(['subscription_id' => $subId, 'code' => $code, 'source' => Grant::DATE, 'ends_at' => $endsAt]);
    }

    public function test_any_date_feature_ending_that_day_is_listed_by_its_label(): void
    {
        $hosting = Entitlement::create(['code' => 'hosting_'.uniqid(), 'label' => 'Hosting', 'type' => 'date', 'is_active' => true]);
        $sub = $this->oneTimeSub();
        $this->grant($sub->id, $hosting->code, $this->date.' 00:00:00');
        $this->grant($sub->id, 'support', '2027-04-01');   // ends another day

        $this->assertSame(['Hosting'], (new FeatureEndReminders)->endingOn($this->date)[$sub->id] ?? null);
    }

    public function test_the_subscription_end_itself_is_listed_too(): void
    {
        $sub = $this->oneTimeSub();
        $sub->update(['ends_at' => $this->date.' 10:00:00']);

        $this->assertSame([__('message.email_subscription_access')], (new FeatureEndReminders)->endingOn($this->date)[$sub->id] ?? null);
    }

    public function test_subscriptions_renewed_by_billing_are_left_to_its_own_reminders(): void
    {
        $hosting = Entitlement::create(['code' => 'hosting_'.uniqid(), 'label' => 'Hosting', 'type' => 'date', 'is_active' => true]);
        $sub = $this->billingSubscription('2027-01-30'); // has a billing period
        $this->grant($sub->id, $hosting->code, $this->date);

        $this->assertArrayNotHasKey($sub->id, (new FeatureEndReminders)->endingOn($this->date));
    }

    public function test_a_fixed_date_feature_is_not_offered_for_renewal(): void
    {
        $promo = Entitlement::create(['code' => 'promo_'.uniqid(), 'label' => 'Launch support', 'type' => 'date', 'is_active' => true]);
        $sub = $this->oneTimeSub();
        $sub->plan->entitlements()->attach($promo->id, ['value' => json_encode(['ends' => 'fixed', 'date' => $this->date])]);
        $this->grant($sub->id, $promo->code, $this->date); // a renewal would set the same date again

        $this->assertArrayNotHasKey($sub->id, (new FeatureEndReminders)->endingOn($this->date));
    }
}
