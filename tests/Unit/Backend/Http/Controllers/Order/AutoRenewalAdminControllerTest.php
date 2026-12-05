<?php

namespace Tests\Unit\Backend\Http\Controllers\Order;

use App\Model\Payment\AutoRenewal;
use App\Model\Payment\AutoRenewalEvent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\BuildsAutoRenewalOrders;
use Tests\DBTestCase;

class AutoRenewalAdminControllerTest extends DBTestCase
{
    use BuildsAutoRenewalOrders;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\Install::class);
    }

    public function test_a_non_admin_is_refused(): void
    {
        $this->getLoggedInUser('user');

        $this->getJson('/auto-renewals')->assertStatus(302); // the admin middleware redirects, as for /orders
    }

    public function test_list_filters_by_state_with_the_row_fields(): void
    {
        $this->getLoggedInUser('admin');
        $this->offerAutoRenewal();
        AutoRenewal::query()->update(['status' => null]); // only this test's rows count
        $failing = $this->renewableOrder();
        $row = $this->autoRenewalRow($failing, 'past_due', extra: ['payment_method_label' => 'Visa •••• 4242', 'last_event_at' => now()]);
        AutoRenewalEvent::create(['auto_renewal_id' => $row->id, 'gateway' => 'stripe', 'type' => 'payment_failed', 'charge_key' => 'k'.uniqid(),
            'reason' => 'Card declined', 'source' => 'webhook', 'created_at' => now()]);
        $this->autoRenewalRow($this->renewableOrder(), 'active');

        $data = $this->getJson('/auto-renewals?state=past_due')->assertOk()->json('data');

        $this->assertCount(1, $data['data']);
        $item = $data['data'][0];
        $this->assertSame($failing->id, $item['order_id']);
        $this->assertSame((string) $failing->number, (string) $item['order_number']);
        $this->assertSame('stripe', $item['gateway']);
        $this->assertSame('past_due', $item['state']);
        $this->assertSame('Payment failed, gateway retrying', $item['state_label']);
        $this->assertSame('Visa •••• 4242', $item['payment_method_label']);
        $this->assertSame('Card declined', $item['last_failure']);
        $this->assertSame(currencyFormat(1180, 'INR'), $item['amount']);
        $this->assertArrayHasKey('email', $item['customer']);
        $this->assertNotNull($item['next_charge_at']);
    }

    public function test_an_unknown_state_is_rejected(): void
    {
        $this->getLoggedInUser('admin');

        $this->getJson('/auto-renewals?state=bogus')->assertStatus(412); // the app's validation status
    }

    public function test_order_events_come_newest_first_with_plain_labels(): void
    {
        $this->getLoggedInUser('admin');
        $order = $this->renewableOrder();
        $row = $this->autoRenewalRow($order);
        foreach ([['activated', 3], ['renewed', 2], ['payment_failed', 1]] as [$type, $daysAgo]) {
            AutoRenewalEvent::create(['auto_renewal_id' => $row->id, 'gateway' => 'stripe', 'type' => $type, 'charge_key' => $type.uniqid(),
                'amount_minor' => $type === 'renewed' ? 118000 : null, 'currency' => 'INR', 'source' => 'webhook', 'created_at' => now()->subDays($daysAgo)]);
        }

        $events = $this->getJson("/order/{$order->id}/auto-renewal-events")->assertOk()->json('data');

        $this->assertSame(['Payment failed', 'Renewed', 'Turned on'], array_column($events, 'event'));
        $this->assertSame(currencyFormat(1180, 'INR'), $events[1]['amount']);
        $this->assertSame('webhook', $events[0]['source']);
    }

    public function test_order_details_include_the_auto_renewal_summary(): void
    {
        $this->getLoggedInUser('admin');
        $order = $this->renewableOrder();
        $order->update(['serial_key' => 'TESTKEY'.mt_rand(100000000, 999999999)]);
        $this->autoRenewalRow($order, 'past_due', extra: ['status_reason' => 'Card declined']);

        $summary = $this->getJson("/order/{$order->id}")->assertOk()->json('data.auto_renewal');

        $this->assertSame('past_due', $summary['state']);
        $this->assertSame('Card declined', $summary['status_reason']);
    }
}
