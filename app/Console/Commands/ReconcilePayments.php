<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Model\Order\Payment;
use App\Model\Payment\OpenPaymentOrder;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\PaymentEvent;
use App\Services\Payment\PaymentProcessor;
use App\Services\Payment\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Asks the gateway about payments still "started" after 30 minutes: the webhook may never have arrived. */
class ReconcilePayments extends Command
{
    protected $signature = 'payments:reconcile';

    protected $description = 'Re-check unfinished payment attempts with the gateway';

    private const FAILED_STATUSES = ['canceled', 'cancelled', 'failed'];

    public function handle(PaymentService $payments, PaymentProcessor $processor): int
    {
        $attempts = PaymentAttempt::where('status', PaymentAttempt::STARTED)
            ->where('created_at', '<', now()->subMinutes(30))
            ->oldest('id')->limit(200)->get();

        foreach ($attempts as $attempt) {
            try {
                $result = $payments->fetchPayment(ucfirst($attempt->gateway), (string) $attempt->gateway_reference);
                if ($attempt->payable === null && ! $result->paid) {
                    $attempt->update(['status' => PaymentAttempt::ABANDONED, 'status_reason' => 'payable_missing']);

                    continue;
                }

                if ($result->paid && $this->alreadySettled($attempt, $result->reference)) {
                    $attempt->update(['status' => PaymentAttempt::SUCCEEDED, 'gateway_charge_id' => $result->reference]);
                } elseif ($result->paid) {
                    $raw = $result->raw;
                    $processor->handle($attempt->gateway, new PaymentEvent(
                        PaymentEvent::SUCCEEDED,
                        (string) $attempt->gateway_reference,
                        $result->reference,
                        (int) ($raw['amount_received'] ?? $raw['amount_paid'] ?? $raw['amount_total'] ?? $attempt->amount_minor),
                        strtoupper((string) ($raw['currency'] ?? $attempt->currency)),
                        (array) ($raw['metadata'] ?? $raw['notes'] ?? []),
                        null,
                    ), 'reconciler');
                    if ($attempt->fresh()?->status === PaymentAttempt::SUCCEEDED) {
                        activity()->performedOn($attempt)->log('Payment recovered by reconciler');
                    }
                } elseif (in_array(strtolower($result->status), self::FAILED_STATUSES, true)) {
                    $attempt->update(['status' => PaymentAttempt::FAILED, 'status_reason' => $result->status]);
                } elseif (($attempt->created_at ?? now())->lt(now()->subDay())) {
                    $attempt->update(['status' => PaymentAttempt::ABANDONED]);
                }
            } catch (Throwable $e) {
                Log::warning('Payment reconcile failed', ['attempt' => $attempt->id, 'error' => $e->getMessage()]);
            }
        }

        return self::SUCCESS;
    }

    /** The charge was applied already (webhook or browser got there); only the attempt row was left open. */
    private function alreadySettled(PaymentAttempt $attempt, ?string $chargeId): bool
    {
        $payable = $attempt->payable;

        return $payable instanceof OpenPaymentOrder
            ? $payable->isPaid()
            : $chargeId !== null && Payment::where('gateway_reference', $chargeId)->exists();
    }
}
