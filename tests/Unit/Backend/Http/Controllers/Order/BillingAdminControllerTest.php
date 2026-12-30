<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Order;

use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\User;
use Tests\Concerns\BuildsBillingSubscriptions;
use Tests\DBTestCase;

class BillingAdminControllerTest extends DBTestCase
{
    use BuildsBillingSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingSetup();
        $this->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class, \App\Http\Middleware\Install::class]);
    }

    public function test_events_list_subscription_and_invoice_facts_newest_first(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $sub = $this->billingSubscription();
        $invoice = $this->renewalInvoice($sub);
        resolve(Recorder::class)->record(BillingEventType::InvoiceIssued, $invoice, ['total_minor' => 118000, 'currency' => 'INR']);
        $this->travel(1)->minutes();
        resolve(Recorder::class)->record(BillingEventType::PaymentFailed, $invoice, ['reason' => 'Insufficient funds']);
        $this->travel(1)->minutes();
        resolve(Recorder::class)->record(BillingEventType::SubscriptionPastDue, $sub);

        $rows = $this->getJson('/order/'.$sub->order_id.'/billing-events')->assertOk()->json('data');

        $this->assertSame(['subscription.past_due', 'payment.failed', 'invoice.issued'], array_column($rows, 'type'));
        $this->assertSame('Insufficient funds', $rows[1]['reason']);
    }

    public function test_event_amounts_are_right_for_zero_decimal_currencies(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $sub = $this->billingSubscription();
        resolve(Recorder::class)->record(BillingEventType::InvoiceIssued, $this->renewalInvoice($sub), ['total_minor' => 5000, 'currency' => 'JPY']);

        $rows = $this->getJson('/order/'.$sub->order_id.'/billing-events')->assertOk()->json('data');

        $this->assertSame(currencyFormat(5000, 'JPY'), $rows[0]['amount']);
    }

    public function test_dunning_exempt_toggle_is_recorded_with_who_changed_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $sub = $this->billingSubscription();

        $this->postJson('/order/'.$sub->order_id.'/dunning-exempt', ['exempt' => true])->assertOk();

        $event = \App\Billing\Events\BillingEvent::where('subject_id', $sub->id)->where('type', BillingEventType::DunningExemptChanged)->sole();
        $this->assertEquals(['exempt' => true, 'by' => $admin->id], $event->payload);
    }

    public function test_dunning_exempt_toggle(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $sub = $this->billingSubscription();

        $this->postJson('/order/'.$sub->order_id.'/dunning-exempt', ['exempt' => true])->assertOk();

        $this->assertTrue($sub->fresh()->dunning_exempt);
    }

    public function test_clients_cannot_use_admin_billing_endpoints(): void
    {
        $sub = $this->billingSubscription();
        $this->actingAs($sub->user);

        $this->assertNotSame(200, $this->postJson('/order/'.$sub->order_id.'/dunning-exempt', ['exempt' => true])->status());
        $this->assertFalse($sub->fresh()->dunning_exempt);
    }
}
