<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder;
use Illuminate\Console\Command;

/** Tries again to move the old auto-renewals the update could not move (the gateway was down, a wrong key). */
class BillingMoveLegacy extends Command
{
    protected $signature = 'billing:move-legacy';

    protected $description = 'Move the old auto-renewals the update could not move to the billing engine';

    public function handle(): int
    {
        (new DatabaseSeeder)->setCommand($this)->moveLegacyAutoRenewals();

        return self::SUCCESS;
    }
}
