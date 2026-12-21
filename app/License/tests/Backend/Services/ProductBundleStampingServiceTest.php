<?php

namespace App\License\tests\Backend\Services;

use App\Facades\Attach;
use App\License\Models\LicenseScheme;
use App\License\Services\Ed25519SigningService;
use App\License\Services\LicenseFileService;
use App\License\Services\ProductBundleStampingService;
use App\License\tests\Backend\LicenseTestCase;
use App\Model\Order\Order;
use App\Model\Product\Product;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class ProductBundleStampingServiceTest extends LicenseTestCase
{
    private ProductBundleStampingService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new ProductBundleStampingService(
            new Ed25519SigningService,
            new LicenseFileService(new Ed25519SigningService)
        );
    }

    /**
     * The base helper builds a Product in-memory via `new Product()` plus
     * selective property assignment, which never populates every column
     * attribute (e.g. `subscription`). getAplSalt()'s update() call then
     * diffs old-vs-new state for activity logging, and an unpopulated
     * `subscription` column falls through to the same-named relation
     * instead — comparing a Collection against an int and crashing. A real
     * controller always loads Product via a full `SELECT *`, so reload
     * here too rather than working around a test-only gap.
     */
    protected function createProduct(array $attributes = []): Product
    {
        return parent::createProduct($attributes)->fresh();
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function throws_when_product_has_no_product_key(): void
    {
        $product = $this->createProduct(['product_key' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('has no product_key set');

        $this->service->stampToLocalFile('some/path.zip', $product, '1.0.0');
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function throws_when_canonical_file_is_not_found(): void
    {
        $product = $this->createProduct();
        Attach::shouldReceive('exists')->once()->andReturn(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Canonical build not found');

        $this->service->stampToLocalFile('missing/path.zip', $product, '1.0.0');
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function throws_when_config_file_path_contains_a_traversal_segment(): void
    {
        $product = $this->createProduct(['product_key' => 'TRAVERSALKEY', 'config_file_path' => '../evil.ini']);

        $sourceZip = $this->makeZip(['storage/faveoconfig.ini' => '']);
        $this->stubAttachToServe($sourceZip);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('unsafe zip-internal path');

            $this->service->stampToLocalFile('canonical/path.zip', $product, '1.0.0');
        } finally {
            File::delete($sourceZip);
        }
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function stamping_failure_cleans_up_the_local_temp_copy(): void
    {
        $product = $this->createProduct();
        $garbageSource = tempnam(sys_get_temp_dir(), 'garbage_source_');
        file_put_contents($garbageSource, 'not a real zip');
        $this->stubAttachToServe($garbageSource);

        $before = glob(storage_path(ProductBundleStampingService::TEMP_DIR).'/product_bundle_*');

        try {
            $this->service->stampToLocalFile('some/path.zip', $product, '1.0.0');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('Unable to open canonical build for stamping', $runtimeException->getMessage());
        }

        $after = glob(storage_path(ProductBundleStampingService::TEMP_DIR).'/product_bundle_*');
        $this->assertSame($before, $after);

        File::delete($garbageSource);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function stamps_core_product_faveoconfig_in_database_mode_and_leaves_other_entries_untouched(): void
    {
        $product = $this->createProduct(['product_key' => 'COREKEY123', 'config_file_path' => 'storage/faveoconfig.ini']);

        $sourceZip = $this->makeZip([
            'storage/faveoconfig.ini' => "APL_SALT=old\nPRODUCT_KEY=old\n",
            'app/Plugins/UnrelatedPlugin/config.php' => "<?php\nreturn ['product_id' => 1, 'product_key' => 'OLD', 'version' => '0.0.1'];\n",
        ]);
        $this->stubAttachToServe($sourceZip);

        $resultPath = $this->service->stampToLocalFile('canonical/path.zip', $product, '1.2.3');

        $config = $this->readZipEntry($resultPath, 'storage/faveoconfig.ini');
        $this->assertStringContainsString('PRODUCT_KEY=COREKEY123', $config);
        $this->assertStringContainsString('APP_VERSION=1.2.3', $config);
        $this->assertStringContainsString('PRODUCT_ID='.$product->id, $config);
        $this->assertStringContainsString('LICENSE_MODE=DATABASE', $config);
        $this->assertStringContainsString('ED25519_PUBLIC_KEY=', $config); // database mode checks signatures too
        $this->assertMatchesRegularExpression('/^APL_SALT=[0-9a-f]{16}$/m', $config);

        // Nothing is ever removed from the zip — every plugin folder ships
        // regardless of what this product bundles, same as open source.
        $unrelatedPlugin = $this->readZipEntry($resultPath, 'app/Plugins/UnrelatedPlugin/config.php');
        $this->assertStringContainsString("'product_key' => 'OLD'", $unrelatedPlugin);

        $product->refresh();
        $this->assertNotEmpty($product->apl_salt);

        File::delete($resultPath);
        File::delete($sourceZip);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function apl_salt_is_generated_once_and_reused_on_subsequent_stamps(): void
    {
        $product = $this->createProduct(['product_key' => 'COREKEY456', 'config_file_path' => 'storage/faveoconfig.ini']);
        $sourceZip = $this->makeZip(['storage/faveoconfig.ini' => '']);
        $this->stubAttachToServe($sourceZip);

        $first = $this->service->stampToLocalFile('canonical/path.zip', $product, '1.0.0');
        $firstSalt = Product::find($product->id)->apl_salt;

        // Fresh instance, simulating a brand new request/download.
        $productAgain = Product::find($product->id);
        $second = $this->service->stampToLocalFile('canonical/path.zip', $productAgain, '1.0.1');
        $secondSalt = Product::find($product->id)->apl_salt;

        $this->assertNotEmpty($firstSalt);
        $this->assertSame($firstSalt, $secondSalt);

        File::delete($first);
        File::delete($second);
        File::delete($sourceZip);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function no_plugin_folder_is_ever_stripped_regardless_of_bundling(): void
    {
        $product = $this->createProduct(['product_key' => 'COREKEYB']);
        $plugin = $this->createProduct(['product_key' => 'PLUGKEYB', 'name' => 'Bundled One']);

        $sourceZip = $this->makeZip([
            'storage/faveoconfig.ini' => '',
            'app/Plugins/bundled-one/config.php' => "<?php\nreturn ['product_id' => 1, 'product_key' => 'X', 'version' => '0.0.1'];\n",
            'app/Plugins/not-bundled/config.php' => "<?php\nreturn ['product_id' => 2, 'product_key' => 'Y', 'version' => '0.0.1'];\n",
            'app/Plugins/not-bundled/public/index.php' => '<?php',
        ]);
        $this->stubAttachToServe($sourceZip);

        $resultPath = $this->service->stampToLocalFile('canonical/path.zip', $product, '1.0.0');

        $this->assertTrue($this->zipHasEntry($resultPath, 'app/Plugins/bundled-one/config.php'));
        $this->assertTrue($this->zipHasEntry($resultPath, 'app/Plugins/not-bundled/config.php'));
        $this->assertTrue($this->zipHasEntry($resultPath, 'app/Plugins/not-bundled/public/index.php'));

        File::delete($resultPath);
        File::delete($sourceZip);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function a_plugin_with_no_config_file_path_ships_its_config_php_untouched(): void
    {
        $plugin = $this->createProduct(['product_key' => 'STANDALONEKEY']);

        $sourceZip = $this->makeZip([
            'config.php' => "<?php\nreturn ['product_id' => 5, 'product_key' => 'OLD', 'version' => '0.0.1'];\n",
            'public/index.php' => '<?php',
        ]);
        $this->stubAttachToServe($sourceZip);

        $resultPath = $this->service->stampToLocalFile('canonical/path.zip', $plugin, '3.0.0');

        $config = $this->readZipEntry($resultPath, 'config.php');
        $this->assertStringContainsString("'product_id' => 5", $config);
        $this->assertStringContainsString("'product_key' => 'OLD'", $config);
        $this->assertTrue($this->zipHasEntry($resultPath, 'public/index.php'));

        File::delete($resultPath);
        File::delete($sourceZip);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function a_product_with_a_custom_config_file_path_gets_its_identity_written_there(): void
    {
        $product = $this->createProduct(['product_key' => 'THIRDPARTYKEY', 'config_file_path' => 'settings/identity.ini']);

        $sourceZip = $this->makeZip([
            'config.php' => "<?php\nreturn ['product_id' => 5, 'product_key' => 'OLD', 'version' => '0.0.1'];\n",
        ]);
        $this->stubAttachToServe($sourceZip);

        $resultPath = $this->service->stampToLocalFile('canonical/path.zip', $product, '3.0.0');

        $identity = $this->readZipEntry($resultPath, 'settings/identity.ini');
        $this->assertStringContainsString('PRODUCT_KEY=THIRDPARTYKEY', $identity);
        $this->assertStringContainsString('APP_VERSION=3.0.0', $identity);

        // config.php isn't this product's declared path, so it's left alone.
        $config = $this->readZipEntry($resultPath, 'config.php');
        $this->assertStringContainsString("'product_key' => 'OLD'", $config);

        File::delete($resultPath);
        File::delete($sourceZip);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function file_mode_order_embeds_signed_license_and_public_key(): void
    {
        $product = $this->createProduct([
            'product_key' => 'FILEMODEKEY',
            'config_file_path' => 'storage/faveoconfig.ini',
            'license_file_path' => 'public/script/signature/license.json',
        ]);
        $this->seedLicenseSchemes();

        $orderNumber = random_int(10000000, 99999999);
        $order = Order::factory()->create([
            'product' => $product->id,
            'number' => $orderNumber,
            'license_mode' => 'File',
        ]);
        $license = $this->createLicense([
            'product_id' => $product->id,
            'license_order_number' => $orderNumber,
        ]);

        $sourceZip = $this->makeZip(['storage/faveoconfig.ini' => '']);
        $this->stubAttachToServe($sourceZip);

        $resultPath = $this->service->stampToLocalFile('canonical/path.zip', $product, '1.0.0', $order);

        $config = $this->readZipEntry($resultPath, 'storage/faveoconfig.ini');
        $this->assertStringContainsString('LICENSE_MODE=FILE', $config);
        $this->assertStringContainsString('ED25519_PUBLIC_KEY=', $config);

        $licenseJson = $this->readZipEntry($resultPath, 'public/script/signature/license.json');
        $this->assertNotNull($licenseJson);
        $decoded = json_decode($licenseJson, associative: true);
        $payload = json_decode($decoded['license'], associative: true);
        $this->assertSame($license->license_code, $payload['license_code']);
        $this->assertNotEmpty($decoded['signature']);

        File::delete($resultPath);
        File::delete($sourceZip);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function file_mode_order_does_not_embed_a_license_into_any_plugin_folder(): void
    {
        $product = $this->createProduct([
            'product_key' => 'FILEMODECORE',
            'config_file_path' => 'storage/faveoconfig.ini',
            'license_file_path' => 'public/script/signature/license.json',
        ]);
        $plugin = $this->createProduct([
            'product_key' => 'FILEMODEPLUGIN',
            'name' => 'My Plugin',
            'license_file_path' => 'public/script/signature/license.json',
        ]);
        $this->seedLicenseSchemes();

        $orderNumber = random_int(10000000, 99999999);
        $order = Order::factory()->create(['product' => $product->id, 'number' => $orderNumber, 'license_mode' => 'File']);
        $license = $this->createLicense(['product_id' => $product->id, 'license_order_number' => $orderNumber]);
        $this->grantPlugin($license, $plugin);

        $sourceZip = $this->makeZip([
            'storage/faveoconfig.ini' => '',
            'app/Plugins/my-plugin/config.php' => "<?php\nreturn ['product_id' => 1, 'product_key' => 'X', 'version' => '0.0.1'];\n",
        ]);
        $this->stubAttachToServe($sourceZip);

        $resultPath = $this->service->stampToLocalFile('canonical/path.zip', $product, '1.0.0', $order);

        // Only the target product's own declared path gets the license —
        // plugin folders are never touched, licensed or not.
        $this->assertTrue($this->zipHasEntry($resultPath, 'public/script/signature/license.json'));
        $this->assertFalse($this->zipHasEntry($resultPath, 'app/Plugins/my-plugin/public/script/signature/license.json'));

        File::delete($resultPath);
        File::delete($sourceZip);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function a_storage_read_that_drops_is_picked_up_where_it_stopped(): void
    {
        $product = $this->createProduct(['config_file_path' => 'storage/faveoconfig.ini']);
        $body = bin2hex(random_bytes(10000)); // doesn't compress, so the zip is well past 1,000 bytes
        $sourceZip = $this->makeZip(['storage/faveoconfig.ini' => '', 'big.txt' => $body]);
        $bytes = (string) file_get_contents($sourceZip);
        $opens = [];

        Attach::shouldReceive('exists')->andReturn(true);
        Attach::shouldReceive('size')->andReturn(strlen($bytes));
        Attach::shouldReceive('openStream')->andReturnUsing(function (string $path, int $from) use ($bytes, &$opens) {
            $opens[] = $from;

            // The first connection drops after 1,000 bytes.
            return $this->memoryStream(count($opens) === 1 ? substr($bytes, 0, 1000) : substr($bytes, $from));
        });

        $stamped = $this->service->stampToLocalFile('products/build.zip', $product, '1.0.0');

        $this->assertSame([0, 1000], $opens);
        $this->assertSame($body, $this->readZipEntry($stamped, 'big.txt'));
        $this->assertStringContainsString('PRODUCT_KEY=', (string) $this->readZipEntry($stamped, 'storage/faveoconfig.ini'));

        File::delete([$stamped, $sourceZip]);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function a_storage_read_that_keeps_failing_gives_up_and_leaves_no_temp_file(): void
    {
        $product = $this->createProduct();
        Attach::shouldReceive('exists')->andReturn(true);
        Attach::shouldReceive('size')->andReturn(5000);
        Attach::shouldReceive('openStream')->andThrow(new RuntimeException('connection timed out'));
        Sleep::fake();
        $before = glob(storage_path(ProductBundleStampingService::TEMP_DIR).'/product_bundle_*');

        try {
            $this->service->stampToLocalFile('products/build.zip', $product, '1.0.0');
            $this->fail('Expected the fetch to give up.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('kept failing at byte 0 of 5000', $runtimeException->getMessage());
        }

        $this->assertSame($before, glob(storage_path(ProductBundleStampingService::TEMP_DIR).'/product_bundle_*'));
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds(), Sleep::for(4)->seconds(), Sleep::for(8)->seconds(), Sleep::for(8)->seconds()]);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function download_response_for_returns_a_downloadable_response(): void
    {
        $product = $this->createProduct(['product_key' => 'DLKEY', 'name' => 'My Product']);
        $version = $this->createVersion($product, ['file' => 'release-1.0.0.zip', 'version' => '1.0.0']);

        $sourceZip = $this->makeZip(['storage/faveoconfig.ini' => '']);
        $this->stubAttachToServe($sourceZip);

        $response = $this->service->downloadResponseFor($version, $product, 'products/release-1.0.0.zip');

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertStringContainsString('my-product-1.0.0.zip', (string) $response->headers->get('Content-Disposition'));

        // deleteFileAfterSend() only fires on a real HTTP send, which never
        // happens here — clean up the stamped output file ourselves.
        File::delete($response->getFile()->getPathname());
        File::delete($sourceZip);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function github_zipball_is_stamped_inside_its_top_level_folder(): void
    {
        $product = $this->createProduct(['product_key' => 'GHKEY', 'name' => 'Git Product', 'config_file_path' => 'storage/faveoconfig.ini']);
        $zipball = $this->makeZip(['acme-app-abc1234/' => '', 'acme-app-abc1234/storage/faveoconfig.ini' => '', 'acme-app-abc1234/index.php' => '<?php']);

        $response = $this->service->githubDownloadResponse($zipball, $product, 'v1.2.0');

        $this->assertStringContainsString('git-product-v1.2.0.zip', (string) $response->headers->get('Content-Disposition'));
        $config = (string) $this->readZipEntry($zipball, 'acme-app-abc1234/storage/faveoconfig.ini');
        $this->assertStringContainsString('PRODUCT_KEY=GHKEY', $config);
        $this->assertStringContainsString('APP_VERSION=v1.2.0', $config);
        $this->assertFalse($this->zipHasEntry($zipball, 'storage/faveoconfig.ini')); // not at the zip root
        $this->assertSame('<?php', $this->readZipEntry($zipball, 'acme-app-abc1234/index.php'));

        File::delete($zipball);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function github_zipball_without_config_paths_is_served_untouched_even_with_no_product_key(): void
    {
        $product = $this->createProduct(['product_key' => null, 'config_file_path' => null, 'license_file_path' => null]);
        $zipball = $this->makeZip(['acme-app-abc1234/index.php' => '<?php']);
        $before = md5_file($zipball);

        $response = $this->service->githubDownloadResponse($zipball, $product, 'v1.0.0');

        $this->assertSame($zipball, $response->getFile()->getPathname());
        $this->assertSame($before, md5_file($zipball));

        File::delete($zipball);
    }

    #[Test]
    #[Group('product-bundle-stamping')]
    public function github_stamping_failure_deletes_the_fetched_zipball(): void
    {
        $product = $this->createProduct(['product_key' => null, 'config_file_path' => 'storage/faveoconfig.ini']);
        $zipball = $this->makeZip(['acme-app-abc1234/index.php' => '<?php']);

        try {
            $this->service->githubDownloadResponse($zipball, $product, 'v1.0.0');
            $this->fail('Expected a RuntimeException for the missing product_key.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist($zipball);
        }
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function makeZip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'source_build_');

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return $path;
    }

    private function readZipEntry(string $zipPath, string $entryName): ?string
    {
        $zip = new ZipArchive;
        $zip->open($zipPath);

        $content = $zip->getFromName($entryName);
        $zip->close();

        return $content === false ? null : $content;
    }

    private function zipHasEntry(string $zipPath, string $entryName): bool
    {
        $zip = new ZipArchive;
        $zip->open($zipPath);

        $has = $zip->locateName($entryName) !== false;
        $zip->close();

        return $has;
    }

    private function stubAttachToServe(string $localZipPath): void
    {
        Attach::shouldReceive('exists')->andReturn(true);
        Attach::shouldReceive('size')->andReturnUsing(fn (): int => (int) filesize($localZipPath));
        Attach::shouldReceive('openStream')->andReturnUsing(function (string $path, int $from) use ($localZipPath) {
            $stream = fopen($localZipPath, 'rb');
            fseek($stream, $from);

            return $stream;
        });
    }

    /** A stream holding $bytes, as storage would hand it over. */
    private function memoryStream(string $bytes)
    {
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    private function seedLicenseSchemes(): void
    {
        LicenseScheme::query()->delete();
        LicenseScheme::unguarded(function (): void {
            LicenseScheme::create(['id' => 1, 'scheme_query' => 'select 1 as product_schema', 'scheme_status' => 1]);
            LicenseScheme::create(['id' => 2, 'scheme_query' => 'select 1 as create_schema', 'scheme_status' => 1]);
            LicenseScheme::create(['id' => 3, 'scheme_query' => 'select 1 as update_schema', 'scheme_status' => 1]);
        });
    }
}
