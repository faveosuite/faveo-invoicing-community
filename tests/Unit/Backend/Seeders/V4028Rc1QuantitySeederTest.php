<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Seeders;

use App\Model\Product\Product;
use Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\DBTestCase;

/** Buying more than 1 is only for services: the seeder turns it off on licensed products. */
class V4028Rc1QuantitySeederTest extends DBTestCase
{
    public function test_licensed_products_stop_offering_a_quantity_services_keep_it(): void
    {
        $licensed = Product::factory()->create();
        $service = Product::factory()->create();
        DB::table('products')->where('id', $licensed->id)->update(['can_modify_quantity' => 1, 'issues_license' => 1]);
        DB::table('products')->where('id', $service->id)->update(['can_modify_quantity' => 1, 'issues_license' => 0]);

        (new DatabaseSeeder)->quantityOnlyForServices();
        (new DatabaseSeeder)->quantityOnlyForServices(); // safe to run again

        $this->assertSame(0, (int) DB::table('products')->where('id', $licensed->id)->value('can_modify_quantity'));
        $this->assertSame(1, (int) DB::table('products')->where('id', $service->id)->value('can_modify_quantity'));
    }
}
