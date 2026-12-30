<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Installations keep when they last checked in, so "is it still used?" is read from the installation
 * itself. The admin chooses after how many days without a check-in it shows as inactive, and an
 * installation an admin blocked gets its own answer (editable on Customize Notifications).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installations', function (Blueprint $table): void {
            $table->dateTime('last_check_in')->nullable();
        });
        Schema::table('settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('installation_inactive_days')->default(7);
        });
        Schema::table('license_notifications', function (Blueprint $table): void {
            $table->string('notification_installation_blocked', 250)->nullable()
                ->default('This %PRODUCT_TITLE% installation on %ROOT_URL% has been blocked. Please contact support.');
        });
    }

    public function down(): void
    {
        Schema::table('installations', fn (Blueprint $table) => $table->dropColumn('last_check_in'));
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn('installation_inactive_days'));
        Schema::table('license_notifications', fn (Blueprint $table) => $table->dropColumn('notification_installation_blocked'));
    }
};
