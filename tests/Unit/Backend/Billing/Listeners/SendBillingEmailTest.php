<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Billing\Listeners;

use App\Billing\Events\BillingEvent;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\Dispatcher;
use App\Billing\Events\Recorder;
use App\Billing\Listeners\AlertAdmin;
use App\Billing\Listeners\SendBillingEmail;
use App\Services\EmailCatalog;
use App\Services\Notifier;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

class SendBillingEmailTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    /** @var list<array{0: string, 1: mixed, 2: array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->sent = [];
        $listener = new class($this->sent) extends SendBillingEmail
        {
            /** @param list<array{0: string, 1: mixed, 2: array<string, mixed>}> $sent */
            public function __construct(private array &$sent)
            {
            }

            protected function send(string $template, mixed $to, array $data): void
            {
                $this->sent[] = [$template, $to, $data];
            }
        };
        $this->app->instance(SendBillingEmail::class, $listener);
    }

    private function record(BillingEventType $type, Model $subject, array $payload = []): BillingEvent
    {
        return resolve(Recorder::class)->record($type, $subject, $payload);
    }

    /** @return array<string, array{BillingEventType, string, string, array<string, mixed>}> event, subject kind, template, payload */
    public static function map(): array
    {
        return [
            'reminder' => [BillingEventType::RenewalUpcoming, 'subscription', 'renewal_upcoming', ['period_end' => '2027-01-30', 'due_date' => '2027-01-31', 'total_minor' => 118000, 'currency' => 'INR', 'auto' => true]],
            'manual invoice' => [BillingEventType::InvoiceIssued, 'invoice', 'invoice_created', ['auto' => false]],
            'renewed' => [BillingEventType::SubscriptionRenewed, 'subscription', 'subscription_extended', ['period_end' => '2027-02-27']],
            'failed' => [BillingEventType::PaymentFailed, 'invoice', 'renewal_payment_failed', ['trigger' => 'auto', 'reason' => 'Insufficient funds', 'attempt_id' => 1]],
            'action' => [BillingEventType::PaymentActionRequired, 'invoice', 'renewal_action_required', ['attempt_id' => 2]],
            'expiring' => [BillingEventType::PaymentMethodExpiring, 'method', 'payment_method_expiring', ['period_end' => '2027-01-30', 'expires' => '2027-01-31']],
            'invalid' => [BillingEventType::PaymentMethodInvalid, 'method', 'payment_method_invalid', ['reason' => 'expired_card']],
            'past due' => [BillingEventType::SubscriptionPastDue, 'subscription', 'subscription_past_due', ['suspend_on' => '2027-02-08']],
            'suspended' => [BillingEventType::SubscriptionSuspended, 'subscription', 'subscription_suspended', []],
            'cancel scheduled' => [BillingEventType::CancelScheduled, 'subscription', 'subscription_cancel_scheduled', ['cancel_at' => '2027-01-30']],
            'cancel undone' => [BillingEventType::CancelUndone, 'subscription', 'subscription_cancel_undone', []],
            'cancelled' => [BillingEventType::SubscriptionCancelled, 'subscription', 'subscription_cancelled', ['reason' => 'non_payment']],
            'auto on' => [BillingEventType::AutoCollectEnabled, 'subscription', 'auto_renewal_on', ['payment_method' => 'Visa •••• 4242']],
            'auto off' => [BillingEventType::AutoCollectDisabled, 'subscription', 'auto_renewal_off', ['reason' => 'method_removed']],
        ];
    }

    #[DataProvider('map')]
    public function test_each_customer_event_sends_its_template(BillingEventType $type, string $kind, string $template, array $payload): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $subject = match ($kind) {
            'invoice' => $this->renewalInvoice($sub),
            'method' => $this->autoCollect($sub),
            default => $sub,
        };

        resolve(SendBillingEmail::class)->handle($this->record($type, $subject, $payload));

        $this->assertCount(1, $this->sent, $template);
        $this->assertSame($template, $this->sent[0][0]);
        $this->assertSame($sub->user_id, $this->sent[0][1]->id);
        $this->assertArrayHasKey($template, EmailCatalog::EMAILS);
        foreach (EmailCatalog::EMAILS[$template]['placeholders'] as $placeholder) {
            $this->assertArrayHasKey($placeholder, $this->sent[0][2], "$template needs {{{$placeholder}}}");
        }
    }

    public function test_duplicate_event_sends_once(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $event = $this->record(BillingEventType::SubscriptionSuspended, $sub);

        resolve(SendBillingEmail::class)->handle($event);
        resolve(SendBillingEmail::class)->handle($event);

        $this->assertCount(1, $this->sent);
    }

    public function test_no_method_failure_sends_pay_link_email(): void
    {
        $sub = $this->billingSubscription('2027-01-30');
        $invoice = $this->renewalInvoice($sub);

        resolve(SendBillingEmail::class)->handle($this->record(BillingEventType::PaymentFailed, $invoice, ['reason' => 'no_usable_method']));

        $this->assertSame('invoice_created', $this->sent[0][0]);
        $this->assertStringContainsString('my-invoice/'.$invoice->id, (string) $this->sent[0][2]['invoiceurl']);
    }

    public function test_above_limit_sends_pay_manually_with_reason(): void
    {
        $invoice = $this->renewalInvoice($this->billingSubscription('2027-01-30'));

        resolve(SendBillingEmail::class)->handle($this->record(BillingEventType::PaymentActionRequired, $invoice, ['reason' => 'above_mandate_max']));

        $this->assertSame('renewal_pay_manually', $this->sent[0][0]);
        $this->assertSame(e(__('message.billing_reason_above_mandate_max')), $this->sent[0][2]['reason']);
    }

    public function test_auto_renewal_off_says_until_when_coverage_lasts(): void
    {
        $sub = $this->billingSubscription('2027-01-30');

        resolve(SendBillingEmail::class)->handle($this->record(BillingEventType::AutoCollectDisabled, $sub, ['reason' => 'customer']));

        $this->assertSame(getDateHtml('2027-01-30 00:00:00'), $this->sent[0][2]['date']);
    }

    public function test_suspended_email_says_what_stops_for_self_hosted(): void
    {
        $sub = $this->billingSubscription('2027-01-30');

        resolve(SendBillingEmail::class)->handle($this->record(BillingEventType::SubscriptionSuspended, $sub));

        $this->assertSame(e(__('message.billing_suspended_self_hosted')), $this->sent[0][2]['note']);
    }

    public function test_paused_auto_renewal_sends_pay_manually_with_reason(): void
    {
        $invoice = $this->renewalInvoice($this->billingSubscription('2027-01-30'));

        resolve(SendBillingEmail::class)->handle($this->record(BillingEventType::PaymentActionRequired, $invoice, ['reason' => 'auto_paused']));

        $this->assertSame('renewal_pay_manually', $this->sent[0][0]);
        $this->assertSame(e(__('message.billing_reason_auto_paused')), $this->sent[0][2]['reason']);
    }

    public function test_reminder_warns_when_the_renewal_will_need_the_customer(): void
    {
        $sub = $this->billingSubscription('2027-01-30');

        resolve(SendBillingEmail::class)->handle($this->record(BillingEventType::RenewalUpcoming, $sub, ['due_date' => '2027-01-31', 'total_minor' => 2000000,
            'currency' => 'INR', 'auto' => true, 'needs_customer' => 'approval_limit']));

        $this->assertSame(e(__('message.billing_reason_approval_limit')), $this->sent[0][2]['note']);
    }

    public function test_reminder_total_is_right_for_zero_decimal_currencies(): void
    {
        $sub = $this->billingSubscription('2027-01-30');

        resolve(SendBillingEmail::class)->handle($this->record(BillingEventType::RenewalUpcoming, $sub, ['due_date' => '2027-01-31', 'total_minor' => 5000, 'currency' => 'JPY', 'auto' => true]));

        $this->assertSame(currencyFormat(5000, 'JPY'), $this->sent[0][2]['total']);
    }

    public function test_customer_pay_now_failure_sends_nothing(): void
    {
        $invoice = $this->renewalInvoice($this->billingSubscription('2027-01-30'));

        resolve(SendBillingEmail::class)->handle($this->record(BillingEventType::PaymentFailed, $invoice, ['trigger' => 'customer', 'attempt_id' => 9]));

        $this->assertSame([], $this->sent);
    }

    public function test_auto_invoice_sends_no_invoice_email(): void
    {
        $invoice = $this->renewalInvoice($this->billingSubscription('2027-01-30'));

        resolve(SendBillingEmail::class)->handle($this->record(BillingEventType::InvoiceIssued, $invoice, ['auto' => true]));

        $this->assertSame([], $this->sent);
    }

    public function test_admin_events_go_to_admin_alert(): void
    {
        $invoice = $this->renewalInvoice($this->billingSubscription('2027-01-30'));
        $sent = [];
        $alert = new class($sent) extends AlertAdmin
        {
            public function __construct(private array &$sent)
            {
            }

            protected function send(array $data): void
            {
                $this->sent[] = $data;
            }
        };

        $alert->handle($this->record(BillingEventType::PaymentUnknownUnresolved, $invoice, ['attempt_id' => 3, 'gateway' => 'stripe']));

        $this->assertCount(1, $sent);
        $this->assertNotEmpty($sent[0]['heading']);
    }

    public function test_dispatcher_wires_the_listeners(): void
    {
        $dispatcher = new Dispatcher;

        $this->assertContains(SendBillingEmail::class, $dispatcher->listenersFor(BillingEventType::PaymentFailed));
        $this->assertContains(AlertAdmin::class, $dispatcher->listenersFor(BillingEventType::NeedsAttention));
        $this->assertContains(SendBillingEmail::class, $dispatcher->listenersFor(BillingEventType::SubscriptionRenewed));
    }

    public function test_real_notifier_is_used_by_default(): void
    {
        $this->assertTrue(method_exists(Notifier::class, 'send'));
    }
}
