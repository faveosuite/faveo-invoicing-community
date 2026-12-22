<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Model\Mailjob\Condition;
use App\Services\ReleaseFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

class CleanupReleaseFiles extends Command
{
    protected $signature = 'release-files:cleanup {--list : Only show the files, delete nothing}';

    protected $description = 'Delete uploaded release files that no version uses';

    public function handle(ReleaseFiles $files): int
    {
        $unused = $files->unused(Condition::dayCount('releaseFilesCleanup') ?? 1);
        if ($this->option('list')) {
            $this->table(['File', 'Size'], array_map(fn (string $name, int $size): array => [$name, Number::fileSize($size)], array_keys($unused), $unused));
            $this->info(count($unused).' unused files, '.Number::fileSize(array_sum($unused)));

            return self::SUCCESS;
        }

        $deleted = array_filter($unused, $files->delete(...), ARRAY_FILTER_USE_KEY);
        $this->info(count($deleted).' of '.count($unused).' unused files deleted, '.Number::fileSize(array_sum($deleted)));

        return count($deleted) === count($unused) ? self::SUCCESS : self::FAILURE;
    }
}
