<?php

namespace Tests\Unit\Backend\Services;

use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Model\Order\Order;
use App\Model\Product\Product;
use App\Services\OrderEmails;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\DBTestCase;

class OrderEmailsTest extends DBTestCase
{
    use DatabaseTransactions;

    public function test_goes_to_the_order_customer_with_its_number_and_product(): void
    {
        Setting::where('id', 1)->update(['sending_status' => 1]);
        $user = User::factory()->create();
        $product = Product::factory()->create(['name' => 'Help & Desk']);
        $order = Order::factory()->create(['client' => $user->id, 'product' => $product->id, 'number' => 'ORD'.uniqid()]);
        Bus::fake();

        $this->assertTrue(OrderEmails::send('order_cancelled', $order));

        Bus::assertDispatched(SendEmail::class, function (SendEmail $job) use ($user, $order): bool {
            [$to, $subject, $values] = (fn (): array => [$this->to, $this->subject, $this->replace])->call($job);

            return $to === $user->email && $subject === 'Your order '.$order->number.' was cancelled' && ($values['product'] ?? null) === 'Help &amp; Desk';
        });
    }
}
