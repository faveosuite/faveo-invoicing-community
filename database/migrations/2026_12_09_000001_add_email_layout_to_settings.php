<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shared email layout every template email is sent in:
 * - email_brand_color: buttons, links and the header bar.
 * - email_custom_layout: the admin's own layout HTML ({{body}} marks the message); empty = the built-in one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table): void {
            $table->string('email_brand_color', 7)->default('#0088cc');
            $table->longText('email_custom_layout')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn(['email_brand_color', 'email_custom_layout']));
    }
};
