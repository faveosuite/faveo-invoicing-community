<?php

namespace Tests\Unit\Backend\Model\Payment;

use App\Enums\AutoRenewalStatus;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\DBTestCase;

class AutoRenewalTest extends DBTestCase
{
    private function order(): Order
    {
        $user = User::factory()->create();
        $product = Product::factory()->create();
        $order = Order::create(['client' => $user->id, 'product' => $product->id, 'order_status' => 'executed', 'number' => mt_rand(100000, 999999)]);
        Subscription::create(['order_id' => $order->id, 'product_id' => $product->id, 'user_id' => $user->id, 'update_ends_at' => now()->addMonth()]);

        return $order;
    }

    private function row(Order $order, string $status, array $extra = []): AutoRenewal
    {
        return AutoRenewal::create(['order_id' => $order->id, 'user_id' => $order->client, 'gateway' => 'stripe', 'status' => $status] + $extra);
    }

    public function test_second_live_row_for_an_order_is_rejected(): void
    {
        $order = $this->order();
        $this->row($order, 'active');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->row($order, 'past_due');
    }

    public function test_cancelled_rows_and_one_pending_replacement_may_coexist_with_a_live_row(): void
    {
        $order = $this->order();
        $live = $this->row($order, 'active');
        $this->row($order, 'cancelled');
        $this->row($order, 'cancelled');
        $this->row($order, 'setting_up', ['replaces_id' => $live->id]);

        $this->assertSame($live->id, AutoRenewal::liveFor($order->id)?->id);
        $this->assertSame(AutoRenewalStatus::Active, $live->fresh()->status);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->row($order, 'setting_up', ['replaces_id' => $live->id]);
    }

    public function test_mirror_keeps_is_subscribed_in_step(): void
    {
        $order = $this->order();
        $row = $this->row($order, 'active', ['gateway_subscription_id' => 'sub_1']);

        $row->mirrorToSubscription();
        $this->assertSame(1, (int) \DB::table('subscriptions')->where('order_id', $order->id)->value('is_subscribed'));

        $row->update(['status' => AutoRenewalStatus::Cancelled]);
        $row->mirrorToSubscription();
        $this->assertSame(0, (int) \DB::table('subscriptions')->where('order_id', $order->id)->value('is_subscribed'));
    }
}
