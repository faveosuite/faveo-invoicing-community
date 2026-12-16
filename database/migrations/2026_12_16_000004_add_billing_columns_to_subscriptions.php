<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The billing engine's view of a subscription: its paid-through period (DATE, anchored to a day of
 * the month), how it is collected (auto = charge the saved method, manual = email a pay link), its
 * billing status, and a scheduled cancel that can be undone. ends_at and friends stay the
 * license's dates and are written from these by the entitlement listener.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->string('billing_status', 16)->default('active');
            $table->string('collection', 8)->default('manual');
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->date('current_period_start')->nullable();
            $table->date('current_period_end')->nullable();
            $table->unsignedTinyInteger('billing_anchor_day')->nullable();
            $table->date('cancel_at')->nullable();
            $table->timestamp('cancel_requested_at')->nullable();
            $table->string('cancel_reason', 64)->nullable();
            $table->boolean('dunning_exempt')->default(false);
            $table->timestamp('needs_attention_at')->nullable();
            // An auto-renewal still running at the gateway from before the billing engine ("gateway:id"), cancelled before ours starts.
            $table->string('legacy_gateway_subscription_id', 191)->nullable();

            $table->index(['billing_status', 'current_period_end']);
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropIndex(['billing_status', 'current_period_end']);
            $table->dropColumn(['billing_status', 'collection', 'payment_method_id', 'current_period_start', 'current_period_end',
                'billing_anchor_day', 'cancel_at', 'cancel_requested_at', 'cancel_reason', 'dunning_exempt', 'needs_attention_at', 'legacy_gateway_subscription_id']);
        });
    }
};
