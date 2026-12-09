<?php

use App\Services\EmailCatalog;
use Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Existing installs get the presentation update. Fresh installs seed the current defaults.
        if (DB::table('notify_template_drafts')->whereIn('template', array_keys(EmailCatalog::EMAILS))->exists()) {
            DB::transaction(fn () => (new DatabaseSeeder)->refreshEmailDefaults());
        }
    }

    public function down(): void
    {
        // Preserve any edits made to the templates after this copy update.
    }
};
