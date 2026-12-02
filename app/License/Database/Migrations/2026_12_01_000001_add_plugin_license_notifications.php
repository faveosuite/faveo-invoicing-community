<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Three answers for plugin licenses, editable on Customize Notifications like the rest:
 * a plugin's code typed where the helpdesk's goes, a helpdesk code whose license lacks the
 * plugin, and a plugin license used on another customer's helpdesk. The defaults fill the
 * existing row, so every install has wording without a seeder step.
 */
return new class extends Migration
{
    private const array TEXTS = [
        'notification_plugin_code' => 'This is a plugin license code. Please enter your %PRODUCT_TITLE% license code.',
        'notification_plugin_not_included' => 'Your license does not include the %PRODUCT_TITLE% plugin.',
        'notification_plugin_other_account' => 'This %PRODUCT_TITLE% license belongs to another account, so it can not be used on this helpdesk.',
    ];

    public function up(): void
    {
        Schema::table('license_notifications', function (Blueprint $table): void {
            foreach (self::TEXTS as $column => $text) {
                if (! Schema::hasColumn('license_notifications', $column)) {
                    $table->string($column, 250)->nullable()->default($text);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('license_notifications', function (Blueprint $table): void {
            $table->dropColumn(array_keys(self::TEXTS));
        });
    }
};
