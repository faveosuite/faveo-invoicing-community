<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * is_trial: the product's free trial. Before this a trial was guessed from its days (14) or a
 * name with "free" in it. The v4.0.2.8.RC.1 seeder marks the existing ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->boolean('is_trial')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('is_trial'));
    }
};
