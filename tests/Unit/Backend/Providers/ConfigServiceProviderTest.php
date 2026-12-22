<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Providers;

use App\Providers\ConfigServiceProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\DBTestCase;

/**
 * The stored cache driver must not point the test suite at the site's shared file cache.
 */
class ConfigServiceProviderTest extends DBTestCase
{
    public function test_the_stored_cache_driver_does_not_override_the_test_suite_driver(): void
    {
        DB::table('common_settings')->updateOrInsert(['option_name' => 'cache', 'optional_field' => 'driver'], ['option_value' => 'file']);

        (new ConfigServiceProvider($this->app))->register();

        $this->assertSame('array', config('cache.default'));
        $this->assertSame('array', Cache::getDefaultDriver());
    }

    public function test_cached_values_written_by_a_test_stay_out_of_the_file_cache(): void
    {
        $before = Cache::store('file')->get('language');

        Cache::forever('language', 'ar');

        $this->assertSame('ar', Cache::get('language'));
        $this->assertSame($before, Cache::store('file')->get('language'));
    }
}
