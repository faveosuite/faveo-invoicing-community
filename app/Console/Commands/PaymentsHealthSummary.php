<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Http\Controllers\Common\PhpMailController;
use App\Model\Common\Setting;
use App\Model\Common\Template;
use App\Model\Common\TemplateType;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Model\Payment\GatewayEvent;
use App\Model\Payment\PaymentAttempt;
use App\Model\Payment\PaymentRefund;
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
        'inbox_failing' => 'Gateway webhooks failing to process',
        'inbox_unprocessed_over_1h' => 'Gateway webhooks waiting over 1 hour',
        'auto_renewals_action_required' => 'Auto-renewals waiting for the customer to approve a payment',
        'auto_renewals_past_due' => 'Auto-renewals with a failed payment',
        'auto_renewals_stuck' => 'Auto-renewals past their charge date with no news',
        'auto_renewal_alerts_24h' => 'Auto-renewal problems (last 24 hours)',
        'auto_renewals_out_of_sync_24h' => 'Auto-renewal changes the reconciler had to catch up on (last 24 hours)',
    ];

    public function handle(): int
    {
        $counts = $this->collect();
        $setting = Setting::find(1);
        $template = TemplateType::getSelectedTemplate('payments_health_summary');
        if (array_sum($counts) === 0 || ! emailSendingStatus() || ! $setting instanceof Setting || ! $template instanceof Template) {
            return self::SUCCESS;
        }

        $rows = collect($counts)->filter()->map(fn (int $n, string $key): string => '<tr><td style="padding:6px 12px 6px 0;">'.self::LABELS[$key].'</td><td style="padding:6px 0;"><strong>'.$n.'</strong></td></tr>')->implode('');
        (new PhpMailController)->SendEmail((string) $setting->email, (string) $setting->company_email, $template->data, $template->name, 'payments_health_summary', [
            'summary' => '<table>'.$rows.'</table>',
        ], 'payments_health_summary');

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
            'inbox_failing' => $inbox()->where('attempts', '>', 0)->count(),
            'inbox_unprocessed_over_1h' => $inbox()->where('received_at', '<', now()->subHour())->count(),
            'auto_renewals_action_required' => AutoRenewal::where('status', 'action_required')->count(),
            'auto_renewals_past_due' => AutoRenewal::where('status', 'past_due')->count(),
            'auto_renewals_stuck' => AutoRenewal::live()->where('current_period_end', '<', now()->subDay())->count(),
            'auto_renewal_alerts_24h' => AutoRenewalEvent::where('type', 'alert')->where('created_at', '>=', $since)->count(),
            'auto_renewals_out_of_sync_24h' => AutoRenewalEvent::where('source', 'reconciler')->where('created_at', '>=', $since)->count(),
        ];
    }
}
