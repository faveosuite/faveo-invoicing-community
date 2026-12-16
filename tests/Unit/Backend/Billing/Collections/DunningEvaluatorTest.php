<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Collections;

use App\Billing\Collections\DunningEvaluator;
use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Subscriptions\BillingStatus;
use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Model\Product\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

class DunningEvaluatorTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup(); // grace 8, cancel 14
    }

    /** @return array{Subscription, Invoice} an unpaid renewal due 2027-02-01 */
    private function late(): array
    {
        $sub = $this->billingSubscription('2027-01-31');

        return [$sub, $this->renewalInvoice($sub, due: '2027-02-01')];
    }

    private function evaluate(Subscription $sub, string $today): BillingStatus
    {
        return resolve(DunningEvaluator::class)->evaluate($sub->fresh(), CarbonImmutable::parse($today));
    }

    private function events(Subscription $sub, BillingEventType $type): int
    {
        return BillingEvent::where('type', $type)->where('subject_id', $sub->id)->count();
    }

    /** @return array<string, array{string, BillingStatus}> */
    public static function lateness(): array
    {
        return [
            'due today' => ['2027-02-01', BillingStatus::Active],
            '1 day late' => ['2027-02-02', BillingStatus::PastDue],
            'grace - 1' => ['2027-02-08', BillingStatus::PastDue],
            'grace' => ['2027-02-09', BillingStatus::Suspended],
            'cancel - 1' => ['2027-02-14', BillingStatus::Suspended],
            'cancel' => ['2027-02-15', BillingStatus::Expired],
        ];
    }

    #[DataProvider('lateness')]
    public function test_status_by_days_late(string $today, BillingStatus $expected): void
    {
        [$sub] = $this->late();

        $this->assertSame($expected, $this->evaluate($sub, $today));
        $this->assertSame($expected, $sub->fresh()->billing_status);
    }

    public function test_payment_clears_to_active_and_records_resumed(): void
    {
        [$sub, $invoice] = $this->late();
        $this->evaluate($sub, '2027-02-10');
        $invoice->update(['status' => 'success', 'grand_total' => 0]);

        $this->assertSame(BillingStatus::Active, $this->evaluate($sub, '2027-02-11'));
        $this->assertSame(1, $this->events($sub, BillingEventType::SubscriptionResumed));
    }

    public function test_late_run_jumps_to_most_severe_state(): void
    {
        [$sub] = $this->late();

        $this->assertSame(BillingStatus::Suspended, $this->evaluate($sub, '2027-02-12'));
        $this->assertSame(0, $this->events($sub, BillingEventType::SubscriptionPastDue));
        $this->assertSame(1, $this->events($sub, BillingEventType::SubscriptionSuspended));
    }

    public function test_exempt_never_suspended(): void
    {
        [$sub] = $this->late();
        $sub->update(['dunning_exempt' => true]);

        $this->assertSame(BillingStatus::PastDue, $this->evaluate($sub, '2027-03-30'));
    }

    public function test_expired_voids_invoice_and_stops_retries(): void
    {
        [$sub, $invoice] = $this->late();
        $this->autoCollect($sub);
        $attempt = PaymentAttempt::create(['payable_type' => Invoice::class, 'payable_id' => $invoice->id, 'gateway' => 'stripe', 'amount_minor' => 1,
            'currency' => 'INR', 'status' => PaymentAttempt::FAILED, 'idempotency_key' => (string) Str::uuid(), 'trigger' => 'auto', 'next_retry_at' => now()->addDay()]);

        $this->evaluate($sub, '2027-02-20');

        $this->assertSame('void', $invoice->fresh()->getRawOriginal('status'));
        $this->assertNull($attempt->fresh()->next_retry_at);
        $this->assertSame('manual', $sub->fresh()->collection);
        $cancelled = BillingEvent::where('type', BillingEventType::SubscriptionCancelled)->where('subject_id', $sub->id)->sole();
        $this->assertSame('non_payment', $cancelled->payload['reason']);
    }

    public function test_event_only_on_change(): void
    {
        [$sub] = $this->late();

        $this->evaluate($sub, '2027-02-02');
        $this->evaluate($sub, '2027-02-03');

        $this->assertSame(1, $this->events($sub, BillingEventType::SubscriptionPastDue));
    }

    public function test_cancelled_subscriptions_are_left_alone(): void
    {
        [$sub] = $this->late();
        $sub->update(['billing_status' => 'cancelled']);

        $this->assertSame(BillingStatus::Cancelled, $this->evaluate($sub, '2027-02-20'));
    }

    public function test_past_due_is_in_grace_suspended_is_not(): void
    {
        [$sub] = $this->late();
        $this->evaluate($sub, '2027-02-03');
        $this->assertTrue($sub->fresh()->inAutoRenewalGrace());
        $this->assertFalse(Subscription::whereKey($sub->id)->outsideAutoRenewalGrace()->exists());

        $this->evaluate($sub, '2027-02-10');
        $this->assertFalse($sub->fresh()->inAutoRenewalGrace());
    }
}
