<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LIVE = "'setting_up','active','action_required','past_due'";

    public function up(): void
    {
        if (! Schema::hasColumn('auto_renewals', 'status')) {
            Schema::table('auto_renewals', function (Blueprint $table) {
                $table->string('customer_id')->nullable()->change();
                $table->string('gateway', 20)->nullable();
                $table->string('status', 20)->nullable();
                $table->string('gateway_customer_id')->nullable();
                $table->string('gateway_subscription_id')->nullable();
                $table->string('gateway_payment_method_id')->nullable();
                $table->string('gateway_price_ref')->nullable();
                $table->json('quote')->nullable();
                $table->timestamp('current_period_end')->nullable();
                $table->text('action_url')->nullable();
                $table->string('payment_method_label')->nullable();
                $table->string('status_reason', 255)->nullable();
                $table->timestamp('last_event_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 30)->nullable();
                // No foreign key: MySQL refuses a stored generated column over a SET NULL foreign key column.
                $table->unsignedBigInteger('replaces_id')->nullable()->index();
                $table->index(['gateway', 'gateway_subscription_id']);
            });

            DB::table('auto_renewals')->whereNotNull('payment_method')->update(['gateway' => DB::raw('LOWER(payment_method)')]);
        }

        if (! Schema::hasColumn('auto_renewals', 'live_order_id')) {
            // One live row per order, plus at most one replacement waiting for approval (7.4).
            // The table rebuild re-checks foreign keys, and production has rows whose user was deleted.
            Schema::disableForeignKeyConstraints();
            DB::statement('ALTER TABLE auto_renewals ADD COLUMN live_order_id INT UNSIGNED GENERATED ALWAYS AS '
                .'(IF(status IN ('.self::LIVE.") AND NOT (status = 'setting_up' AND replaces_id IS NOT NULL), order_id, NULL)) STORED");
            DB::statement('ALTER TABLE auto_renewals ADD COLUMN pending_replacement_order_id INT UNSIGNED GENERATED ALWAYS AS '
                ."(IF(status = 'setting_up' AND replaces_id IS NOT NULL, order_id, NULL)) STORED");
            DB::statement('CREATE UNIQUE INDEX auto_renewals_live_order_unique ON auto_renewals (live_order_id)');
            DB::statement('CREATE UNIQUE INDEX auto_renewals_pending_replacement_unique ON auto_renewals (pending_replacement_order_id)');
            Schema::enableForeignKeyConstraints();
        }

        if (! Schema::hasTable('auto_renewal_events')) {
            Schema::create('auto_renewal_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('auto_renewal_id');
                $table->foreign('auto_renewal_id')->references('id')->on('auto_renewals')->cascadeOnDelete();
                $table->string('gateway', 20);
                $table->string('type', 30);
                $table->string('charge_key', 191);
                $table->bigInteger('amount_minor')->nullable();
                $table->char('currency', 3)->nullable();
                $table->timestamp('period_end')->nullable();
                $table->string('reason', 255)->nullable();
                $table->string('source', 20);
                $table->timestamp('created_at')->nullable();
                $table->unique(['gateway', 'charge_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_renewal_events');
        Schema::table('auto_renewals', function (Blueprint $table) {
            $table->dropUnique('auto_renewals_live_order_unique');
            $table->dropUnique('auto_renewals_pending_replacement_unique');
            $table->dropIndex(['replaces_id']);
            $table->dropIndex(['gateway', 'gateway_subscription_id']);
            $table->dropColumn(['live_order_id', 'pending_replacement_order_id', 'gateway', 'status', 'gateway_customer_id', 'gateway_subscription_id',
                'gateway_payment_method_id', 'gateway_price_ref', 'quote', 'current_period_end', 'action_url', 'payment_method_label',
                'status_reason', 'last_event_at', 'cancelled_at', 'cancel_reason', 'replaces_id']);
        });
    }
};
