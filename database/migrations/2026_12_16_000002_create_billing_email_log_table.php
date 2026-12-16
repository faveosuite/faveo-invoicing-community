<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per billing email sent, so a retried listener or a duplicate webhook never sends it twice. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_email_log', function (Blueprint $table): void {
            $table->id();
            $table->string('template', 64);
            $table->string('dedupe_key', 191);
            $table->unsignedBigInteger('user_id');
            $table->timestamp('sent_at');

            $table->unique(['template', 'dedupe_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_email_log');
    }
};
