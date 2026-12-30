<?php

declare(strict_types=1);

namespace App\Billing\Payments;

use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Contracts\RecurringPaymentGateway;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeRequest;
use App\Plugins\Payment\Dto\ChargeResult;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Plugins\Payment\Support\Money;
use App\Services\Payment\PaymentService;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only way billing charges a saved payment method. The attempt is written (with our key)
 * before the gateway is called, and while an attempt may still take money (pending, waiting for
 * the customer, or unknown) no second charge starts for the same invoice: a timeout, a retry
 * racing a customer's "Pay now", or a lost answer can never charge twice.
 */
class Collector
{
    public function __construct(private readonly PaymentService $payments, private readonly OutcomeApplier $outcomes)
    {
    }

    /** @param string $trigger auto|retry|customer|admin */
    public function collect(Invoice $invoice, PaymentMethod $method, string $trigger): PaymentAttempt
    {
        $attempt = DB::transaction(function () use ($invoice, $method, $trigger): PaymentAttempt {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $inFlight = PaymentAttempt::where('payable_type', Invoice::class)->where('payable_id', $invoice->id)->whereNotNull('trigger')
                ->where('status', PaymentAttempt::COLLECTING)->latest('id')->get()->first(fn (PaymentAttempt $a): bool => $a->blocksNewCharge());
            if ($inFlight instanceof PaymentAttempt) {
                return $inFlight;
            }
            $outstanding = $invoice->outstanding();
            if (in_array(strtolower((string) $invoice->getRawOriginal('status')), ['success', 'void'], true) || $outstanding <= 0) {
                throw new NothingToCollect("Invoice {$invoice->number} has nothing to collect.");
            }

            return PaymentAttempt::create([
                'payable_type' => Invoice::class,
                'payable_id' => $invoice->id,
                'user_id' => $invoice->user_id,
                'gateway' => $method->gateway,
                'gateway_reference' => null,
                'amount_minor' => Money::toMinor($outstanding, (string) $invoice->currency),
                'currency' => strtoupper((string) $invoice->currency),
                'status' => PaymentAttempt::COLLECTING,
                'idempotency_key' => (string) Str::uuid(),
                'payment_method_id' => $method->id,
                'trigger' => $trigger,
                'attempt_no' => PaymentAttempt::where('payable_type', Invoice::class)->where('payable_id', $invoice->id)->whereNotNull('trigger')->count() + 1,
            ]);
        });

        if (! $attempt->wasRecentlyCreated) {
            return $attempt;
        }

        try {
            $gateway = $this->gateway($method->gateway);
        } catch (Throwable $e) {
            // Nothing was sent: retried on schedule, and an admin is told the gateway needs fixing.
            $this->outcomes->apply($attempt, new ChargeResult(ChargeOutcome::TechnicalError, null, 'gateway_unavailable', reason: $e->getMessage()));
            resolve(\App\Billing\Events\Recorder::class)->record(\App\Billing\Events\BillingEventType::NeedsAttention, $invoice,
                ['reason' => mb_substr('Gateway '.$method->gateway.' unavailable: '.$e->getMessage(), 0, 255)]);

            return $attempt->fresh() ?? $attempt;
        }

        try {
            $result = $gateway->charge(new ChargeRequest(
                idempotencyKey: (string) $attempt->idempotency_key,
                customerRef: $method->gateway_customer_ref,
                methodRef: $method->gateway_method_ref,
                amountMinor: $attempt->amount_minor,
                currency: $attempt->currency,
                description: 'Invoice '.$invoice->number,
                metadata: array_filter([
                    'attempt_key' => (string) $attempt->idempotency_key,
                    'invoice' => (string) $invoice->number,
                    'mandate_max_minor' => $method->mandate_max_minor,
                    'email' => $method->user?->email,
                    'contact' => $method->user !== null ? trim($method->user->mobile_code.$method->user->mobile) : null,
                ], static fn (mixed $v): bool => $v !== null && $v !== ''),
                mandateRef: $method->mandate_ref,
            ));
        } catch (Throwable $e) {
            // The request may have reached the gateway: never retried blindly, only looked up.
            $result = new ChargeResult(ChargeOutcome::Unknown, null, reason: $e->getMessage());
        }

        $this->outcomes->apply($attempt, $result);

        return $attempt->fresh() ?? $attempt;
    }

    /** The customer pays an open invoice now with their default saved method. */
    public function payNow(Invoice $invoice): PaymentAttempt
    {
        $method = PaymentMethod::where('user_id', $invoice->user_id)->where('status', PaymentMethod::ACTIVE)->where('is_default', true)->first();
        if (! $method instanceof PaymentMethod) {
            throw new NothingToCollect('No saved payment method.');
        }

        return $this->collect($invoice, $method, 'customer');
    }

    private function gateway(string $name): RecurringPaymentGateway
    {
        $gateway = $this->payments->manager()->gateway($name);
        if (! $gateway instanceof RecurringPaymentGateway) {
            throw new PaymentException("{$name} cannot charge saved payment methods.");
        }

        return $gateway;
    }
}
