<?php

namespace Tests\Unit\Backend\Services\Payment\AutoRenewal;

use App\Enums\AutoRenewalStatus;
use App\License\Models\License;
use App\Model\Common\StatusSetting;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Dto\RenewalEvent;
use App\Services\Payment\AutoRenewal\AutoRenewalNotifier;
use App\Services\Payment\AutoRenewal\RenewalInvoiceFactory;
use App\Services\Payment\AutoRenewal\RenewalProcessor;
use App\Services\Payment\AutoRenewal\RenewalQuote;
use App\User;
use Illuminate\Support\Facades\Date;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\DBTestCase;
use Tests\Fakes\FakeSubscriptionGateway;

class RenewalProcessorTest extends DBTestCase
{
    private const PERIOD_END = 1_827_792_000; // 2027-12-03 00:00:00 UTC

    /** @var AutoRenewalNotifier&MockInterface */
    private MockInterface $notifier;

    private FakeSubscriptionGateway $gateway;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        StatusSetting::where('id', 1)->update(['auto_renewal_grace_days' => 8]);
        \App\Model\Payment\TaxOption::where('id', 1)->update(['inclusive' => 0, 'rounding' => 0]);
        $this->notifier = Mockery::spy(AutoRenewalNotifier::class);
        $this->app->instance(AutoRenewalNotifier::class, $this->notifier);
        $this->gateway = FakeSubscriptionGateway::install('Stripe');

