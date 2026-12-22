<?php

namespace App\Services;

use Aws\CommandPool;
use Closure;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class B2Uploader
{
    /**
     * Upload local files to the B2 bucket using a sliding window of concurrent
     * requests when the real S3 disk is in use.
     *
     * @param  array<string, string>  $files  object key => local file path
     * @param  (Closure(string, ?Throwable): void)|null  $onSettled  called as each file finishes
     * @return array<string, Throwable> upload errors keyed by object key
     */
    public function uploadMany(array $files, ?Closure $onSettled = null): array
    {
        if ($files === []) {
            return [];
        }

        $disk = Storage::disk('b2');

        if (! $disk instanceof AwsS3V3Adapter) {
            return $this->uploadSequentially($disk, $files, $onSettled);
        }

        return $this->uploadConcurrently($disk, $files, $onSettled);
    }

    /**
     * @param  array<string, string>  $files
     * @param  (Closure(string, ?Throwable): void)|null  $onSettled
     * @return array<string, Throwable>
     */
    private function uploadConcurrently(AwsS3V3Adapter $disk, array $files, ?Closure $onSettled): array
    {
        $client = $disk->getClient();
        $bucket = (string) config('filesystems.disks.b2.bucket');
        $root = trim((string) config('filesystems.disks.b2.root'), '/');

        $errors = [];
        $handles = [];
        $commands = [];

        foreach ($files as $key => $path) {
            $handle = @fopen($path, 'rb');

            if ($handle === false) {
                $error = new RuntimeException("Unable to open file for upload: {$path}");
                $errors[$key] = $error;
                $onSettled?->call($this, $key, $error);

                continue;
            }

            $handles[$key] = $handle;

            $commands[$key] = $client->getCommand('PutObject', [
                'Bucket' => $bucket,
                'Key' => $root === '' ? $key : "{$root}/{$key}",
                'Body' => $handle,
                'ContentType' => $this->contentType($key),
            ]);
        }

        if ($commands === []) {
            return $errors;
        }

        $pool = new CommandPool($client, $commands, [
            'concurrency' => max(1, (int) config('ubeatz.import.concurrency', 8)),
            'preserve_iterator_keys' => true,
            'fulfilled' => function (mixed $result, string $key) use ($onSettled): void {
                $onSettled?->call($this, $key, null);
            },
            'rejected' => function (mixed $reason, string $key) use (&$errors, $onSettled): void {
                $error = $reason instanceof Throwable ? $reason : new RuntimeException((string) $reason);
                $errors[$key] = $error;
                $onSettled?->call($this, $key, $error);
            },
        ]);

        try {
            $pool->promise()->wait();
        } finally {
            foreach ($handles as $handle) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, string>  $files
     * @param  (Closure(string, ?Throwable): void)|null  $onSettled
     * @return array<string, Throwable>
     */
    private function uploadSequentially(FilesystemAdapter $disk, array $files, ?Closure $onSettled): array
    {
        $errors = [];

        foreach ($files as $key => $path) {
            $handle = @fopen($path, 'rb');

            if ($handle === false) {
                $error = new RuntimeException("Unable to open file for upload: {$path}");
                $errors[$key] = $error;
                $onSettled?->call($this, $key, $error);

                continue;
            }

            try {
                if ($disk->put($key, $handle) === false) {
                    $errors[$key] = new RuntimeException("Unable to upload file: {$key}");
                }
            } catch (Throwable $e) {
                $errors[$key] = $e;
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }

            $onSettled?->call($this, $key, $errors[$key] ?? null);
        }

        return $errors;
    }

    private function contentType(string $key): string
    {
        return match (strtolower(pathinfo($key, PATHINFO_EXTENSION))) {
            'mp3' => 'audio/mpeg',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };
    }
}
