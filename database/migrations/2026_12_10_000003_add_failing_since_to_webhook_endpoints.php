<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When an endpoint's current run of failed deliveries began. An endpoint is only switched off
 * after it has kept failing for a while (helpdesk.webhooks.disable_after_hours), so a short
 * receiver outage with a backlog of deliveries does not disable it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('webhook_endpoints') && ! Schema::hasColumn('webhook_endpoints', 'failing_since')) {
            Schema::table('webhook_endpoints', function (Blueprint $table): void {
                $table->timestamp('failing_since')->nullable()->after('failure_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('webhook_endpoints', 'failing_since')) {
            Schema::table('webhook_endpoints', function (Blueprint $table): void {
                $table->dropColumn('failing_since');
            });
        }
    }
};
