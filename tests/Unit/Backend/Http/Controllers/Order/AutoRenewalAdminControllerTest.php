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

        $this->getJson('/order/1/auto-renewal-events')->assertStatus(302); // the admin middleware redirects, as for /orders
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
