<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Billing\Payments\OutcomeApplier;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use Illuminate\Console\Command;

/** An admin looked at the gateway and saw that a renewal charge without an answer never took place. */
class BillingNotCharged extends Command
{
    protected $signature = 'billing:not-charged {attempt : The attempt id from the alert email}';

    protected $description = 'Mark a renewal charge without an answer as not charged, so the invoice can be paid again';

    public function handle(OutcomeApplier $outcomes): int
    {
        $attempt = PaymentAttempt::whereNotNull('trigger')->where('status', PaymentAttempt::COLLECTING)->find((int) $this->argument('attempt'));
        if (! $attempt instanceof PaymentAttempt) {
            $this->error('No renewal charge with this id is waiting for an answer.');

            return self::FAILURE;
        }
        if (! $this->confirm("Did you check at {$attempt->gateway} that nothing was charged for key {$attempt->idempotency_key}? If it was, the customer will be charged twice.")) {
            return self::FAILURE;
        }
        $outcomes->apply($attempt, new ChargeResult(ChargeOutcome::TechnicalError, $attempt->gateway_reference, reason: 'An admin checked: not charged'));
        activity()->performedOn($attempt)->log('Renewal charge marked as not charged');
        $this->info('Done. The invoice can be paid again.');

        return self::SUCCESS;
    }
}
