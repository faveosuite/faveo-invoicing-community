<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('status_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('status_settings', 'auto_renewal_grace_days')) {
                $table->unsignedTinyInteger('auto_renewal_grace_days')->default(8);
                $table->unsignedTinyInteger('auto_renewal_approval_days')->default(7);
            }
            // Billing engine schedule (admin settings): reminder before renewal, card retries, cancel after non-payment.
            if (! Schema::hasColumn('status_settings', 'billing_reminder_days')) {
                $table->unsignedTinyInteger('billing_reminder_days')->default(7);
                $table->string('billing_retry_days', 32)->default('1,3,5');
                $table->unsignedTinyInteger('billing_max_attempts')->default(8);
                $table->unsignedTinyInteger('billing_cancel_days')->default(14);
            }
        });
    }

    public function down(): void
    {
        Schema::table('status_settings', function (Blueprint $table) {
            $table->dropColumn(['auto_renewal_grace_days', 'auto_renewal_approval_days', 'billing_reminder_days', 'billing_retry_days',
                'billing_max_attempts', 'billing_cancel_days']);
        });
    }
};
