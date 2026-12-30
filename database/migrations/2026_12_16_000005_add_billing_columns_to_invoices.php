<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A renewal invoice knows the subscription and the period it pays for, and when it is due. One
 * renewal invoice per subscription and period: a billing run that repeats can never bill twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->string('billing_reason', 16)->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->date('due_date')->nullable();

            // One live invoice per period; a voided one keeps its period but no longer blocks a replacement.
            $table->date('open_period_start')->nullable()->virtualAs("IF(LOWER(status) = 'void', NULL, period_start)");
            $table->unique(['subscription_id', 'open_period_start']);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropUnique(['subscription_id', 'open_period_start']);
            $table->dropColumn(['open_period_start', 'subscription_id', 'billing_reason', 'period_start', 'period_end', 'due_date']);
        });
    }
};
