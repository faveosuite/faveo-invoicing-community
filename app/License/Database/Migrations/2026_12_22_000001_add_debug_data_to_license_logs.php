<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A refused call keeps why it was refused, where it came from and what was compared;
     * a version check or download keeps the license it was made with, when the client sent one.
     */
    public function up(): void
    {
        Schema::table('license_reports', function (Blueprint $table): void {
            $table->string('reason', 64)->nullable()->index();
            $table->string('ip', 45)->nullable();
            $table->string('domain')->nullable();
            $table->json('details')->nullable();
            $table->unsignedInteger('attempts')->default(1);
        });

        Schema::table('version_callbacks', function (Blueprint $table): void {
            $table->string('license_code')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('license_reports', function (Blueprint $table): void {
            $table->dropColumn(['reason', 'ip', 'domain', 'details', 'attempts']);
        });

        Schema::table('version_callbacks', function (Blueprint $table): void {
            $table->dropColumn('license_code');
        });
    }
};
