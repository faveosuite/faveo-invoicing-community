<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What accepting or merging a suggestion changed (clients added, domain added), so staff can undo it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_suggestions') && ! Schema::hasColumn('organization_suggestions', 'resolution')) {
            Schema::table('organization_suggestions', function (Blueprint $table): void {
                $table->json('resolution')->nullable()->after('resolved_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('organization_suggestions', 'resolution')) {
            Schema::table('organization_suggestions', function (Blueprint $table): void {
                $table->dropColumn('resolution');
            });
        }
    }
};
