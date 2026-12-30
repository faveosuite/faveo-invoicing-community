<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gateway_events', function (Blueprint $table) {
            $table->json('payload')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('processed_at')->nullable()->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gateway_events', function (Blueprint $table) {
            $table->dropIndex(['processed_at']);
            $table->dropColumn(['payload', 'received_at', 'processed_at', 'attempts', 'last_error']);
        });
    }
};
