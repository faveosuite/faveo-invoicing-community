<?php

namespace App\License\Console\Commands;

use Closure;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class LicenseDataMigration extends Command // NOSONAR - large existing class, kept as is: splitting it is a big change for little gain
{
    protected $signature = 'license:migrate-data'
        .' {--host= : License database host}'
        .' {--port= : License database port}'
        .' {--database= : License database name}'
        .' {--username= : License database username}'
        .' {--password= : License database password}' // NOSONAR - an option name for the source database, not a stored credential
        .' {--socket= : License database socket}'
        .' {--sql-file= : Path to a SQL dump file; imports into a temporary DB then migrates from it}'
        .' {--fresh : Truncate all license tables before migration}'
        .' {--include-codes= : Comma-separated license codes to include even without an order mapping}'
        .' {--all-licenses : Include all licenses even without an order mapping}';

    protected $description = 'Migrate data from the external license database into the billing database';

    private const int CHUNK_SIZE = 200;

    private const int INSERT_BATCH_SIZE = 50;

    private const string DROP_DATABASE_SQL = 'DROP DATABASE IF EXISTS `%s`';

    /**
     * @var array<mixed>
     */
    private array $productMap = [];

    /**
     * @var array<mixed>
     */
    private array $afuProductMap = [];

    /**
     * @var array<mixed>
     */
    private array $licenseMap = [];

    /**
     * @var array<mixed>
     */
    private array $versionMap = [];

    /**
     * @var array<mixed>
     */
    private array $licenseCodeUserMap = [];

    /**
     * @var array<mixed>
     */
    private array $includedCodes = [];

    private bool $allLicenses = false;

    private int $skippedUsers = 0;

    private int $resolvedViaOrder = 0;

    private ?string $tempDatabase = null;

    private string $now;

    public function handle(): int
    {
        $this->now = now()->toDateTimeString();

        try {
            $this->setup();

            if (! config('database.connections.license.database')) {
                $this->error('License database connection not configured. Provide --database or --sql-file option.');

                return Command::FAILURE;
            }

            $this->info('Running license system data migration...');
            $this->newLine();

            DB::transaction(fn () => $this->executeSteps());

            $this->printSummary();

            return Command::SUCCESS;
        } catch (Exception $exception) {
            $this->error('Migration failed: '.$exception->getMessage());
            Log::error('License data migration failed', [
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return Command::FAILURE;
        } finally {
            $this->dropTempDatabase();
        }
    }

    private function setup(): void
    {
        if ($this->option('sql-file')) {
            $this->importSqlFile($this->option('sql-file'));
        }

        $this->configureLicenseConnection();

        if ($this->option('include-codes')) {
            $this->includedCodes = array_filter(array_map(
                trim(...),
                explode(',', $this->option('include-codes'))
            ));
        }

        if ($this->option('all-licenses') || in_array('*', $this->includedCodes, strict: true)) {
            $this->allLicenses = true;
        }

        if ($this->option('fresh')) {
            $this->warn('Truncating existing license tables...');
            $this->truncateLicenseTables();
        }
    }

    private function executeSteps(): void
    {
        $steps = [
            ['Building product mapping', $this->buildProductMapping(...)],
            ['Migrating licenses', $this->migrateLicenses(...)],
            ['Migrating installations', $this->migrateInstallations(...)],
            ['Migrating license callbacks', $this->migrateLicenseCallbacks(...)],
            ['Migrating license schemes', $this->migrateLicenseSchemes(...)],
            ['Migrating license notifications', $this->migrateLicenseNotifications(...)],
            ['Migrating banned hosts', $this->migrateBannedHosts(...)],
            ['Migrating license reports', $this->migrateLicenseReports(...)],
            ['Linking product versions', $this->migrateProductVersions(...)],
            ['Migrating version callbacks', $this->migrateVersionCallbacks(...)],
            ['Migrating version installations', $this->migrateVersionInstallations(...)],
            ['Migrating version notifications', $this->migrateVersionNotifications(...)],
            ['Migrating license plugins', $this->migrateLicensePlugins(...)],
            ['Migrating license options', $this->migrateLicenseOptions(...)],
            ['Migrating installation logs', $this->migrateInstallationLogs(...)],
            ['Updating product columns', $this->updateProductColumns(...)],
        ];

        $total = count($steps);

        foreach ($steps as $i => [$label, $action]) {
            $step = $i + 1;
            $this->info(sprintf('[%s/%d] %s...', $step, $total, $label));
            $result = $action();

            if (is_int($result)) {
                $this->line(sprintf('  Migrated %d records', $result));
            }
        }
    }

    private function printSummary(): void
    {
        $this->newLine();
        $this->info('Data migration completed successfully!');
        $this->table(
            ['Metric', 'Count'],
            [
                ['AFL Products mapped', count($this->productMap)],
                ['AFU Products mapped', count($this->afuProductMap)],
                ['Licenses migrated', count($this->licenseMap)],
                ['Licenses user-mapped via order', $this->resolvedViaOrder],
                ['Versions migrated', count($this->versionMap)],
                ...($this->skippedUsers > 0
                    ? [['Licenses skipped (no order mapping)', $this->skippedUsers]]
                    : []),
            ]
        );
    }

    /**
     * Migrate a source table into a destination table using lazyById for
     * memory-efficient streaming and batch inserts.
     *
     * The transformer closure receives each source row and returns the
     * destination row array, or null to skip the row.
     */
    private function migrateTable(
        string $sourceTable,
        string $destTable,
        string $primaryKey,
        Closure $transformer,
        ?string $productKey = null,
        bool $ignoreDuplicates = false,
        bool $isAfu = false,
    ): int {
        $count = 0;

        $this->licenseDb()->table($sourceTable)
            ->lazyById(self::CHUNK_SIZE, $primaryKey)
            ->filter(function (\stdClass $row) use ($productKey, $isAfu): bool {
                if (! $productKey) {
                    return true;
                }

                $pid = $row->{$productKey};

                return $isAfu
                    ? (isset($this->afuProductMap[$pid]) || isset($this->productMap[$pid]))
                    : isset($this->productMap[$pid]);
            })
            ->map($transformer)
            ->filter()
            ->chunk(self::INSERT_BATCH_SIZE)
            ->each(function ($batch) use ($destTable, $ignoreDuplicates, &$count): void {
                $rows = $batch->all();
                if ($ignoreDuplicates) {
                    DB::table($destTable)->insertOrIgnore($rows);
                } else {
                    DB::table($destTable)->insert($rows);
                }

                $count += count($rows);
            });

        return $count;
    }

    private function migrateInstallations(): int
    {
        return $this->migrateTable(
            'afl_installations', 'installations', 'installation_id',
            fn (\stdClass $r): array => [
                'product_id' => $this->productMap[$r->product_id],
                'user_id' => $this->resolveUserIdForLicense($r->license_code),
                'license_code' => $r->license_code,
                'installation_ip' => $r->installation_ip,
                'installation_domain' => $r->installation_domain,
                'installation_date' => $this->cleanDate($r->installation_date),
                'installation_status' => ($r->installation_status ?? 1) ? 1 : 0,
                'installation_hash' => $r->installation_hash,
                'installation_disable_ip_verification' => $r->installation_disable_ip_verification ?? 0,
                ...$this->timestamps($r),
            ],
            productKey: 'product_id',
        );
    }

    private function migrateLicenseCallbacks(): int
    {
        return $this->migrateTable(
            'afl_callbacks', 'license_callbacks', 'callback_id',
            fn (\stdClass $r): array => [
                'product_id' => $this->productMap[$r->product_id],
                'user_id' => $this->resolveUserIdForLicense($r->license_code),
                'license_code' => $r->license_code,
                'callback_ip' => $r->callback_ip,
                'callback_domain' => $r->callback_domain,
                'callback_date_time' => $this->cleanDate($r->callback_date_time),
                'callback_status' => $r->callback_status ?? 1,
                ...$this->timestamps($r),
            ],
            productKey: 'product_id',
        );
    }

    private function migrateLicenseSchemes(): int
    {
        DB::table('license_schemes')->delete();

        return $this->migrateTable(
            'afl_license_schemes', 'license_schemes', 'scheme_id',
            fn (\stdClass $r): array => [
                'scheme_query' => $r->scheme_query,
                'scheme_status' => $r->scheme_status ?? 1,
                ...$this->timestamps($r),
            ],
        );
    }

    private function migrateBannedHosts(): int
    {
        return $this->migrateTable(
            'afl_banned_hosts', 'license_banned_hosts', 'banned_host_id',
            fn (\stdClass $r): array => [
                'banned_host_ip' => $r->banned_host_ip,
                'banned_host_comments' => $r->banned_host_comments ?? null,
                'banned_host_date' => $this->cleanDate($r->banned_host_date ?? null),
                'banned_host_blocks' => $r->banned_host_blocks ?? null,
                'banned_host_last_block_date' => $this->cleanDate($r->banned_host_last_block_date ?? null),
                ...$this->timestamps($r),
            ],
        );
    }

    private function migrateLicenseReports(): int
    {
        return $this->migrateTable(
            'afl_reports', 'license_reports', 'report_id',
            function (\stdClass $r): ?array {
                if ($r->product_id > 0 && ! isset($this->productMap[$r->product_id])) {
                    return null;
                }

                return [
                    'product_id' => $this->productMap[$r->product_id] ?? null,
                    'user_id' => $this->resolveUserIdForLicense($r->license_code),
                    'license_code' => $r->license_code ?: null,
                    'report_date_time' => $this->cleanDate($r->report_date_time),
                    'report_text' => $r->report_text,
                    'report_system' => $r->report_system ?? 0,
                    'report_status' => $r->report_status ?? 1,
                    ...$this->timestamps($r),
                ];
            },
        );
    }

    private function migrateVersionCallbacks(): int
    {
        return $this->migrateTable(
            'afu_callbacks', 'version_callbacks', 'callback_id',
            fn (\stdClass $r): array => [
                'product_id' => $this->afuProductMap[$r->product_id] ?? $this->productMap[$r->product_id],
                'version_id' => $this->versionMap[$r->version_id] ?? null,
                'callback_type' => $r->callback_type,
                'callback_ip' => $r->callback_ip,
                'callback_path' => $r->callback_path,
                'callback_date_time' => $this->cleanDate($r->callback_date_time),
                'callback_status' => $r->callback_status ?? 1,
                ...$this->timestamps($r),
            ],
            productKey: 'product_id',
            isAfu: true,
        );
    }

    private function migrateVersionInstallations(): int
    {
        return $this->migrateTable(
            'afu_installations', 'version_installations', 'installation_id',
            function (\stdClass $r): ?array {
                $newVersionId = $this->versionMap[$r->version_id] ?? null;
                if (! $newVersionId) {
                    return null;
                }

                $productId = $this->afuProductMap[$r->product_id] ?? $this->productMap[$r->product_id] ?? null;
                if (! $productId) {
                    return null;
                }

                return [
                    'product_id' => $productId,
                    'user_id' => null,
                    'version_id' => $newVersionId,
                    'installation_date' => $this->cleanDate($r->installation_date),
                    'installation_status' => $r->installation_status ?? 1,
                    ...$this->timestamps($r),
                ];
            },
            productKey: 'product_id',
            isAfu: true,
        );
    }

    private function migrateLicensePlugins(): int
    {
        return $this->migrateTable(
            'license_plugins', 'license_plugins', 'id',
            function (\stdClass $r): ?array {
                $newLicenseId = $this->licenseMap[$r->license_id] ?? null;
                $newProductId = $this->productMap[$r->product_id] ?? null;
                if (! $newLicenseId || ! $newProductId) {
                    return null;
                }

                return [
                    'license_id' => $newLicenseId,
                    'product_id' => $newProductId,
                    ...$this->timestamps($r),
                ];
            },
            ignoreDuplicates: true,
        );
    }

    private function migrateLicenseOptions(): int
    {
        return $this->migrateTable(
            'license_options', 'license_options', 'id',
            function (\stdClass $r): ?array {
                $newLicenseId = $this->licenseMap[$r->license_id] ?? null;
                $newProductId = $this->productMap[$r->product_id] ?? null;
                if (! $newLicenseId || ! $newProductId) {
                    return null;
                }

                return [
                    'license_id' => $newLicenseId,
                    'product_id' => $newProductId,
                    'option_group' => $r->option_group ?? '',
                    'option_name' => $r->option_name ?? '',
                    'key' => $r->key ?? '',
                    'value' => $r->value ?? '',
                    ...$this->timestamps($r),
                ];
            },
        );
    }

    private function migrateInstallationLogs(): int
    {
        return $this->migrateTable(
            'installation_logs', 'installation_logs', 'id',
            fn (\stdClass $r): array => [
                'license_code' => $r->license_code,
                'version_number' => $r->version_number ?? null,
                'installation_ip' => $r->installation_ip,
                'installation_domain' => $r->installation_domain ?? '',
                'installation_last_active_date' => $this->cleanDate($r->installation_last_active_date),
                'installation_status' => $r->installation_status ?? 1,
                ...$this->timestamps($r),
            ],
        );
    }

    private function buildProductMapping(): void // NOSONAR - one-time data migration command
    {
        $billingBySku = DB::table('products')->whereNotNull('product_sku')->pluck('id', 'product_sku');
        $billingByName = DB::table('products')->pluck('id', 'name');

        // 1. Map AFL products (including soft-deleted if already in billing)
        $this->licenseDb()->table('afl_products')
            ->lazyById(self::CHUNK_SIZE, 'product_id')
            ->each(function (object $lp) use ($billingBySku, $billingByName): void {
                $sku = $lp->product_sku ?? null;

                if ($sku && $billingBySku->has($sku)) {
                    $this->productMap[$lp->product_id] = $billingBySku[$sku];

                    return;
                }

                if ($billingByName->has($lp->product_title)) {
                    $this->productMap[$lp->product_id] = $billingByName[$lp->product_title];

                    return;
                }

                // If product was soft-deleted in AFL and doesn't exist in billing, skip creating it
                if ($lp->deleted_at !== null) {
                    return;
                }

                $newId = DB::table('products')->insertGetId([
                    'name' => $lp->product_title,
                    'description' => $lp->product_description ?? '',
                    'product_sku' => $sku,
                    'status' => $lp->product_status ?? 1,
                    'created_at' => $lp->created_at ?? $this->now,
                    'updated_at' => $this->now,
                ]);

                $this->productMap[$lp->product_id] = $newId;
                if ($sku) {
                    $billingBySku[$sku] = $newId;
                }

                $billingByName[$lp->product_title] = $newId;
                $this->warn(sprintf('  Created new product: %s (ID: %d)', $lp->product_title, $newId));
            });

        // 2. Map AFU products (for versions, update callbacks, and installations)
        $this->licenseDb()->table('afu_products')
            ->lazyById(self::CHUNK_SIZE, 'product_id')
            ->each(function (object $ap) use ($billingBySku, $billingByName): void {
                $sku = $ap->product_sku ?? null;

                if ($sku && $billingBySku->has($sku)) {
                    $this->afuProductMap[$ap->product_id] = $billingBySku[$sku];

                    return;
                }

                if ($billingByName->has($ap->product_title)) {
                    $this->afuProductMap[$ap->product_id] = $billingByName[$ap->product_title];

                    return;
                }

                // Fallback: check if same ID was mapped in AFL
                if (isset($this->productMap[$ap->product_id])) {
                    $this->afuProductMap[$ap->product_id] = $this->productMap[$ap->product_id];

                    return;
                }
            });

        $this->line(sprintf('  Mapped %d AFL products, %d AFU products', count($this->productMap), count($this->afuProductMap)));
    }

    private function migrateLicenses(): int
    {
        $count = 0;
        $orderUserMap = DB::table('orders')
            ->whereNotNull('number')
            ->pluck('client', 'number')
            ->all();

        $this->licenseDb()->table('afl_licenses')
            ->lazyById(self::CHUNK_SIZE, 'license_id')
            ->each(function (object $lic) use (&$count, $orderUserMap): void {
                $newProductId = $this->productMap[$lic->product_id] ?? null;
                if (! $newProductId) {
                    $this->warn(sprintf('  Skipping license #%s - orphaned product #%s', $lic->license_id, $lic->product_id));

                    return;
                }

                if (empty($lic->license_code)) {
                    return;
                }

                $existing = DB::table('licenses')->where('license_code', $lic->license_code)->first();
                if ($existing) {
                    $this->licenseMap[$lic->license_id] = $existing->id;

                    return;
                }

                $orderNumber = $lic->license_order_number;
                $newUserId = null;

                if ($orderNumber !== null && $orderNumber !== '' && isset($orderUserMap[$orderNumber])) {
                    $newUserId = (int) $orderUserMap[$orderNumber];
                    $this->resolvedViaOrder++;
                }

                if (! $newUserId && ! $this->allLicenses && ! in_array($lic->license_code, $this->includedCodes, strict: true)) {
                    $this->skippedUsers++;
                    $this->warn(sprintf('  Skipping license %s - no order mapping (use --include-codes or --all-licenses to force)', $lic->license_code));

                    return;
                }

                $this->licenseCodeUserMap[$lic->license_code] = $newUserId;

                $newId = DB::table('licenses')->insertGetId([
                    'product_id' => $newProductId,
                    'user_id' => $newUserId,
                    'license_code' => $lic->license_code,
                    'license_order_number' => $lic->license_order_number,
                    'license_ip' => $lic->license_ip,
                    'license_domain' => $lic->license_domain,
                    'license_require_domain' => $lic->license_require_domain ?? 0,
                    'license_limit' => $lic->license_limit,
                    'license_date' => $this->cleanDate($lic->license_date),
                    'license_cancel_date' => $this->cleanDate($lic->license_cancel_date),
                    'license_expire_date' => $this->cleanDate($lic->license_expire_date),
                    'license_expire_email_date' => $this->cleanDate($lic->license_expire_email_date ?? null),
                    'license_comments' => $lic->license_comments,
                    'license_status' => $lic->license_status ?? 1,
                    ...$this->timestamps($lic),
                ]);

                $this->licenseMap[$lic->license_id] = $newId;
                // The old updates / support dates become the license's Updates and Support features.
                $this->dateGrants((int) $newId, ['updates' => $lic->license_updates_date ?? null, 'support' => $lic->license_support_date ?? null]);
                $count++;
            });

        return $count;
    }

    private function migrateProductVersions(): int // NOSONAR - one-time data migration command
    {
        $count = 0;

        $this->licenseDb()->table('afu_versions')
            ->lazyById(self::CHUNK_SIZE, 'version_id')
            ->each(function (object $ver) use (&$count): void {
                $newProductId = $this->afuProductMap[$ver->product_id] ?? $this->productMap[$ver->product_id] ?? null;
                if (! $newProductId) {
                    return;
                }

                try {
                    $file = ! empty($ver->version_install_file) ? $ver->version_install_file : ($ver->version_upgrade_file ?? '');
                    $installCount = ($ver->version_install_count ?? 0) > 0 ? (int) $ver->version_install_count : (int) ($ver->version_upgrade_count ?? 0);

                    $existing = DB::table('product_uploads')
                        ->where('product_id', $newProductId)
                        ->where('version', $ver->version_number)
                        ->first();

                    // Billing owns the version list: link to its row, never create one. Versions
                    // only the licence server still has were deleted in billing or are test
                    // uploads, and recreating them would offer customers releases with no file.
                    if (! $existing) {
                        return;
                    }

                    $this->versionMap[$ver->version_id] = $existing->id;
                    $count++;

                    $update = [];
                    if (empty($existing->file) && ! empty($file)) {
                        $update['file'] = $file;
                    }

                    if (($existing->version_install_count ?? 0) === 0 && $installCount > 0) {
                        $update['version_install_count'] = $installCount;
                    }

                    if ($update !== []) {
                        DB::table('product_uploads')->where('id', $existing->id)->update($update);
                    }
                } catch (Exception $exception) {
                    $this->warn(sprintf('  Skipping version #%s: ', $ver->version_id).$exception->getMessage());
                }
            });

        return $count;
    }

    private function migrateLicenseNotifications(): void
    {
        $n = $this->licenseDb()->table('afl_notifications')->first();
        if (! $n) {
            $this->line('  No notifications to migrate');

            return;
        }

        DB::table('license_notifications')->delete();
        DB::table('license_notifications')->insert([
            'notification_product_not_found' => $n->notification_product_not_found ?? '',
            'notification_product_inactive' => $n->notification_product_inactive ?? '',
            'notification_license_ok' => $n->notification_license_ok ?? '',
            'notification_license_not_found' => $n->notification_license_not_found ?? '',
            'notification_invalid_ip' => $n->notification_invalid_ip ?? '',
            'notification_invalid_domain' => $n->notification_invalid_domain ?? '',
            'notification_domain_required' => $n->notification_domain_required ?? '',
            'notification_domain_in_use' => $n->notification_domain_in_use ?? '',
            'notification_license_suspended' => $n->notification_license_suspended ?? '',
            'notification_license_expired' => $n->notification_license_expired ?? '',
            'notification_license_cancelled' => $n->notification_license_cancelled ?? '',
            'notification_license_limit' => $n->notification_license_limit ?? '',
            'notification_installation_not_found' => $n->notification_installation_not_found ?? '',
            'notification_invalid_signature' => $n->notification_invalid_signature ?? '',
            'notification_host_banned' => $n->notification_host_banned ?? '',
            'notification_unknown_error' => $n->notification_unknown_error ?? '',
            ...$this->timestamps($n),
        ]);

        $this->line('  Migrated 1 notification record');
    }

    private function migrateVersionNotifications(): void
    {
        $n = $this->licenseDb()->table('afu_notifications')->first();
        if (! $n) {
            $this->line('  No version notifications to migrate');

            return;
        }

        DB::table('version_notifications')->delete();
        DB::table('version_notifications')->insert([
            'notification_operation_ok' => $n->notification_operation_ok ?? '',
            'notification_product_not_found' => $n->notification_product_not_found ?? '',
            'notification_product_inactive' => $n->notification_product_inactive ?? '',
            'notification_product_no_versions' => $n->notification_product_no_versions ?? '',
            'notification_version_not_found' => $n->notification_version_not_found ?? '',
            'notification_version_inactive' => $n->notification_version_inactive ?? '',
            'notification_version_expired' => $n->notification_version_expired ?? '',
            'notification_install_limit_reached' => $n->notification_install_limit_reached ?? '',
            'notification_upgrade_limit_reached' => $n->notification_upgrade_limit_reached ?? '',
            'notification_install_archive_not_found' => $n->notification_install_archive_not_found ?? '',
            'notification_install_query_not_found' => $n->notification_install_query_not_found ?? '',
            'notification_upgrade_archive_not_found' => $n->notification_upgrade_archive_not_found ?? '',
            'notification_upgrade_query_not_found' => $n->notification_upgrade_query_not_found ?? '',
            'notification_raw_install_query_not_found' => $n->notification_raw_install_query_not_found ?? '',
            'notification_raw_upgrade_query_not_found' => $n->notification_raw_upgrade_query_not_found ?? '',
            'notification_installation_not_verified' => $n->notification_installation_not_verified ?? '',
            'notification_invalid_parameter' => $n->notification_invalid_parameter ?? '',
            'notification_invalid_signature' => $n->notification_invalid_signature ?? '',
            'notification_host_banned' => $n->notification_host_banned ?? '',
            'notification_unknown_error' => $n->notification_unknown_error ?? '',
        ]);

        $this->line('  Migrated 1 version notification record');
    }

    private function updateProductColumns(): int // NOSONAR - one-time data migration command
    {
        $count = 0;

        // 1. Update from AFL products (homepage, download URL, envato ID)
        $this->licenseDb()->table('afl_products')
            ->lazyById(self::CHUNK_SIZE, 'product_id')
            ->each(function (object $lp) use (&$count): void {
                $billingProductId = $this->productMap[$lp->product_id] ?? null;
                if (! $billingProductId) {
                    return;
                }

                $updateData = array_filter([
                    'product_url_homepage' => $lp->product_url_homepage,
                    'product_url_download' => $lp->product_url_download,
                    'product_envato_id' => $lp->product_envato_id,
                ], fn ($v): bool => $v !== null && $v !== '');

                if ($updateData !== []) {
                    DB::table('products')->where('id', $billingProductId)->update($updateData);
                    $count++;
                }
            });

        // 2. Update from AFU products (product_key, product_max_active_versions, product_url_homepage, product_path)
        $billingBySku = DB::table('products')->whereNotNull('product_sku')->pluck('id', 'product_sku');
        $billingByName = DB::table('products')->pluck('id', 'name');

        $this->licenseDb()->table('afu_products')
            ->lazyById(self::CHUNK_SIZE, 'product_id')
            ->each(function (object $ap) use ($billingBySku, $billingByName, &$count): void {
                $billingProductId = $this->afuProductMap[$ap->product_id]
                    ?? ($ap->product_sku ? $billingBySku[$ap->product_sku] ?? null : null)
                    ?? $billingByName[$ap->product_title] ?? null;

                if (! $billingProductId) {
                    return;
                }

                $updateData = [];

                if (! empty($ap->product_key)) {
                    $updateData['product_key'] = $ap->product_key;
                }

                if (! empty($ap->product_max_active_versions)) {
                    $updateData['product_max_active_versions'] = $ap->product_max_active_versions;
                }

                if (! empty($ap->product_url_homepage)) {
                    $updateData['product_url_homepage'] = $ap->product_url_homepage;
                }

                if (! empty($ap->product_path)) {
                    $updateData['product_path'] = $ap->product_path;
                }

                if ($updateData !== []) {
                    DB::table('products')->where('id', $billingProductId)->update($updateData);
                    $count++;
                }
            });

        return $count;
    }

    private function configureLicenseConnection(): void
    {
        $host = $this->option('host') ?: config('database.connections.mysql.host', 'localhost');
        $port = $this->option('port') ?: config('database.connections.mysql.port', '');
        $database = $this->tempDatabase
            ?: ($this->option('database') ?: config('database.connections.mysql.database', ''));
        $username = $this->option('username') ?: config('database.connections.mysql.username', 'root');
        $password = $this->option('password') ?: config('database.connections.mysql.password', '');
        $socket = $this->option('socket') ?: config('database.connections.mysql.unix_socket', '');

        Config::set('database.connections.license', [
            'driver' => 'mysql',
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'unix_socket' => $socket,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => false,
            'engine' => config('database.connections.mysql.engine'),
        ]);

        DB::purge('license');
    }

    private function licenseDb(): ConnectionInterface
    {
        return DB::connection('license');
    }

    private function importSqlFile(string $filePath): void
    {
        if (! file_exists($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('SQL file not found or not readable: '.$filePath);
        }

        $host = $this->option('host') ?: config('database.connections.mysql.host', 'localhost');
        $port = $this->option('port') ?: config('database.connections.mysql.port', '3306');
        $username = $this->option('username') ?: config('database.connections.mysql.username', 'root');
        $password = $this->option('password') ?: config('database.connections.mysql.password', '');
        $socket = $this->option('socket') ?: config('database.connections.mysql.unix_socket', '');

        $this->tempDatabase = 'license_migration_tmp_'.time();
        $this->info('Creating temporary database: '.$this->tempDatabase);

        DB::statement(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $this->tempDatabase));

        $cmd = ['mysql'];
        if ($socket) {
            $cmd[] = '--socket='.$socket;
        } else {
            $cmd[] = '--host='.$host;
            if ($port) {
                $cmd[] = '--port='.$port;
            }
        }

        $cmd[] = '--user='.$username;
        $cmd[] = $this->tempDatabase;

        $env = array_merge(getenv(), ['MYSQL_PWD' => $password]);

        $this->info('Importing SQL file into temporary database...');

        $descriptors = [
            0 => ['file', $filePath, 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes, env_vars: $env); // nosemgrep: php.lang.security.exec-use.exec-use

        if (! is_resource($process)) {
            DB::statement(sprintf(self::DROP_DATABASE_SQL, $this->tempDatabase));
            $this->tempDatabase = null;
            throw new RuntimeException('Failed to start mysql process. Ensure the mysql CLI is installed and in PATH.');
        }

        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            DB::statement(sprintf(self::DROP_DATABASE_SQL, $this->tempDatabase));
            $this->tempDatabase = null;
            throw new RuntimeException(sprintf('SQL import failed (exit code %s): %s', $exitCode, $stderr));
        }

        $this->info(sprintf("SQL file imported successfully into '%s'.", $this->tempDatabase));
    }

    private function dropTempDatabase(): void
    {
        if (! $this->tempDatabase) {
            return;
        }

        $this->warn('Dropping temporary database: '.$this->tempDatabase);
        try {
            DB::purge('license');
            DB::statement(sprintf(self::DROP_DATABASE_SQL, $this->tempDatabase));
        } catch (Exception $exception) {
            $this->warn(sprintf("Could not drop temporary database '%s': ", $this->tempDatabase).$exception->getMessage());
        }

        $this->tempDatabase = null;
    }

    private function truncateLicenseTables(): void
    {
        $tables = [
            'installation_logs', 'license_options', 'license_plugins',
            'version_installations', 'version_callbacks',
            'product_uploads', 'license_reports',
            'license_banned_hosts', 'license_notifications',
            'version_notifications', 'license_schemes',
            'license_callbacks', 'installations', 'licenses',
        ];

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->truncate();
            }
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    private function resolveUserIdForLicense(?string $licenseCode): ?int
    {
        if ($licenseCode === null || $licenseCode === '') {
            return null;
        }

        return $this->licenseCodeUserMap[$licenseCode] ?? null;
    }

    /**
     * Date grants on a license, owned by its order's subscription when this app has that order.
     *
     * @param  array<string, string|null>  $ends  code => old date (empty or 0000-… = never)
     */
    private function dateGrants(int $licenseId, array $ends): void
    {
        $license = \App\License\Models\License::find($licenseId);
        $subscriptionId = $license !== null ? resolve(\App\Services\EntitlementService::class)->subscriptionIdOf($license) : null;
        foreach ($ends as $code => $end) {
            DB::table('grants')->insertOrIgnore(['license_id' => $licenseId, 'subscription_id' => $subscriptionId, 'code' => $code, 'value' => null,
                'source' => \App\Model\Product\Grant::DATE, 'ends_at' => \App\Services\EntitlementService::day($this->cleanDate($end)), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function cleanDate(?string $date): ?string
    {
        $parsed = rescue(fn () => Date::parse($date), report: false);

        return $parsed?->year > 0 ? $parsed->toDateTimeString() : null;
    }

    /**
     * @return array<mixed>
     */
    private function timestamps(\stdClass $row): array
    {
        return [
            'created_at' => $row->created_at ?? $this->now,
            'updated_at' => $row->updated_at ?? $this->now,
        ];
    }
}
