<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing's outbox: every billing fact (invoice issued, payment failed, subscription suspended…)
 * is written here in the same transaction as the change. `billing:dispatch-events` delivers each
 * row to its listeners (emails, license sync, admin alerts) and marks it dispatched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type', 64);
            $table->string('subject_type', 64);
            $table->unsignedBigInteger('subject_id');
            $table->json('payload');
            $table->timestamp('occurred_at');
            $table->timestamp('dispatched_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);

            $table->index(['dispatched_at', 'occurred_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_events');
    }
};
