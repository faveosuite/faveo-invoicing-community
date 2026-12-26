<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The staff member who sells to an organisation (its sales manager), next to its account manager.
 * Deleting that staff account leaves the organisation without a sales manager.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('organizations', 'sales_manager_id')) {
            return;
        }
        Schema::table('organizations', function (Blueprint $table): void {
            // users.id is an unsigned INT, so the key is too.
            $table->unsignedInteger('sales_manager_id')->nullable()->after('account_manager_id');
            // The index first, so the foreign key uses it rather than adding one of its own.
            $table->index('sales_manager_id');
            $table->foreign('sales_manager_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('organizations', 'sales_manager_id')) {
            return;
        }
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropForeign(['sales_manager_id']);
            $table->dropIndex(['sales_manager_id']);
            $table->dropColumn('sales_manager_id');
        });
    }
};
