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
            'renewals_waiting_for_customer' => 0,
            'renewal_charges_unknown' => 0,
            'subscriptions_past_due' => 0,
            'subscriptions_suspended' => 0,
            'subscriptions_ended_unpaid_24h' => 0,
            'subscriptions_needing_attention' => 0,
            'billing_events_stuck' => 0,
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

    public function test_collect_counts_billing_engine_problems(): void
    {
        $sub = \App\Model\Product\Subscription::factory()->create();
        $invoice = \App\Model\Order\Invoice::factory()->create(['user_id' => $sub->user_id]);
        $attempt = fn (string $outcome) => \App\Model\Payment\PaymentAttempt::create(['payable_type' => \App\Model\Order\Invoice::class, 'payable_id' => $invoice->id,
            'gateway' => 'stripe', 'amount_minor' => 1, 'currency' => 'INR', 'status' => 'collecting', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'trigger' => 'auto', 'outcome' => $outcome]);
        $before = (new \App\Console\Commands\PaymentsHealthSummary)->collect();
        $attempt('requires_action');
        $attempt('unknown');
        $sub->update(['billing_status' => 'suspended', 'needs_attention_at' => now()]);
        \App\Model\Product\Subscription::factory()->create()->update(['billing_status' => 'past_due']);

        $after = (new \App\Console\Commands\PaymentsHealthSummary)->collect();

        foreach (['renewals_waiting_for_customer', 'renewal_charges_unknown', 'subscriptions_past_due', 'subscriptions_suspended', 'subscriptions_needing_attention'] as $key) {
            $this->assertSame(($before[$key] ?? 0) + 1, $after[$key], $key);
        }
    }

    public function test_billing_signals_have_labels_and_send_the_email(): void
    {
        \App\Model\Product\Subscription::factory()->create()->update(['billing_status' => 'suspended']);

        $this->artisan('payments:health')->assertExitCode(0);

        Queue::assertPushed(SendEmail::class, 1);
    }

    public function test_counts_orders_ended_for_non_payment_in_the_last_day(): void
    {
        $sub = \App\Model\Product\Subscription::factory()->create();
        $event = fn (string $reason, $when) => \App\Billing\Events\BillingEvent::create(['type' => \App\Billing\Events\BillingEventType::SubscriptionCancelled,
            'subject_type' => $sub->getMorphClass(), 'subject_id' => $sub->id, 'payload' => ['reason' => $reason], 'occurred_at' => $when, 'dispatched_at' => $when]);
        $before = (new \App\Console\Commands\PaymentsHealthSummary)->collect()['subscriptions_ended_unpaid_24h'] ?? 0;

        $event('non_payment', now()->subHours(2));
        $event('customer', now()->subHours(2));     // turned off by the customer: not a problem
        $event('non_payment', now()->subDays(2));   // older than a day

        $this->assertSame($before + 1, (new \App\Console\Commands\PaymentsHealthSummary)->collect()['subscriptions_ended_unpaid_24h']);
    }
}
