<?php

use App\Services\EmailCatalog;
use Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A fresh installation gets these defaults during its normal seed.
        if (! DB::table('notify_template_drafts')->whereIn('template', array_keys(EmailCatalog::EMAILS))->exists()) {
            return;
        }

        DB::transaction(fn () => (new DatabaseSeeder)->refreshEmailDefaults());
    }

    public function down(): void
    {
        // Copy updates may have been edited after the migration.
    }
};
