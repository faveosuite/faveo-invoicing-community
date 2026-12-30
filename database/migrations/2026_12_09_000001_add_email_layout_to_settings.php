<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shared email layout every template email is sent in:
 * - email_brand_color: the buttons.
 * - email_style: light, dark, plain or custom (the admin's own HTML, see email_custom_layout).
 * - email_custom_layout: the custom style's HTML; {{body}} marks where the message goes.
 * - email_footer_text: the email signature, added to the end of every customer email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table): void {
            $table->string('email_brand_color', 7)->default('#0088cc');
            $table->string('email_style', 10)->default('light');
            $table->longText('email_custom_layout')->nullable();
            $table->text('email_footer_text')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn(['email_brand_color', 'email_style', 'email_custom_layout', 'email_footer_text']));
    }
};
