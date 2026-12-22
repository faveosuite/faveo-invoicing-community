<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Seeders;

use Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\DBTestCase;

/** The column choices of the products, plans, coupons, product groups and suspended users lists. */
class V4028Rc1ListColumnsSeederTest extends DBTestCase
{
    public function test_a_saved_column_choice_is_what_the_list_gets_back(): void
    {
        (new DatabaseSeeder)->seedProductListColumns();
        (new DatabaseSeeder)->seedProductListColumns(); // safe to run again
        $this->assertSame(9, DB::table('report_columns')->where('type', 'products')->count());

        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
        $shown = fn () => $this->getJson('/get-columns?entity_type=products')->assertOk()->json('data.selected_columns');
        $this->assertSame(['select', 'name', 'image', 'group', 'kind', 'store', 'action'], $shown());

        $this->postJson('/save-columns', ['entity_type' => 'products', 'selected_columns' => ['select', 'product_sku', 'name', 'action']])->assertOk();
        $this->assertSame(['select', 'product_sku', 'name', 'action'], $shown());
    }
}
