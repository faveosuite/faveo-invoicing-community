<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clients whose primary flag sits on a deleted organisation (or who lost it when they left their
 * primary organisation) get one of their live organisations as primary again: the one they joined
 * first. Deleting an organisation and removing a member now do this themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organization_user') || ! Schema::hasTable('organizations')) {
            return;
        }

        $deleted = DB::table('organizations')->whereNotNull('deleted_at')->select('id');
        DB::table('organization_user')->where('is_primary', true)->whereIn('organization_id', $deleted)->update(['is_primary' => false]);

        $live = fn () => DB::table('organization_user')
            ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
            ->whereNull('organizations.deleted_at');

        $withPrimary = $live()->where('organization_user.is_primary', true)->select('organization_user.user_id');
        $firstRows = $live()
            ->whereNotIn('organization_user.user_id', $withPrimary)
            ->orderBy('organization_user.created_at')->orderBy('organization_user.id')
            ->get(['organization_user.id', 'organization_user.user_id'])
            ->unique('user_id')->pluck('id');

        foreach ($firstRows->chunk(500) as $chunk) {
            DB::table('organization_user')->whereIn('id', $chunk->values()->all())->update(['is_primary' => true]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the flags moved only for clients who had no primary organisation.
    }
};
