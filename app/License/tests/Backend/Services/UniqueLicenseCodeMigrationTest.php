<?php

namespace App\License\tests\Backend\Services;

use App\License\tests\Backend\LicenseTestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class UniqueLicenseCodeMigrationTest extends LicenseTestCase
{
    #[Test]
    #[Group('license-service')]
    public function shared_codes_stop_the_migration_with_a_list(): void
    {
        $collation = DB::selectOne("SHOW FULL COLUMNS FROM licenses LIKE 'license_code'")->Collation;
        // Stands in for the real table on this connection only, and doesn't end the test's transaction.
        DB::statement("CREATE TEMPORARY TABLE licenses (id int, license_code varchar(255) COLLATE $collation)");
        try {
            DB::table('licenses')->insert([
                ['id' => 1, 'license_code' => 'ABC0005'], ['id' => 2, 'license_code' => 'abc0005'],
                ['id' => 3, 'license_code' => 'OTHER0005'], ['id' => 4, 'license_code' => null], ['id' => 5, 'license_code' => null],
            ]);
            (require app_path('License/Database/Migrations/2026_12_22_000002_make_license_code_unique.php'))->up();
            $this->fail('Shared codes must stop the migration.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsStringIgnoringCase('ABC0005: license ids 1, 2', $exception->getMessage());
            $this->assertStringNotContainsString('OTHER0005', $exception->getMessage());
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS licenses');
        }
    }
}
