<?php

namespace App\Console\Commands;

use App\Services\OrderFeatures;
use Illuminate\Console\Command;

/** Rebuilds the saved copy of every order's features that the admin order list filters by. */
class RefreshOrderFeatures extends Command
{
    protected $signature = 'orders:refresh-features';

    protected $description = "Rebuild every order's saved features (used only by the order list's feature filter)";

    public function handle(OrderFeatures $features): int
    {
        $this->info('Orders refreshed: '.$features->refreshAll());

        return self::SUCCESS;
    }
}
