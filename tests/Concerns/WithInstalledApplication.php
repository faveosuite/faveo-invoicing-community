<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Http\Middleware\Install;

/**
 * Lets requests past the installer check. CI has no .env file, so without this every web
 * request is redirected to probe.php; all other middleware still runs.
 */
trait WithInstalledApplication
{
    protected function setUpWithInstalledApplication(): void
    {
        $this->withoutMiddleware(Install::class);
    }
}
