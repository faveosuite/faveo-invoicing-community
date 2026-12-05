<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('payable_type');
            $table->unsignedBigInteger('payable_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('gateway', 32);
            $table->string('gateway_reference', 191);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->decimal('credit_applied', 12, 2)->default(0);
            $table->string('status', 32)->default('started');
            $table->string('status_reason')->nullable();
            $table->string('gateway_charge_id', 191)->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
            $table->index(['payable_type', 'payable_id']);
            $table->index(['status', 'created_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->string('gateway_reference', 191)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['gateway_reference']);
            $table->dropColumn('gateway_reference');
        });
        Schema::dropIfExists('payment_attempts');
    }
};
