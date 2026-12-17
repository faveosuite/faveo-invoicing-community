<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * products.parent was for showing add-ons in the cart. That feature was
 * removed long ago and nothing reads the column now.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('products', 'parent')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('parent');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('products', 'parent')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->integer('parent')->default(0);
            });
        }
    }
};
