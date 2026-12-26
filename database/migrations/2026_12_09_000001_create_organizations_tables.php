<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff-only organisations: clients grouped into companies so Faveo Helpdesk can match them to its
 * own organisations. Nothing here is visible in the client panel. No organisation is created by
 * this migration: the organizations:suggest command only proposes them for staff to accept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organizations')) {
            Schema::create('organizations', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 191)->index();
                $table->string('slug', 191)->unique();
                $table->unsignedInteger('account_manager_id')->nullable()->index();
                $table->text('notes')->nullable();
                $table->unsignedInteger('created_by')->nullable();
                $table->string('source', 16)->default('manual'); // manual | backfill | api
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('organization_user')) {
            Schema::create('organization_user', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
                $table->unsignedInteger('user_id')->index();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
                $table->string('role', 32)->default('member'); // member | owner | billing_contact | technical_contact
                $table->boolean('is_primary')->default(false);
                $table->unsignedInteger('added_by')->nullable();
                $table->timestamps();
                $table->unique(['organization_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('organization_domains')) {
            Schema::create('organization_domains', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
                // Lower-case, punycode, no "www."; one organisation per domain.
                $table->string('domain', 191)->unique();
                $table->boolean('verified')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('organization_external_refs')) {
            Schema::create('organization_external_refs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
                $table->string('system', 32);
                $table->string('external_id', 191);
                $table->string('external_url', 512)->nullable();
                $table->json('meta')->nullable();
                $table->string('linked_by', 64)->nullable(); // admin:<id> | api:token:<id>
                $table->timestamps();
                $table->unique(['system', 'external_id']);
                $table->unique(['organization_id', 'system']);
            });
        }

        if (! Schema::hasTable('organization_suggestions')) {
            Schema::create('organization_suggestions', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 191)->unique(); // company:<normalised> | domain:<domain>
                $table->string('name', 191);
                $table->string('domain', 191)->nullable();
                $table->json('user_ids');
                $table->unsignedSmallInteger('score')->default(0); // 3 strong, 2 medium, 1 weak
                $table->string('status', 16)->default('pending')->index(); // pending | accepted | ignored
                $table->unsignedBigInteger('organization_id')->nullable();
                $table->unsignedInteger('resolved_by')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_suggestions');
        Schema::dropIfExists('organization_external_refs');
        Schema::dropIfExists('organization_domains');
        Schema::dropIfExists('organization_user');
        Schema::dropIfExists('organizations');
    }
};
