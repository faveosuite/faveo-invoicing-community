<?php

namespace Tests\Unit\Backend\Model;

use App\Model\Order\Order;
use App\Model\Product\Product;
use Tests\DBTestCase;

class OrderKindTest extends DBTestCase
{
    public function test_kind_reads_the_product_not_the_serial_key(): void
    {
        $licensed = Product::factory()->create(['issues_license' => true]);
        $service = Product::factory()->create(['issues_license' => false]);

        $this->assertSame('self_hosted', Order::create(['product' => $licensed->id, 'number' => (string) mt_rand(10000000, 99999999)])->kind());
        $this->assertSame('service', Order::create(['product' => $service->id, 'number' => (string) mt_rand(10000000, 99999999)])->kind());

        // A relation loaded without the flag must not read as "no license".
        $order = Order::with('productRelation:id,name')->find(Order::create(['product' => $licensed->id, 'number' => (string) mt_rand(10000000, 99999999)])->id);
        $this->assertSame('self_hosted', $order->kind());
    }
}
