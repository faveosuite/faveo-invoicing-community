<?php

namespace Tests\Unit\Backend\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Plugins\Payment\Dto\SubscriptionSnapshot;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\AutoRenewal\AutoRenewalNotifier;
use App\Services\Payment\AutoRenewal\RenewalReconciler;
use Mockery;
use Tests\Concerns\BuildsAutoRenewalOrders;
use Tests\DBTestCase;
use Tests\Fakes\FakeSubscriptionGateway;

class RenewalReconcilerTest extends DBTestCase
{
    use BuildsAutoRenewalOrders;

    private FakeSubscriptionGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offerAutoRenewal();
        $this->stripe = FakeSubscriptionGateway::install('Stripe');
        $this->app->instance(AutoRenewalNotifier::class, Mockery::spy(AutoRenewalNotifier::class));
        \Illuminate\Support\Facades\Cache::put('auto-renewals:daily:'.now()->toDateString(), true); // the daily sweep has its own tests
    }

    private function overdueRow(?Order $order = null, string $status = 'active'): AutoRenewal
    {
        return $this->autoRenewalRow($order ?? $this->renewableOrder(), $status, extra: [
            'gateway_subscription_id' => 'sub_1', 'current_period_end' => now()->subDay(), 'last_event_at' => now()->subDays(2)]);
    }

    private function invoicesFor(AutoRenewal $row): int
    {
        return \DB::table('order_invoice_relations')->where('order_id', $row->order_id)->count();
    }

    public function test_missed_renewal_is_recovered_once(): void
    {
        $row = $this->overdueRow();
        $before = $this->invoicesFor($row);
        $this->stripe->snapshots['sub_1'] = new SubscriptionSnapshot('sub_1', 'active', now()->addYear()->timestamp,
            latestChargeId: 'in_9', latestChargeAmountMinor: 118000, latestChargeCurrency: 'INR', latestChargePeriodEnd: now()->addYear()->timestamp);

        resolve(RenewalReconciler::class)->run();
        $row->update(['current_period_end' => now()->subDay(), 'last_event_at' => now()->subDays(2)]); // force a second look
        resolve(RenewalReconciler::class)->run();

        $this->assertSame($before + 1, $this->invoicesFor($row));
        $this->assertDatabaseHas('payments', ['gateway_reference' => 'in_9']);
        $this->assertTrue(AutoRenewalEvent::where('auto_renewal_id', $row->id)->where('charge_key', 'in_9')->where('source', 'reconciler')->exists());
    }

    public function test_status_drift_becomes_an_event(): void
    {
        $row = $this->overdueRow();
        $this->stripe->snapshots['sub_1'] = new SubscriptionSnapshot('sub_1', 'past_due', now()->subDay()->timestamp);

        resolve(RenewalReconciler::class)->run();

        $this->assertSame(AutoRenewalStatus::PastDue, $row->fresh()->status);
    }

    public function test_setup_older_than_window_is_cancelled_on_v2(): void
    {
        $row = $this->autoRenewalRow($this->renewableOrder(), 'setting_up', extra: ['gateway_subscription_id' => 'sub_2']);
        AutoRenewal::whereKey($row->id)->update(['created_at' => now()->subDays(8), 'updated_at' => now()->subDays(8)]);
        $this->stripe->snapshots['sub_2'] = new SubscriptionSnapshot('sub_2', 'setting_up', now()->addMonth()->timestamp);

        resolve(RenewalReconciler::class)->run();

        $this->assertSame([AutoRenewalStatus::Cancelled, 'setup_expired'], [$row->fresh()->status, $row->fresh()->cancel_reason]);
        $this->assertSame([['sub_2']], $this->stripe->callsTo('cancelSubscription'));
    }

    public function test_past_grace_is_cancelled_gateway_gave_up(): void
    {
        $row = $this->autoRenewalRow($this->renewableOrder(), 'past_due', extra: ['gateway_subscription_id' => 'sub_3',
            'current_period_end' => now()->subDays(9), 'last_event_at' => now()]);
        $this->stripe->snapshots['sub_3'] = new SubscriptionSnapshot('sub_3', 'past_due', now()->subDays(9)->timestamp);

        resolve(RenewalReconciler::class)->run();

        $this->assertSame([AutoRenewalStatus::Cancelled, 'gateway_gave_up'], [$row->fresh()->status, $row->fresh()->cancel_reason]);
    }

    public function test_gateway_error_leaves_row_untouched(): void
    {
        $row = $this->overdueRow();
        $this->stripe->failNext = new PaymentException('Stripe is down');

        $counts = resolve(RenewalReconciler::class)->run();

        $this->assertSame(AutoRenewalStatus::Active, $row->fresh()->status);
        $this->assertSame(0, AutoRenewalEvent::where('auto_renewal_id', $row->id)->count());
        $this->assertSame(1, $counts['errors']);
    }

    public function test_command_runs_and_is_scheduled_hourly(): void
    {
        $this->artisan('auto-renewals:reconcile')->assertExitCode(0);

        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'auto-renewals:reconcile'));
        $this->assertSame('0 * * * *', $event?->expression);
    }
}
