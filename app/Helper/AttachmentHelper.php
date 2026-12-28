<?php

namespace App\Helper;

use App\FileSystemSettings;
use Exception;
use GuzzleHttp\Psr7\StreamWrapper;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use League\Flysystem\FileAttributes;
use RuntimeException;
use Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentHelper
{
    public function put(string $directory, UploadedFile $contents, ?string $disk = null, mixed $uniqueFilename = null, string $visibility = 'private'): string|false
    {
        $adapter = $this->getStorageAdapter($disk);

        if (isS3Enabled()) {
            $visibility = 'private';
        }

        $fileUniqueName = $uniqueFilename
            ? $this->createFilename($contents)
            : $contents->getClientOriginalName();

        $sanitizedFileName = Str::ascii($fileUniqueName);

        $fileUniqueName = $sanitizedFileName ?: $fileUniqueName;

        return $adapter->putFileAs($directory, $contents, $fileUniqueName, ['visibility' => $visibility]);
    }

    public function delete(string $path, ?string $disk = null): bool
    {
        return $this->getStorageAdapter($disk)->delete($path);
    }

    public function deleteDirectory(string $path, ?string $disk = null): bool
    {
        return $this->getStorageAdapter($disk)->deleteDirectory($path);
    }

    public function download(string $path, ?string $disk = null): RedirectResponse|StreamedResponse
    {
        $adapter = $this->getStorageAdapter($disk);

        $filename = Str::ascii(basename($path)) ?: basename($path);

        if (isS3Enabled()) {
            return redirect($adapter->temporaryUrl($path, now()->addHour()));
        }

        return $adapter->download($path, $filename);
    }

    /**
     * The file as a readable stream starting at byte $from. On S3 that is one ranged request
     * that gives up after 30 seconds without data, so a reader can reopen it where it stopped.
     *
     * @return resource
     */
    public function openStream(string $path, int $from = 0, ?string $disk = null): mixed
    {
        $adapter = $this->getStorageAdapter($disk);

        if ($adapter instanceof AwsS3V3Adapter) {
            $object = $adapter->getClient()->getObject([
                'Bucket' => $adapter->getConfig()['bucket'],
                'Key' => $adapter->path($path),
                'Range' => 'bytes='.$from.'-',
                '@http' => ['stream' => true, 'read_timeout' => 30],
            ]);

            return StreamWrapper::getResource($object['Body']);
        }

        $stream = $adapter->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException("Unable to read {$path}");
        }

        if ($from > 0 && fseek($stream, $from) !== 0) {
            // Not seekable: read past the start instead.
            $left = $from;
            while ($left > 0 && ! feof($stream)) {
                $left -= strlen((string) fread($stream, min($left, 1048576)));
            }
        }

        return $stream;
    }

    /**
     * The files directly in a folder. One listing call, also on S3.
     *
     * @return array<string, array{size: int|null, modified: int|null}> by file name
     */
    public function files(string $directory, ?string $disk = null): array
    {
        $adapter = $this->getStorageAdapter($disk);
        $files = [];
        foreach ($adapter instanceof FilesystemAdapter ? $adapter->getDriver()->listContents($directory, false) : [] as $item) {
            if ($item instanceof FileAttributes) {
                $files[basename($item->path())] = ['size' => $item->fileSize(), 'modified' => $item->lastModified()];
            }
        }

        return $files;
    }

    public function size(string $path, ?string $disk = null): int
    {
        return $this->getStorageAdapter($disk)->size($path);
    }

    private function getStorageAdapter(?string $disk = null): Filesystem
    {
        $disk = $disk ?: FileSystemSettings::value('disk');

        if (! $disk) {
            throw new Exception(trans('message.attach_helper_no_default_disk'));
        }

        return Storage::disk($disk);
    }

    /**
     * Create unique filename for uploaded file.
     */
    public function createFilename(UploadedFile $file): string
    {
        $extension = $file->getClientOriginalExtension();
        $filename = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME); // Filename without extension

        $safeName = Str::slug($filename) ?: 'file';

        // Random suffix: time() is identical for files uploaded in the same second
        return $safeName.'_'.Str::random(16).'.'.$extension;
    }

    public function getUrlPath(string $path, ?string $disk = null): string
    {
        $adapter = $this->getStorageAdapter($disk);

        if (isS3Enabled()) {
            return asset('preview-file?path='.$path);
        }

        return asset($adapter->url($path));
    }

    public function exists(string $path, ?string $disk = null): bool
    {
        $adapter = $this->getStorageAdapter($disk);

        return $adapter->exists($path);
    }

    public function readStream(string $path, ?string $disk = null): mixed
    {
        $adapter = $this->getStorageAdapter($disk);

        return $adapter->readStream($path);
    }

    /**
     * get file meta data.
     *
     *
     * @return array<mixed>
     *
     * @throws Exception
     */
    public function getMetadata(string $path, ?string $disk = null): array
    {
        $disk = $this->getStorageAdapter($disk);

        return [
            'type' => $disk->mimeType($path),
            'path' => $path,
            'timestamp' => $disk->lastModified($path),
            'size' => $disk->size($path),
        ];
    }
}
