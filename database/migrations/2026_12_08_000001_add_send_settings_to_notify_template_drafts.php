<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-email send settings, read by App\Services\Notifier:
 * - active: admins can turn one email off without stopping all email.
 * - audience: who the email is for (customer or admin); fixed per email, set by the seeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notify_template_drafts', function (Blueprint $table): void {
            $table->boolean('active')->default(true)->after('category_id');
            $table->enum('audience', ['customer', 'admin'])->default('customer')->after('active');
        });
    }

    public function down(): void
    {
        Schema::table('notify_template_drafts', fn (Blueprint $table) => $table->dropColumn(['active', 'audience']));
    }
};
