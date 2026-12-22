<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A link someone removed between an organisation and a record in another system (an agent's
 * "Unlink" in the helpdesk, or Unlink here): matching no longer offers that organisation for that
 * record, so a domain match cannot link it again by itself. Linking the two again removes the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_link_dismissals')) {
            return;
        }
        Schema::create('organization_link_dismissals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('system', 32);
            $table->string('external_id', 191);
            $table->string('dismissed_by', 64)->nullable(); // admin:<id> | api:token:<id>
            $table->timestamps();
            $table->unique(['system', 'external_id', 'organization_id'], 'organization_link_dismissals_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_link_dismissals');
    }
};
