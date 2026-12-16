<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The categories admins group features under, in the order they choose. A feature keeps the
 * category's name in entitlements.category; renaming a category renames it there too.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('entitlement_categories')) {
            return;
        }

        Schema::create('entitlement_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 50)->unique();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        // Starting suggestions, then any category features already use
        $names = collect(['Core', 'Channels', 'Integrations', 'Limits', 'Plugins', 'Dates'])
            ->merge(DB::table('entitlements')->whereNotNull('category')->where('category', '!=', '')->distinct()->pluck('category'))
            ->map(fn ($name): string => trim((string) $name))
            ->unique(fn (string $name): string => mb_strtolower($name))
            ->values();

        DB::table('entitlement_categories')->insert($names->map(fn (string $name, int $i): array => [
            'name' => $name, 'sort' => $i + 1, 'created_at' => now(), 'updated_at' => now(),
        ])->all());
    }

    public function down(): void
    {
        Schema::dropIfExists('entitlement_categories');
    }
};
