<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a period is (recurring / one_time / trial) and how often it renews, stored instead of read
 * from its name or guessed from its days. Existing periods are classified by the v4.0.2.8 seeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('periods', function (Blueprint $table): void {
            $table->string('kind', 16)->default('recurring');
            $table->unsignedSmallInteger('interval_months')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('periods', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'interval_months']);
        });
    }
};
