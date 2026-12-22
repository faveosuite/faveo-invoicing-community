<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Installations, callbacks and logs are found by license code, so two licenses may never share one. */
    public function up(): void
    {
        Schema::table('licenses', function (Blueprint $table): void {
            $table->unique('license_code');
            $table->dropIndex(['license_code']);
        });
    }

    public function down(): void
    {
        Schema::table('licenses', function (Blueprint $table): void {
            $table->index('license_code');
            $table->dropUnique(['license_code']);
        });
    }
};
