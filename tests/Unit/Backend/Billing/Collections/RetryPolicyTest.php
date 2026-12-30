<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Collections;

use App\Billing\Collections\RetryPolicy;
use App\Billing\Payments\PaymentMethodService;
use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

class RetryPolicyTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->travelTo(CarbonImmutable::parse('2027-02-01 10:00:00'));
    }

    private function invoice(string $due = '2027-02-01'): Invoice
    {
        return $this->renewalInvoice($this->billingSubscription('2027-01-31'), due: $due);
    }

    private function makeAttempt(Invoice $invoice, string $trigger = 'auto', ?string $outcome = null): PaymentAttempt
    {
        return PaymentAttempt::create(['payable_type' => Invoice::class, 'payable_id' => $invoice->id, 'user_id' => $invoice->user_id, 'gateway' => 'stripe',
            'amount_minor' => 118000, 'currency' => 'INR', 'status' => PaymentAttempt::FAILED, 'idempotency_key' => (string) Str::uuid(),
            'trigger' => $trigger, 'outcome' => $outcome]);
    }

    private function next(PaymentAttempt $attempt, ChargeResult $result, Invoice $invoice): ?string
    {
        return resolve(RetryPolicy::class)->next($attempt, $result, $invoice)?->toDateTimeString();
    }

    private function soft(): ChargeResult
    {
        return new ChargeResult(ChargeOutcome::Declined, 'pi_1', 'insufficient_funds');
    }

    public function test_soft_decline_uses_day_list_from_due_date(): void
    {
        $invoice = $this->invoice();

        $this->assertSame('2027-02-02 10:00:00', $this->next($this->makeAttempt($invoice), $this->soft(), $invoice));

        $this->travelTo(CarbonImmutable::parse('2027-02-02 10:00:00'));
        $this->assertSame('2027-02-04 10:00:00', $this->next($this->makeAttempt($invoice, 'retry'), $this->soft(), $invoice));

        $this->travelTo(CarbonImmutable::parse('2027-02-06 10:00:00'));
        $this->assertNull($this->next($this->makeAttempt($invoice, 'retry'), $this->soft(), $invoice));
    }

    public function test_hard_decline_no_retry(): void
    {
        $invoice = $this->invoice();

        $this->assertNull($this->next($this->makeAttempt($invoice), new ChargeResult(ChargeOutcome::Declined, 'pi_1', 'expired_card', hardDecline: true), $invoice));
    }

    public function test_action_pending_and_unknown_never_retry(): void
    {
        $invoice = $this->invoice();
        foreach ([ChargeOutcome::RequiresAction, ChargeOutcome::Pending, ChargeOutcome::Unknown] as $outcome) {
            $this->assertNull($this->next($this->makeAttempt($invoice), new ChargeResult($outcome, 'pi_1'), $invoice), $outcome->value);
        }
    }

    public function test_customer_attempt_starts_no_chain(): void
    {
        $invoice = $this->invoice();

        $this->assertNull($this->next($this->makeAttempt($invoice, 'customer'), $this->soft(), $invoice));
    }

    public function test_customer_attempt_keeps_an_existing_chain(): void
    {
        $invoice = $this->invoice();
        $this->makeAttempt($invoice, 'auto', 'declined');

        $this->assertSame('2027-02-02 10:00:00', $this->next($this->makeAttempt($invoice, 'customer'), $this->soft(), $invoice));
    }

    public function test_technical_backoff_doubles(): void
    {
        $invoice = $this->invoice();
        $tech = new ChargeResult(ChargeOutcome::TechnicalError, null);

        $this->assertSame('2027-02-01 10:05:00', $this->next($this->makeAttempt($invoice, 'auto', 'technical_error'), $tech, $invoice));
        $this->assertSame('2027-02-01 10:10:00', $this->next($this->makeAttempt($invoice, 'retry', 'technical_error'), $tech, $invoice));
    }

    public function test_stops_at_max_attempts(): void
    {
        $invoice = $this->invoice();
        for ($i = 0; $i < 7; $i++) {
            $this->makeAttempt($invoice, 'retry', 'declined');
        }

        $this->assertNull($this->next($this->makeAttempt($invoice, 'retry'), $this->soft(), $invoice));
    }

    public function test_no_retry_after_suspend_day(): void
    {
        $invoice = $this->invoice('2027-01-20'); // suspend at Jan 28 (grace 8)

        $this->assertNull($this->next($this->makeAttempt($invoice), $this->soft(), $invoice));
    }

    public function test_new_card_triggers_immediate_retry(): void
    {
        FakeRecurringGateway::install('Stripe');
        $sub = $this->billingSubscription('2027-01-31');
        $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub);
        $attempt = $this->makeAttempt($invoice, 'auto', 'declined');
        $attempt->update(['next_retry_at' => now()->addDays(3)]);

resolve(PaymentMethodService::class)->start($sub->user, 'Stripe', new \App\Plugins\Payment\Dto\SetupOptions('INR', null, null, 'x'));
        resolve(PaymentMethodService::class)->complete($sub->user, 'Stripe', 'seti_new');

        $this->assertSame(now()->toDateTimeString(), $attempt->fresh()->next_retry_at->toDateTimeString());
    }
}
