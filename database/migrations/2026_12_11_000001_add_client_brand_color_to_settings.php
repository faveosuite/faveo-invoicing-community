<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * client_brand_color: the client panel's main colour (buttons, links, the home band).
 * Set in Settings > Company; every other client colour is mixed from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table): void {
            $table->string('client_brand_color', 7)->default('#3da6d7');
        });
    }

    public function down(): void
    {
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn('client_brand_color'));
    }
};
