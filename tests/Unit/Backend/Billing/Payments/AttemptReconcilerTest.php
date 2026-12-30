<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Payments;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Payments\AttemptReconciler;
use App\Billing\Payments\Collector;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\ChargeOutcome;
use App\Plugins\Payment\Dto\ChargeResult;
use RuntimeException;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;
use Tests\Fakes\FakeRecurringGateway;

class AttemptReconcilerTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    private FakeRecurringGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->stripe = FakeRecurringGateway::install('Stripe');
    }

    private function unknownAttempt(): PaymentAttempt
    {
        $sub = $this->billingSubscription(now()->subDay()->toDateString());
        $method = $this->autoCollect($sub);
        $this->stripe->throwOnNextCharge(new RuntimeException('read timeout'));

        return resolve(Collector::class)->collect($this->renewalInvoice($sub, 1180, now()->toDateString()), $method, 'auto');
    }

    public function test_reconciler_resolves_unknown_to_succeeded_once(): void
    {
        $attempt = $this->unknownAttempt();
        $this->stripe->fetchResults[(string) $attempt->idempotency_key] = new ChargeResult(ChargeOutcome::Succeeded, 'pi_found');
        $this->travel(6)->minutes();

        resolve(AttemptReconciler::class)->run();
        resolve(AttemptReconciler::class)->run();

        $this->assertSame('succeeded', $attempt->fresh()->outcome);
        $this->assertSame('success', $attempt->payable->fresh()->getRawOriginal('status'));
        $this->assertCount(1, $this->stripe->charges());
    }

    public function test_not_rechecked_before_its_interval(): void
    {
        $attempt = $this->unknownAttempt();
        $this->stripe->fetchResults[(string) $attempt->idempotency_key] = new ChargeResult(ChargeOutcome::Succeeded, 'pi_found');
        $this->travel(2)->minutes();

        resolve(AttemptReconciler::class)->run();

        $this->assertSame('unknown', $attempt->fresh()->outcome);
    }

    public function test_unknown_unresolved_after_7_days_alerts_once(): void
    {
        $attempt = $this->unknownAttempt();
        $this->travel(8)->days();

        resolve(AttemptReconciler::class)->run();
        $this->travel(2)->days();
        resolve(AttemptReconciler::class)->run();

        $this->assertSame(1, BillingEvent::where('type', BillingEventType::PaymentUnknownUnresolved)->where('subject_id', $attempt->payable_id)->count());
    }

    public function test_expired_action_unblocks_collect(): void
    {
        $sub = $this->billingSubscription(now()->subDay()->toDateString());
        $method = $this->autoCollect($sub);
        $invoice = $this->renewalInvoice($sub, 1180, now()->toDateString());
        $this->stripe->willReturn(new ChargeResult(ChargeOutcome::RequiresAction, 'pi_3ds'));
        $attempt = resolve(Collector::class)->collect($invoice, $method, 'auto');
        $this->travel(4)->hours();

        resolve(AttemptReconciler::class)->run();
        $next = resolve(Collector::class)->collect($invoice, $method, 'retry');

        $this->assertSame('expired', $attempt->fresh()->outcome);
        $this->assertNotSame($attempt->id, $next->id);
        $this->assertCount(2, $this->stripe->charges());
    }
}
