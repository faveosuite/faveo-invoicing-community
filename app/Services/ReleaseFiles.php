<?php

declare(strict_types=1);

namespace App\Services;

use App\Facades\Attach;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The uploaded release zips. One zip can serve many versions and products (a shared build), so a zip
 * is deleted only when no version and no product names it any more.
 */
class ReleaseFiles
{
    public const string FOLDER = 'products/';

    /** Deletes these zips once the current transaction is saved, except the ones still in use. */
    public function deleteUnused(?string ...$files): void
    {
        DB::afterCommit(function () use ($files): void {
            foreach (array_unique(array_filter($files)) as $file) {
                $this->delete($file);
            }
        });
    }

    /**
     * Zips in storage that nothing uses, uploaded more than $days ago. At least one day: a zip is
     * uploaded before its version is saved, so a new one looks unused for a while.
     *
     * @return array<string, int> file name => bytes
     */
    public function unused(int $days): array
    {
        $before = now()->subDays(max(1, $days))->getTimestamp();

        return collect(Attach::files(self::FOLDER))
            ->filter(fn (array $file, string $name): bool => str_ends_with(strtolower($name), '.zip')
                && $file['modified'] !== null && $file['modified'] < $before && ! self::inUse($name))
            ->map(fn (array $file): int => (int) $file['size'])
            ->all();
    }

    /** Deletes one zip unless something uses it. A storage problem is logged; the cleanup task tries again. */
    public function delete(string $file): bool
    {
        // ponytail: checked right before deleting, not locked; a build applied in that same instant could lose its zip
        if (! self::isFile($file) || self::inUse($file)) {
            return false;
        }

        try {
            if (! Attach::exists(self::FOLDER.$file) || ! Attach::delete(self::FOLDER.$file)) {
                return false;
            }
        } catch (Throwable $e) {
            \Logger::exception($e);

            return false;
        }
        Log::info('Release file deleted: no version uses it', ['file' => $file]);

        return true;
    }

    public static function inUse(string $file): bool
    {
        return ProductUpload::where('file', $file)->exists() || Product::where('file', $file)->exists();
    }

    /** Old rows hold '' or 'null' for no file; a name with a folder in it is not one of ours. */
    public static function isFile(?string $file): bool
    {
        return ! in_array($file, [null, '', 'null', '.', '..'], true) && ! str_contains($file, '/') && ! str_contains($file, '\\');
    }
}
