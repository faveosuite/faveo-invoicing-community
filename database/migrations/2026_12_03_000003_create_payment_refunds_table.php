<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_id')->nullable()->index();
            $table->unsignedBigInteger('payment_attempt_id')->nullable()->index();
            $table->unsignedBigInteger('invoice_id')->nullable()->index(); // the paid invoice this refund gives money back on
            $table->string('gateway', 32);
            $table->string('gateway_refund_id', 191);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_refund_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
