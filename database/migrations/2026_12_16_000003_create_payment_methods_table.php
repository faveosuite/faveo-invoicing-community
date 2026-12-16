<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment methods the gateways keep for our customers (cards, UPI/bank mandates), so billing can
 * charge renewals without the customer present. Only gateway references and display details are
 * stored, never card data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('gateway', 32);
            $table->string('type', 16);
            $table->string('gateway_customer_ref', 191);
            $table->string('gateway_method_ref', 191);
            $table->string('brand', 32)->nullable();
            $table->string('last4', 4)->nullable();
            $table->unsignedTinyInteger('exp_month')->nullable();
            $table->unsignedSmallInteger('exp_year')->nullable();
            $table->string('mandate_ref', 191)->nullable();
            $table->unsignedBigInteger('mandate_max_minor')->nullable();
            $table->char('mandate_currency', 3)->nullable();
            $table->string('mandate_status', 16)->nullable();
            $table->date('mandate_expires_at')->nullable();
            $table->boolean('off_session_capable')->default(true);
            $table->string('fingerprint', 100)->nullable(); // the same card/UPI id saved again replaces its old copy
            $table->string('status', 16)->default('active');
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->unique(['gateway', 'gateway_method_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
