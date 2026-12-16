<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Subscriptions;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Subscriptions\BillingStatus;
use App\Billing\Subscriptions\PeriodAdvancer;
use App\Services\SubscriptionRenewalService;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

class PeriodAdvancerTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
    }

    public function test_advance_sets_period_and_records_renewed(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $sub->update(['billing_status' => 'past_due', 'needs_attention_at' => now()]);
        $invoice = $this->renewalInvoice($sub);

        resolve(PeriodAdvancer::class)->advance($sub, $invoice);

        $sub->refresh();
        $this->assertSame('2027-01-31', $sub->current_period_start->toDateString());
        $this->assertSame('2027-03-01', $sub->current_period_end->toDateString());
        $this->assertSame(BillingStatus::Active, $sub->billing_status);
        $this->assertNull($sub->needs_attention_at);
        $event = BillingEvent::where('subject_id', $sub->id)->where('type', BillingEventType::SubscriptionRenewed)->sole();
        $this->assertSame('2027-03-01', $event->payload['period_end']);
        $this->assertSame($invoice->id, $event->payload['invoice_id']);
    }

    public function test_stale_invoice_does_not_move_period_back(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $old = $this->renewalInvoice($sub);
        $sub->update(['current_period_end' => '2027-06-30']);

        resolve(PeriodAdvancer::class)->advance($sub, $old);

        $this->assertSame('2027-06-30', $sub->fresh()->current_period_end->toDateString());
        $this->assertFalse(BillingEvent::where('subject_id', $sub->id)->where('type', BillingEventType::SubscriptionRenewed)->exists());
    }

    public function test_manual_renewal_moves_the_period_and_voids_the_engine_invoice_it_covers(): void
    {
        $sub = $this->billingSubscription(now()->addDays(3)->toDateString());
        $engineInvoice = $this->renewalInvoice($sub);

        resolve(SubscriptionRenewalService::class)->extendDates($sub, 30);

        $sub->refresh();
        $this->assertSame($sub->ends_at->toDateString(), $sub->current_period_end->toDateString());
        $this->assertSame('void', $engineInvoice->fresh()->getRawOriginal('status'));
    }

    public function test_manual_renewal_leaves_subscriptions_without_a_period_alone(): void
    {
        $sub = $this->billingSubscription();
        $sub->update(['current_period_end' => null]);

        resolve(SubscriptionRenewalService::class)->extendDates($sub, 30);

        $this->assertNull($sub->fresh()->current_period_end);
    }
}
