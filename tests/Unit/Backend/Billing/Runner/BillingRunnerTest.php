<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Runner;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Runner\BillingRunner;
use App\Billing\Subscriptions\BillingStatus;
use App\Model\Order\Invoice;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Services\Payment\ProcessingFee;
use App\Services\Tax\TaxService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

class BillingRunnerTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private FakeRecurringGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->app->instance(TaxService::class, Mockery::mock(TaxService::class, ['legacyCondition' => ['name' => 'GST', 'value' => '18%']]));
        ProcessingFee::store('stripe', 0);
        $this->stripe = FakeRecurringGateway::install('Stripe');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 03:00:00'));
    }

    private function run_(string $at): void
    {
        $this->travelTo(CarbonImmutable::parse($at));
        resolve(BillingRunner::class)->run(CarbonImmutable::today());
    }

    private function events(Subscription|Invoice $subject, BillingEventType $type): int
    {
        return BillingEvent::where('type', $type)->where('subject_id', $subject->id)->where('subject_type', $subject->getMorphClass())->count();
    }

    public function test_reminder_sent_once_per_period(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $sub->forceFill(['created_at' => '2026-12-31'])->save();

        $this->run_('2027-01-22 03:00:00');
        $this->run_('2027-01-23 03:00:00');
        $this->run_('2027-01-24 03:00:00');

        $this->assertSame(0, BillingEvent::where('type', BillingEventType::RenewalUpcoming)->where('subject_id', $sub->id)->whereDate('occurred_at', '2027-01-22')->count());
        $this->assertSame(1, $this->events($sub, BillingEventType::RenewalUpcoming));
    }

    public function test_reminder_skipped_when_created_inside_the_window(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $sub->forceFill(['created_at' => '2027-01-25'])->save();

        $this->run_('2027-01-26 03:00:00');

        $this->assertSame(0, $this->events($sub, BillingEventType::RenewalUpcoming));
    }

    public function test_invoice_created_lead_days_before_due(): void
    {
        $sub = $this->billingSubscription('2027-01-30'); // due 2027-01-31, manual: 1 day ahead

        $this->run_('2027-01-29 03:00:00');
        $this->assertSame(0, Invoice::where('subscription_id', $sub->id)->count());

        $this->run_('2027-01-30 03:00:00');
        $this->assertSame(1, Invoice::where('subscription_id', $sub->id)->count());
    }

    public function test_auto_charge_on_due_date_charges_once_across_two_runs(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($sub);

        $this->run_('2027-01-30 03:00:00');
        $this->assertCount(0, $this->stripe->charges(), 'not before the due date');

        $this->run_('2027-01-31 03:00:00');
        $this->run_('2027-01-31 04:00:00');

        $this->assertCount(1, $this->stripe->charges());
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
    }

    public function test_an_admin_switch_off_pauses_charging_and_sends_a_pay_link_without_touching_the_customers_choice(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($sub);
        \App\Model\Common\StatusSetting::query()->update(['stripe_auto_renewal' => 0]);

        $this->run_('2027-01-31 03:00:00');

        $this->assertCount(0, $this->stripe->charges());
        $invoice = Invoice::where('subscription_id', $sub->id)->firstOrFail();
        $this->assertFalse(BillingEvent::where('type', BillingEventType::InvoiceIssued)->where('subject_id', $invoice->id)->value('payload')['auto']);
        $this->assertSame('auto', $sub->fresh()->collection);

        \App\Model\Common\StatusSetting::query()->update(['stripe_auto_renewal' => 1]); // switched back on: charging resumes by itself
        $this->run_('2027-01-31 04:00:00');
        $this->assertCount(1, $this->stripe->charges());
    }

    public function test_switched_off_after_an_automatic_invoice_went_out_the_customer_is_told_to_pay_once(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($sub);
        $this->run_('2027-01-30 03:00:00'); // issued as automatic, charged tomorrow
        $invoice = Invoice::where('subscription_id', $sub->id)->firstOrFail();
        \App\Model\Common\StatusSetting::query()->update(['stripe_auto_renewal' => 0]);

        $this->run_('2027-01-31 03:00:00');
        $this->run_('2027-01-31 04:00:00');

        $this->assertCount(0, $this->stripe->charges());
        $this->assertSame(1, BillingEvent::where('type', BillingEventType::PaymentActionRequired)->where('subject_id', $invoice->id)
            ->where('payload->reason', 'auto_paused')->count());
    }

    public function test_the_global_switch_off_also_pauses_charging(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($sub);
        \App\Model\Common\Setting::where('id', 1)->update(['autorenewal_status' => 0]);

        $this->run_('2027-01-31 03:00:00');

        $this->assertCount(0, $this->stripe->charges());
        $this->assertTrue($sub->fresh()->autoCollectionPaused());
    }

    public function test_missed_days_catch_up(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($sub);

        $this->run_('2027-02-03 03:00:00');

        $this->assertCount(1, $this->stripe->charges());
        $this->assertSame('2027-02-27', $sub->fresh()->current_period_end->toDateString());
    }

    public function test_declined_charge_is_retried_on_schedule(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($sub);
        $this->stripe->willReturn(new ChargeResult(ChargeOutcome::Declined, 'pi_1', 'insufficient_funds'), new ChargeResult(ChargeOutcome::Succeeded, 'pi_2'));

        $this->run_('2027-01-31 03:00:00');
        $this->assertSame('pending', Invoice::where('subscription_id', $sub->id)->sole()->getRawOriginal('status'));
        $this->run_('2027-01-31 23:00:00');
        $this->assertCount(1, $this->stripe->charges());

        $this->run_('2027-02-01 04:00:00');
        $this->assertCount(2, $this->stripe->charges());
        $this->assertSame(BillingStatus::Active, $sub->fresh()->billing_status);
    }

    public function test_no_usable_method_records_pay_manually_once(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $this->autoCollect($sub, extra: ['off_session_capable' => false]);

        $this->run_('2027-01-31 03:00:00');
        $this->run_('2027-01-31 04:00:00');

        $invoice = Invoice::where('subscription_id', $sub->id)->sole();
        $this->assertCount(0, $this->stripe->charges());
        $this->assertSame(1, BillingEvent::where('type', BillingEventType::PaymentFailed)->where('subject_id', $invoice->id)->count());
    }

    public function test_one_failing_subscription_does_not_stop_others(): void
    {
        $broken = $this->billingSubscription('2027-01-30');
        \App\Model\Payment\PlanPrice::where('plan_id', $broken->plan_id)->delete(); // no price: invoicing throws
        $fine = $this->billingSubscription('2027-01-30');

        $this->run_('2027-01-30 03:00:00');

        $this->assertNotNull($broken->fresh()->needs_attention_at);
        $this->assertSame(1, Invoice::where('subscription_id', $fine->id)->count());
        $this->assertSame(1, $this->events($broken, BillingEventType::NeedsAttention));
    }

    public function test_cancel_scheduled_subscription_gets_no_invoice_and_ends(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $sub->update(['cancel_at' => '2027-01-30']);

        $this->run_('2027-01-30 03:00:00');
        $this->assertSame(0, Invoice::where('subscription_id', $sub->id)->count());

        $this->run_('2027-01-31 03:00:00');
        $this->assertSame(BillingStatus::Cancelled, $sub->fresh()->billing_status);
    }

    public function test_unpaid_manual_renewal_moves_through_dunning(): void
    {
        $sub = $this->billingSubscription('2027-01-30');

        $this->run_('2027-02-02 03:00:00');
        $this->assertSame(BillingStatus::PastDue, $sub->fresh()->billing_status);

        $this->run_('2027-02-09 03:00:00');
        $this->assertSame(BillingStatus::Suspended, $sub->fresh()->billing_status);
    }

    public function test_as_of_refused_in_production(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->assertSame(1, Artisan::call('billing:run', ['--as-of' => '2027-02-01']));
    }
}
