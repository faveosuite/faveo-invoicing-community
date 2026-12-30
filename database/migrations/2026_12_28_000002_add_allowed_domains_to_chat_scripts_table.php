<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('chat_scripts', 'allowed_domains')) {
            Schema::table('chat_scripts', function (Blueprint $table): void {
                $table->json('allowed_domains')->nullable()->after('script');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('chat_scripts', 'allowed_domains')) {
            Schema::table('chat_scripts', function (Blueprint $table): void {
                $table->dropColumn('allowed_domains');
            });
        }
    }
};
