<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'microsoft_teams_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('microsoft_teams_id')->nullable()->after('skype');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'microsoft_teams_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('microsoft_teams_id');
            });
        }
    }
};
