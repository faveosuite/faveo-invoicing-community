<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Installations, callbacks and logs are found by license code, so two licenses may never share one. */
    public function up(): void
    {
        // Grouped by the column's own collation, so it finds just what the index would refuse
        // ("abc" and "ABC" too), before anything is changed.
        $shared = DB::table('licenses')->whereNotNull('license_code')->groupBy('license_code')->havingRaw('COUNT(*) > 1')
            ->selectRaw("MIN(license_code) as code, GROUP_CONCAT(id ORDER BY id SEPARATOR ', ') as ids")->get();
        if ($shared->isNotEmpty()) {
            throw new RuntimeException("Some licenses share a license code. Give each its own code (or delete the extra one), then run the migration again:\n"
                .$shared->map(fn (object $row): string => sprintf('%s: license ids %s', $row->code, $row->ids))->implode("\n"));
        }

        Schema::table('licenses', function (Blueprint $table): void {
            $table->unique('license_code');
            $table->dropIndex(['license_code']);
            $table->index('license_order_number'); // an order's license is looked up by it everywhere
        });
    }

    public function down(): void
    {
        Schema::table('licenses', function (Blueprint $table): void {
            $table->dropIndex(['license_order_number']);
            $table->index('license_code');
            $table->dropUnique(['license_code']);
        });
    }
};
