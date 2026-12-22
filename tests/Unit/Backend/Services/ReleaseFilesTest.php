<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Services;

use App\FileSystemSettings;
use App\License\Models\Installation;
use App\Model\Mailjob\Condition;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Tests\DBTestCase;

class ReleaseFilesTest extends DBTestCase
{
    private Filesystem $disk;

    protected function setUp(): void
    {
        parent::setUp();
        FileSystemSettings::query()->update(['disk' => 'system']);
        $this->disk = Storage::fake('system'); // never the real release files
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
    }

    public function test_a_shared_build_stays_until_its_last_version_is_deleted(): void
    {
        $first = $this->version('shared.zip');
        $second = $this->version('shared.zip');

        $this->deleteJson('/product/upload', ['select' => [$first->id]])->assertOk();
        $this->disk->assertExists('products/shared.zip');

        $this->deleteJson('/product/upload', ['select' => [$second->id]])->assertOk();
        $this->disk->assertMissing('products/shared.zip');
    }

    public function test_deleting_a_product_takes_only_its_own_files(): void
    {
        $own = $this->version('own.zip');
        $this->version('shared.zip', $own->product);
        $this->version('shared.zip');

        $this->deleteJson('/products', ['product_ids' => [$own->product_id]]);
        Product::find($own->product_id)?->delete();

        $this->disk->assertMissing('products/own.zip');
        $this->disk->assertExists('products/shared.zip');
    }

    public function test_replacing_a_file_deletes_the_old_one_and_a_plain_edit_deletes_nothing(): void
    {
        $version = $this->version('old.zip');
        $this->disk->put('products/new.zip', 'zip');

        $version->update(['title' => 'Renamed']);
        $this->disk->assertExists('products/old.zip');

        $version->update(['file' => 'new.zip']);
        $this->disk->assertMissing('products/old.zip');
        $this->disk->assertExists('products/new.zip');
    }

    public function test_the_product_goes_back_to_the_version_before_the_deleted_one(): void
    {
        $product = Product::factory()->create(['version' => 'v2', 'github_repository' => '']);
        $old = $this->version('v1.zip', $product, 'v1');
        $new = $this->version('v2.zip', $product, 'v2');

        $new->delete();
        $this->assertSame('v1', $product->fresh()->version);

        $old->delete();
        $this->assertSame('', $product->fresh()->version);
    }

    public function test_the_confirm_window_tells_what_deleting_means(): void
    {
        $version = $this->version('shared.zip', version: 'v7');
        $own = $this->version('own.zip', $version->product, 'v8');
        $other = $this->version('shared.zip');
        Installation::forceCreate(['product_id' => $version->product_id, 'license_code' => 'RELEASEFILES0001', 'installation_domain' => 'a.example.com', 'installation_ip' => '10.0.0.1', 'installation_date' => now(), 'installation_status' => 1, 'version' => 'v7', 'user_id' => $this->user->id]);

        $this->postJson('/product/upload-delete-info', ['select' => [$version->id, $own->id]])->assertOk()->assertJsonPath('data', [
            'versions' => 2, 'sites' => 1, 'files_deleted' => 1, 'shared_with' => [$other->product->name],
        ]);
    }

    public function test_the_cleanup_deletes_only_old_zips_nothing_uses(): void
    {
        $this->version('used.zip');
        foreach (['left-over.zip', 'just-uploaded.zip', 'notes.txt'] as $name) {
            $this->disk->put('products/'.$name, 'zip');
        }
        foreach (['used.zip', 'left-over.zip', 'notes.txt'] as $name) {
            touch($this->disk->path('products/'.$name), now()->subDays(2)->getTimestamp());
        }

        Condition::updateOrCreate(['job' => 'releaseFilesCleanup'], ['days' => 7]);
        $this->artisan('release-files:cleanup')->assertSuccessful();
        $this->disk->assertExists('products/left-over.zip'); // two days old, kept for seven

        Condition::saveDays('releaseFilesCleanup', 0); // never less than a day
        $this->artisan('release-files:cleanup --list')->assertSuccessful();
        $this->disk->assertExists('products/left-over.zip');

        $this->artisan('release-files:cleanup')->assertSuccessful();
        $this->disk->assertMissing('products/left-over.zip');
        $this->disk->assertExists(['products/used.zip', 'products/just-uploaded.zip', 'products/notes.txt']);
    }

    public function test_the_cleanup_task_starts_switched_off(): void
    {
        Condition::where('job', 'releaseFilesCleanup')->delete();
        (new \Database\Seeders\v4_0_2_8_RC_1\DatabaseSeeder)->seedReleaseFilesTask();

        $this->assertFalse(Condition::isActive('releaseFilesCleanup'));
        $this->assertSame(1, Condition::dayCount('releaseFilesCleanup'));
    }

    private function version(string $file, ?Product $product = null, string $version = 'v1'): ProductUpload
    {
        $this->disk->put('products/'.$file, 'zip');

        return ProductUpload::factory()->create(['product_id' => $product->id ?? Product::factory()->create(['file' => ''])->id, 'file' => $file, 'version' => $version]);
    }
}
