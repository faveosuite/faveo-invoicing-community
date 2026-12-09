<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exact lookups used by the Helpdesk integration: an index on invoices.number and updated_at
 * (exact invoice number, updated_since), and comments.meta for a note's source and reference
 * (e.g. the helpdesk ticket a note came from).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            if (! Schema::hasIndex('invoices', 'invoices_number_index')) {
                $table->index('number', 'invoices_number_index');
            }
            if (! Schema::hasIndex('invoices', 'invoices_updated_at_index')) {
                $table->index('updated_at', 'invoices_updated_at_index');
            }
        });

        if (! Schema::hasColumn('comments', 'meta')) {
            Schema::table('comments', function (Blueprint $table): void {
                $table->json('meta')->nullable()->after('description');
            });
        }
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            if (Schema::hasIndex('invoices', 'invoices_number_index')) {
                $table->dropIndex('invoices_number_index');
            }
            if (Schema::hasIndex('invoices', 'invoices_updated_at_index')) {
                $table->dropIndex('invoices_updated_at_index');
            }
        });

        if (Schema::hasColumn('comments', 'meta')) {
            Schema::table('comments', function (Blueprint $table): void {
                $table->dropColumn('meta');
            });
        }
    }
};
