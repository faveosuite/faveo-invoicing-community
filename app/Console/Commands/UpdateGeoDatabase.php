<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\GeoLocation;
use Illuminate\Console\Command;

class UpdateGeoDatabase extends Command
{
    protected $signature = 'geo:update-database';

    protected $description = 'Download the MaxMind GeoLite2 City database used to find a visitor\'s country (needs the licence key from Settings → Third-Party Integrations → Geolocation)';

    public function handle(GeoLocation $geo): int
    {
        $key = GeoLocation::licenseKey();
        if ($key === '') {
            // No key is a normal setup: the free lookup services answer instead
            $this->info('No MaxMind licence key saved: visitor countries come from the free lookup services.');

            return self::SUCCESS;
        }

        $error = $geo->update($key);
        GeoLocation::recordUpdate($error); // shown on the settings page
        if ($error !== '') {
            $this->error($error);

            return self::FAILURE;
        }

        $this->info('Country database updated: '.$geo->file());

        return self::SUCCESS;
    }
}
