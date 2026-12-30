<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Model\Product\Subscription;
use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Model\Payment\GatewayEvent;
use App\Model\Payment\PaymentAttempt;
use App\Model\Payment\PaymentRefund;
use App\Services\EmailLayout;
use App\Services\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Morning email to the admin when anything in payments needs attention; silent on a quiet day. */
class PaymentsHealthSummary extends Command
{
    protected $signature = 'payments:health';

    protected $description = 'Email the admin a summary of payments that need attention';

    private const LABELS = [
        'needs_review' => 'Payments waiting for review',
        'refunds_24h' => 'Refunds (last 24 hours)',
        'disputes_24h' => 'Dispute updates (last 24 hours)',
        'recovered_by_reconciler_24h' => 'Payments recovered without a webhook (last 24 hours)',
        'abandoned_24h' => 'Payments abandoned (last 24 hours)',
        'failed_24h' => 'Payments declined (last 24 hours)',
        'inbox_failing' => 'Gateway webhooks failing to process',
        'inbox_unprocessed_over_1h' => 'Gateway webhooks waiting over 1 hour',
        'renewals_waiting_for_customer' => 'Renewals waiting for the customer to approve a payment',
        'renewal_charges_unknown' => 'Renewal charges not yet confirmed',
        'subscriptions_past_due' => 'Subscriptions with a failed renewal payment',
        'subscriptions_suspended' => 'Subscriptions suspended for non-payment',
        'subscriptions_ended_unpaid_24h' => 'Subscriptions ended for non-payment (last 24 hours)',
        'subscriptions_needing_attention' => 'Subscriptions that need attention',
        'billing_events_stuck' => 'Billing notifications stuck over 1 hour',
    ];

    public function handle(): int
    {
        $counts = $this->collect();
        if (array_sum($counts) === 0) {
            return self::SUCCESS;
        }

        $rows = collect($counts)->filter()->mapWithKeys(fn (int $n, string $key): array => [self::LABELS[$key] => $n])->all();
        Notifier::send('payments_health_summary', null, ['summary' => EmailLayout::details($rows)]);

        return self::SUCCESS;
    }

    /** @return array<string, int> */
    public function collect(): array
    {
        $since = now()->subDay();
        // Inbox rows only: old Razorpay claim rows carry no payload.
        $inbox = fn () => GatewayEvent::whereNotNull('payload')->whereNull('processed_at');

        return [
            'needs_review' => PaymentAttempt::where('status', PaymentAttempt::NEEDS_REVIEW)->count(),
            'refunds_24h' => PaymentRefund::where('created_at', '>=', $since)->count(),
            'disputes_24h' => GatewayEvent::where('received_at', '>=', $since)
                ->where(fn ($q) => $q->where('payload->type', 'like', '%dispute%')->orWhere('payload->event', 'like', '%dispute%'))->count(),
            'recovered_by_reconciler_24h' => DB::table('activity_log')->where('description', 'Payment recovered by reconciler')->where('created_at', '>=', $since)->count(),
            'abandoned_24h' => PaymentAttempt::where('status', PaymentAttempt::ABANDONED)->where('updated_at', '>=', $since)->count(),
            'failed_24h' => PaymentAttempt::where('status', PaymentAttempt::FAILED)->where('updated_at', '>=', $since)->count(),
            'inbox_failing' => $inbox()->where('attempts', '>', 0)->count(),
            'inbox_unprocessed_over_1h' => $inbox()->where('received_at', '<', now()->subHour())->count(),
            'renewals_waiting_for_customer' => PaymentAttempt::whereNotNull('trigger')->where('status', PaymentAttempt::COLLECTING)->where('outcome', 'requires_action')->count(),
            'renewal_charges_unknown' => PaymentAttempt::whereNotNull('trigger')->where('status', PaymentAttempt::COLLECTING)->where('outcome', 'unknown')->count(),
            'subscriptions_past_due' => Subscription::where('billing_status', 'past_due')->count(),
            'subscriptions_suspended' => Subscription::where('billing_status', 'suspended')->count(),
            'subscriptions_ended_unpaid_24h' => BillingEvent::where('type', BillingEventType::SubscriptionCancelled)->where('payload->reason', 'non_payment')->where('occurred_at', '>=', $since)->count(),
            'subscriptions_needing_attention' => Subscription::whereNotNull('needs_attention_at')->count(),
            'billing_events_stuck' => BillingEvent::whereNull('dispatched_at')->where('occurred_at', '<', now()->subHour())->count(),
        ];
    }
}
