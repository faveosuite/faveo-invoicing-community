<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The old auto-renewal storage, as an install has it when it is updated to v4.0.2.9. A fresh
 * database no longer has it (the v4.0.2.9 seeder drops it), so it is put back for each test.
 * Added before the test's transaction opens and dropped after it is rolled back: MySQL commits
 * an open transaction on every schema change.
 */
trait HasLegacyAutoRenewalColumns
{
    /** @var list<string> */
    private array $addedLegacyColumns = [];

    private bool $addedAutoRenewals = false;

    public function createApplication()
    {
        $app = parent::createApplication();

        $this->addedLegacyColumns = array_values(array_filter(['subscribe_id', 'autoRenew_status', 'rzp_subscription'],
            fn (string $column): bool => ! Schema::hasColumn('subscriptions', $column)));
        if ($this->addedLegacyColumns !== []) {
            Schema::table('subscriptions', function (Blueprint $table): void {
                foreach ($this->addedLegacyColumns as $column) {
                    $table->string($column)->nullable();
                }
            });
        }

        $this->addedAutoRenewals = ! Schema::hasTable('auto_renewals');
        if ($this->addedAutoRenewals) {
            Schema::create('auto_renewals', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('user_id');
                $table->unsignedInteger('order_id')->nullable();
                $table->string('customer_id');
                $table->string('payment_method')->nullable();
                $table->string('payment_intent_id')->nullable();
                $table->timestamps();
            });
        }

        return $app;
    }

    /** Called by Laravel after DatabaseTransactions is set up, so this runs after its rollback. */
    protected function setUpHasLegacyAutoRenewalColumns(): void
    {
        $this->beforeApplicationDestroyed(function (): void {
            if ($this->addedLegacyColumns !== []) {
                Schema::dropColumns('subscriptions', $this->addedLegacyColumns);
            }
            if ($this->addedAutoRenewals) {
                Schema::drop('auto_renewals');
            }
        });
    }
}
