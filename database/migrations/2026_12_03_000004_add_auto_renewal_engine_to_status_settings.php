<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('status_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('status_settings', 'stripe_auto_renewal_engine')) {
                $table->string('stripe_auto_renewal_engine', 10)->default('legacy');
                $table->string('razorpay_auto_renewal_engine', 10)->default('legacy');
                $table->unsignedTinyInteger('auto_renewal_grace_days')->default(8);
                $table->unsignedTinyInteger('auto_renewal_approval_days')->default(7);
            }
        });
    }

    public function down(): void
    {
        Schema::table('status_settings', function (Blueprint $table) {
            $table->dropColumn(['stripe_auto_renewal_engine', 'razorpay_auto_renewal_engine', 'auto_renewal_grace_days', 'auto_renewal_approval_days']);
        });
    }
};
