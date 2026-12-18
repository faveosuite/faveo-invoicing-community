<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outbound webhooks for the Helpdesk integration: endpoints that receive signed event
 * notifications, the delivery log (with retries), and markers that make once-only events
 * (subscription.expiring per threshold, invoice.paid) fire a single time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('webhook_endpoints')) {
            Schema::create('webhook_endpoints', function (Blueprint $table): void {
                $table->id();
                $table->string('url', 2048);
                $table->text('secret'); // encrypted
                $table->json('events');
                $table->boolean('active')->default(true);
                $table->string('description', 191)->nullable();
                $table->unsignedInteger('created_by')->nullable();
                $table->string('token_id', 100)->nullable();
                $table->unsignedInteger('failure_count')->default(0);
                $table->timestamp('disabled_at')->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('webhook_deliveries')) {
            Schema::create('webhook_deliveries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('endpoint_id')->constrained('webhook_endpoints')->cascadeOnDelete();
                $table->uuid('delivery_id')->unique(); // X-Faveo-Delivery, stable across retries
                $table->string('event_id', 40)->index();
                $table->string('event', 64);
                $table->json('payload');
                $table->unsignedSmallInteger('attempt')->default(0);
                $table->string('status', 16)->default('pending'); // pending | success | failed
                $table->unsignedSmallInteger('response_code')->nullable();
                $table->text('response_body')->nullable();
                $table->string('error', 255)->nullable();
                $table->timestamp('next_attempt_at')->nullable()->index();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamps();
                $table->index(['endpoint_id', 'status']);
                $table->index('created_at');
            });
        }

        if (! Schema::hasTable('webhook_event_markers')) {
            Schema::create('webhook_event_markers', function (Blueprint $table): void {
                $table->id();
                $table->string('marker', 191)->unique();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_event_markers');
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
    }
};
