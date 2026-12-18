<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Helpdesk actions: stored responses for Idempotency-Key replays, and the signed guest payment
 * links staff send for an invoice (kept so a link can be revoked and its use recorded).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('api_idempotency_keys')) {
            Schema::create('api_idempotency_keys', function (Blueprint $table): void {
                $table->id();
                // "token:<id>" for a bearer token, "user:<id>" for an admin session.
                $table->string('owner', 120);
                $table->string('idempotency_key', 191);
                $table->char('request_hash', 64);
                // Null while the first request is still running.
                $table->unsignedSmallInteger('status_code')->nullable();
                $table->longText('response')->nullable();
                $table->timestamps();
                $table->unique(['owner', 'idempotency_key']);
                $table->index('created_at');
            });
        }

        if (! Schema::hasTable('invoice_payment_links')) {
            Schema::create('invoice_payment_links', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('invoice_id')->index();
                // sha256 of the random nonce carried in the link; the nonce itself is never stored.
                $table->char('nonce_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->unsignedInteger('created_by')->nullable();
                $table->string('source', 16)->default('helpdesk');
                $table->timestamp('revoked_at')->nullable();
                $table->unsignedInteger('revoked_by')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_payment_links');
        Schema::dropIfExists('api_idempotency_keys');
    }
};
