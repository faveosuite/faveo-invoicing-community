<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill suggestions that point at an organisation deleted before this change go back to
 * "pending" (deleting an organisation now reopens them itself).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organization_suggestions') || ! Schema::hasTable('organizations')) {
            return;
        }

        $deleted = DB::table('organizations')->whereNotNull('deleted_at')->pluck('id');
        $missing = DB::table('organization_suggestions')
            ->whereNotNull('organization_id')
            ->whereNotIn('organization_id', DB::table('organizations')->select('id'))
            ->pluck('organization_id');

        DB::table('organization_suggestions')
            ->whereIn('organization_id', $deleted->merge($missing)->unique()->values())
            ->whereIn('status', ['accepted', 'merged'])
            ->update(['status' => 'pending', 'organization_id' => null, 'resolved_by' => null, 'resolved_at' => null]);
    }

    public function down(): void
    {
        // Nothing to undo: the organisations these rows pointed at no longer exist.
    }
};