        $user = User::factory()->create(['country' => 'US']);
        $product = Product::factory()->create(['name' => 'Helpdesk']);
        $plan = Plan::factory()->create(['product' => $product->id, 'days' => 365]);
        $updates = \App\Model\Product\Entitlement::firstOrCreate(['code' => 'updates'], ['label' => 'Updates', 'type' => 'date', 'category' => 'Dates', 'is_active' => true]);
        \DB::table('plan_entitlements')->insertOrIgnore(['plan_id' => $plan->id, 'entitlement_id' => $updates->id, 'value' => json_encode(['ends' => 'subscription'])]); // updates follow the subscription end
        PlanPrice::create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => 100, 'renew_price' => 100]);
        $this->order = Order::create(['client' => $user->id, 'product' => $product->id, 'order_status' => 'executed',
            'number' => mt_rand(10000000, 99999999), 'serial_key' => 'SERIALPROC0005']);
        Subscription::create(['order_id' => $this->order->id, 'product_id' => $product->id, 'plan_id' => $plan->id, 'user_id' => $user->id,
            'ends_at' => '2026-12-03 00:00:00', 'update_ends_at' => '2026-12-03 00:00:00', 'support_ends_at' => '2026-12-03 00:00:00']);
        $first = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'success', 'currency' => 'USD']);
        InvoiceItem::create(['invoice_id' => $first->id, 'product_name' => 'Helpdesk', 'product_id' => $product->id, 'agents' => 5]);
        OrderInvoiceRelation::create(['order_id' => $this->order->id, 'invoice_id' => $first->id]);
        License::create(['product_id' => $product->id, 'user_id' => $user->id, 'license_code' => 'SERIALPROC0005', 'license_order_number' => $this->order->number, 'license_status' => 1]);
    }

    private function row(string $status = 'active', array $extra = []): AutoRenewal
    {
        return AutoRenewal::create($extra + ['order_id' => $this->order->id, 'user_id' => $this->order->client, 'gateway' => 'stripe', 'status' => $status,
            'gateway_subscription_id' => 'sub_1', 'quote' => (new RenewalQuote(100, 18, 18, 3, 3.54, 121.54, 'USD', 12, 'GST', '18%'))->toArray()]);
    }

    private function processor(): RenewalProcessor
    {
        return resolve(RenewalProcessor::class);
    }

    private function renewed(string $chargeKey = 'in_1', int $amount = 12154): RenewalEvent
    {
        return new RenewalEvent(RenewalEvent::RENEWED, 'sub_1', $chargeKey, $amount, 'USD', self::PERIOD_END);
    }

    public function test_renewed_creates_paid_invoice_from_quote_and_sets_dates_to_period_end(): void
    {
        $row = $this->row();

        $this->assertSame('applied', $this->processor()->apply('stripe', $this->renewed(), 'webhook'));

        $invoice = Invoice::where('user_id', $this->order->client)->latest('id')->first();
        $this->assertSame('success', strtolower($invoice->status));
        $this->assertEquals(121.54, $invoice->grand_total);
        $this->assertSame('3%', $invoice->processing_fee);
        $this->assertDatabaseHas('payments', ['gateway_reference' => 'in_1', 'payment_method' => 'stripe']);
        $sub = Subscription::where('order_id', $this->order->id)->first();
        $this->assertSame('2027-12-03', Date::parse($sub->update_ends_at)->format('Y-m-d'));
        $this->assertDatabaseHas('licenses', ['license_code' => 'SERIALPROC0005', 'license_updates_date' => '2027-12-11']);
        $row->refresh();
        $this->assertSame([AutoRenewalStatus::Active, '2027-12-03'], [$row->status, $row->current_period_end->format('Y-m-d')]);
        $this->notifier->shouldHaveReceived('renewed')->once();
        $this->notifier->shouldNotHaveReceived('admin');
    }

    public function test_failed_payment_keeps_the_unpaid_period_end(): void
    {
        $row = $this->row('active', ['current_period_end' => '2026-12-03 00:00:00']);

        $this->assertSame('applied', $this->processor()->apply('stripe',
            new RenewalEvent(RenewalEvent::PAYMENT_FAILED, 'sub_1', periodEnd: self::PERIOD_END), 'webhook', 'evt_pf'));
        $this->assertSame('applied', $this->processor()->apply('stripe',
            new RenewalEvent(RenewalEvent::ACTION_REQUIRED, 'sub_1', periodEnd: self::PERIOD_END), 'webhook', 'evt_ar'));

        $this->assertSame('2026-12-03', $row->fresh()->current_period_end->format('Y-m-d'));
    }

    public function test_older_charge_arriving_late_keeps_the_later_paid_through_dates(): void
    {
        $row = $this->row();
        $this->processor()->apply('stripe', $this->renewed(), 'webhook');

        $older = new RenewalEvent(RenewalEvent::RENEWED, 'sub_1', 'in_0', 12154, 'USD', self::PERIOD_END - 365 * 86400);
        $this->assertSame('applied', $this->processor()->apply('stripe', $older, 'webhook'));

        $this->assertDatabaseHas('payments', ['gateway_reference' => 'in_0']);
        $sub = Subscription::where('order_id', $this->order->id)->first();
        $this->assertSame(['2027-12-03', '2027-12-03'], [Date::parse($sub->ends_at)->format('Y-m-d'), Date::parse($sub->update_ends_at)->format('Y-m-d')]);
        $this->assertSame('2027-12-03', $row->fresh()->current_period_end->format('Y-m-d'));
    }

    public function test_same_charge_twice_is_applied_once(): void
    {
        $this->row();
        $this->processor()->apply('stripe', $this->renewed(), 'webhook');

        $this->assertSame('duplicate', $this->processor()->apply('stripe', $this->renewed(), 'reconciler'));
        $this->assertSame(1, \DB::table('payments')->where('gateway_reference', 'in_1')->count());
    }

    public function test_renewed_before_activated_activates_and_fulfils(): void
    {
        $row = $this->row('setting_up');

        $this->assertSame('applied', $this->processor()->apply('stripe', $this->renewed(), 'webhook'));
        $this->assertSame(AutoRenewalStatus::Active, $row->fresh()->status);
        // The late "activated" webhook then finds the row already active.
        $this->assertSame('same_state', $this->processor()->apply('stripe', new RenewalEvent(RenewalEvent::ACTIVATED, 'sub_1'), 'webhook', 'evt_late'));
    }

    public function test_same_state_event_is_recorded_without_alert(): void
    {
        $row = $this->row();
        $this->assertSame('same_state', $this->processor()->apply('stripe', new RenewalEvent(RenewalEvent::ACTIVATED, 'sub_1'), 'webhook', 'evt_a'));

        $row->update(['status' => AutoRenewalStatus::PastDue]);
        $this->assertSame('same_state', $this->processor()->apply('stripe', new RenewalEvent(RenewalEvent::PAYMENT_FAILED, 'sub_1', reason: 'Payment attempt 3 failed'), 'webhook', 'evt_b'));

        $this->assertSame(2, AutoRenewalEvent::where('auto_renewal_id', $row->id)->count());
        $this->notifier->shouldNotHaveReceived('admin');
        $this->notifier->shouldNotHaveReceived('stateChanged');
    }

    public function test_active_again_before_the_recovery_charge_waits_quietly(): void
    {
        // Stripe can send "subscription active" before "invoice paid" when a failed payment recovers.
        $row = $this->row('past_due');

        $this->assertSame('same_state', $this->processor()->apply('stripe', new RenewalEvent(RenewalEvent::ACTIVATED, 'sub_1'), 'webhook', 'evt_r'));

        $this->assertSame(AutoRenewalStatus::PastDue, $row->fresh()->status); // the charge event makes it active
        $this->notifier->shouldNotHaveReceived('admin');
    }

    public function test_refused_transition_is_recorded_and_alerts_admin(): void
    {
        $row = $this->row('setting_up');

        $this->assertSame('refused', $this->processor()->apply('stripe', new RenewalEvent(RenewalEvent::PAYMENT_FAILED, 'sub_1'), 'webhook', 'evt_c'));

        $this->assertSame(AutoRenewalStatus::SettingUp, $row->fresh()->status);
        $this->assertTrue(AutoRenewalEvent::where('auto_renewal_id', $row->id)->where('type', 'alert')->exists());
        $this->notifier->shouldHaveReceived('admin')->once();
    }

    public function test_renewed_on_cancelled_row_is_fulfilled_and_alerts(): void
    {
        $row = $this->row('cancelled', ['cancel_reason' => 'customer']);

        $this->assertSame('applied', $this->processor()->apply('stripe', $this->renewed(), 'webhook'));

        $this->assertSame(AutoRenewalStatus::Cancelled, $row->fresh()->status);
        $this->assertDatabaseHas('payments', ['gateway_reference' => 'in_1']);
        $this->notifier->shouldHaveReceived('admin')->withArgs(fn ($r, $subject) => $subject === 'A cancelled auto-renewal was charged')->once();
    }

    public function test_amount_different_from_quote_keeps_charged_amount_and_alerts(): void
    {
        $this->row();

        $this->processor()->apply('stripe', $this->renewed('in_2', 13000), 'webhook');

        $this->assertEquals(130.00, Invoice::where('user_id', $this->order->client)->latest('id')->value('grand_total'));
        $this->notifier->shouldHaveReceived('admin')->once();
    }

    public function test_failure_mid_transaction_rolls_back(): void
    {
        $row = $this->row('setting_up');
        $factory = Mockery::mock(RenewalInvoiceFactory::class);
        $factory->shouldReceive('create')->andThrow(new RuntimeException('invoice failed'));
        $this->app->instance(RenewalInvoiceFactory::class, $factory);

        try {
            $this->processor()->apply('stripe', $this->renewed(), 'webhook');
            $this->fail('Expected the failure to propagate so the inbox retries.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, AutoRenewalEvent::where('auto_renewal_id', $row->id)->count());
        $this->assertSame(AutoRenewalStatus::SettingUp, $row->fresh()->status);
    }

    public function test_activation_of_replacement_cancels_the_replaced_row(): void
    {
        $old = $this->row('active', ['gateway_subscription_id' => 'sub_old']);
        $new = $this->row('setting_up', ['gateway_subscription_id' => 'sub_new', 'replaces_id' => $old->id]);

        $this->assertSame('applied', $this->processor()->apply('stripe', new RenewalEvent(RenewalEvent::ACTIVATED, 'sub_new', periodEnd: self::PERIOD_END), 'webhook', 'evt_d'));

        $this->assertSame([AutoRenewalStatus::Cancelled, 'replaced'], [$old->fresh()->status, $old->fresh()->cancel_reason]);
        $this->assertSame(AutoRenewalStatus::Active, $new->fresh()->status);
        $this->assertSame($new->id, AutoRenewal::liveFor($this->order->id)?->id);
        $this->assertSame([['sub_old']], $this->gateway->callsTo('cancelSubscription'));
    }

    public function test_cancelled_sets_reason_and_mirrors(): void
    {
        $row = $this->row();

        $this->processor()->apply('stripe', new RenewalEvent(RenewalEvent::CANCELLED, 'sub_1'), 'webhook', 'evt_e');

        $this->assertSame([AutoRenewalStatus::Cancelled, 'gateway_gave_up'], [$row->fresh()->status, $row->fresh()->cancel_reason]);
        $this->assertNotNull($row->fresh()->cancelled_at);
        $this->assertSame(0, (int) Subscription::where('order_id', $this->order->id)->value('is_subscribed'));
        $this->notifier->shouldHaveReceived('stateChanged')->once();
    }

    public function test_unknown_subscription_returns_no_row(): void
    {
        $this->assertSame('no_row', $this->processor()->apply('stripe', $this->renewed(), 'webhook'));
        $this->notifier->shouldHaveReceived('admin')->once();
    }
}
