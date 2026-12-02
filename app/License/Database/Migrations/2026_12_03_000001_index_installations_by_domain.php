<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every licence check looks installations up by website (and product): who else is installed
 * here, which plugins attach to this helpdesk. Without this they scan the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! collect(Schema::getIndexes('installations'))->contains('name', 'installations_domain_product_index')) {
            Schema::table('installations', function (Blueprint $table): void {
                $table->index(['installation_domain', 'product_id'], 'installations_domain_product_index');
            });
        }
    }

    public function down(): void
    {
        if (collect(Schema::getIndexes('installations'))->contains('name', 'installations_domain_product_index')) {
            Schema::table('installations', function (Blueprint $table): void {
                $table->dropIndex('installations_domain_product_index');
            });
        }
    }
};
