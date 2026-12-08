<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Console;

use App\Console\Commands\PaymentsHealthSummary;
use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Model\Order\Invoice;
use App\Model\Payment\GatewayEvent;
use App\Model\Payment\PaymentAttempt;
use App\Model\Payment\PaymentRefund;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\DBTestCase;

class PaymentsHealthSummaryTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // Start from a clean slate (rolled back after the test).
        PaymentAttempt::query()->delete();
        PaymentRefund::query()->delete();
        GatewayEvent::query()->delete();
        DB::table('activity_log')->where('description', 'Payment recovered by reconciler')->delete();
        Queue::fake();
        Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);
        \App\Model\Notify\NotifyTemplate::for('payments_health_summary')
            || (new \Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder)->paymentsHealthSummaryEmailTemplate();
    }

    private function makeAttempt(string $status): PaymentAttempt
    {
        $invoice = Invoice::factory()->create();

        return PaymentAttempt::create([
            'payable_type' => Invoice::class, 'payable_id' => $invoice->id, 'gateway' => 'stripe',
            'gateway_reference' => 'pi_'.uniqid(), 'amount_minor' => 100, 'currency' => 'USD', 'status' => $status,
        ]);
    }

    public function test_collect_counts_each_signal(): void
    {
        $this->makeAttempt(PaymentAttempt::NEEDS_REVIEW);
        $this->makeAttempt(PaymentAttempt::ABANDONED);
        $this->makeAttempt(PaymentAttempt::FAILED);
        $recovered = $this->makeAttempt(PaymentAttempt::SUCCEEDED);
        activity()->performedOn($recovered)->log('Payment recovered by reconciler');
        PaymentRefund::create(['gateway' => 'stripe', 'gateway_refund_id' => 're_'.uniqid(), 'amount_minor' => 100, 'currency' => 'USD']);
        GatewayEvent::create(['gateway' => 'stripe', 'event_id' => 'evt_'.uniqid(), 'payload' => ['type' => 'charge.dispute.created'], 'received_at' => now(), 'processed_at' => now()]);
        GatewayEvent::create(['gateway' => 'stripe', 'event_id' => 'evt_'.uniqid(), 'payload' => ['type' => 'x'], 'received_at' => now(), 'attempts' => 2]);
        GatewayEvent::create(['gateway' => 'razorpay', 'event_id' => 'evt_'.uniqid(), 'payload' => ['event' => 'x'], 'received_at' => now()->subHours(2)]);
        GatewayEvent::create(['gateway' => 'razorpay', 'event_id' => 'legacy_claim_'.uniqid()]); // old-style claim row: ignored

        $this->assertSame([
            'needs_review' => 1,
            'refunds_24h' => 1,
            'disputes_24h' => 1,
            'recovered_by_reconciler_24h' => 1,
            'abandoned_24h' => 1,
            'failed_24h' => 1,
            'inbox_failing' => 1,
            'inbox_unprocessed_over_1h' => 1,
            'auto_renewals_action_required' => 0,
            'auto_renewals_past_due' => 0,
            'auto_renewals_stuck' => 0,
            'auto_renewal_alerts_24h' => 0,
            'auto_renewals_out_of_sync_24h' => 0,
        ], app(PaymentsHealthSummary::class)->collect());
    }

    public function test_all_zero_sends_nothing(): void
    {
        $this->artisan('payments:health')->assertExitCode(0);

        Queue::assertNotPushed(SendEmail::class);
    }

    public function test_any_signal_sends_one_email(): void
    {
        $this->makeAttempt(PaymentAttempt::NEEDS_REVIEW);

        $this->artisan('payments:health')->assertExitCode(0);

        Queue::assertPushed(SendEmail::class, 1);
    }

    public function test_collect_counts_auto_renewal_rows(): void
    {
        $order = \App\Model\Order\Order::factory()->create();
        $row = fn (string $status, array $extra = []) => \App\Model\Payment\AutoRenewal::create($extra + ['order_id' => \App\Model\Order\Order::factory()->create()->id,
            'user_id' => $order->client, 'gateway' => 'stripe', 'status' => $status, 'gateway_subscription_id' => 'sub_'.uniqid()]);
        $before = (new \App\Console\Commands\PaymentsHealthSummary)->collect();
        $row('action_required');
        $row('past_due');
        $stuck = $row('active', ['current_period_end' => now()->subDays(2)]);
        \App\Model\Payment\AutoRenewalEvent::create(['auto_renewal_id' => $stuck->id, 'gateway' => 'stripe', 'type' => 'alert', 'charge_key' => 'k'.uniqid(), 'source' => 'manager', 'created_at' => now()]);
        \App\Model\Payment\AutoRenewalEvent::create(['auto_renewal_id' => $stuck->id, 'gateway' => 'stripe', 'type' => 'payment_failed', 'charge_key' => 'k'.uniqid(), 'source' => 'reconciler', 'created_at' => now()]);

        $after = (new \App\Console\Commands\PaymentsHealthSummary)->collect();

        foreach (['auto_renewals_action_required', 'auto_renewals_past_due', 'auto_renewals_stuck', 'auto_renewal_alerts_24h', 'auto_renewals_out_of_sync_24h'] as $key) {
            $this->assertSame(($before[$key] ?? 0) + 1, $after[$key], $key);
        }
    }
}
