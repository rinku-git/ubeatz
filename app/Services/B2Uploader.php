<?php

namespace App\Services;

use GuzzleHttp\Promise\Utils;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class B2Uploader
{
    /**
     * Upload local files to the B2 bucket, in parallel when the real S3 disk is in use.
     *
     * @param  array<string, string>  $files  object key => local file path
     * @return array<string, Throwable> upload errors keyed by object key
     */
    public function uploadMany(array $files): array
    {
        if ($files === []) {
            return [];
        }

        $disk = Storage::disk('b2');

        if (! $disk instanceof AwsS3V3Adapter) {
            return $this->uploadSequentially($disk, $files);
        }

        return $this->uploadConcurrently($disk, $files);
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, Throwable>
     */
    private function uploadConcurrently(AwsS3V3Adapter $disk, array $files): array
    {
        $client = $disk->getClient();
        $bucket = (string) config('filesystems.disks.b2.bucket');
        $root = trim((string) config('filesystems.disks.b2.root'), '/');

        $errors = [];
        $handles = [];
        $promises = [];

        foreach ($files as $key => $path) {
            $handle = @fopen($path, 'rb');

            if ($handle === false) {
                $errors[$key] = new RuntimeException("Unable to open file for upload: {$path}");

                continue;
            }

            $handles[$key] = $handle;

            $promises[$key] = $client->putObjectAsync([
                'Bucket' => $bucket,
                'Key' => $root === '' ? $key : "{$root}/{$key}",
                'Body' => $handle,
                'ContentType' => $this->contentType($key),
            ]);
        }

        $results = Utils::settle($promises)->wait();

        foreach ($handles as $handle) {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        foreach ($results as $key => $result) {
            if ($result['state'] !== 'rejected') {
                continue;
            }

            $reason = $result['reason'];

            $errors[$key] = $reason instanceof Throwable ? $reason : new RuntimeException((string) $reason);
        }

        return $errors;
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, Throwable>
     */
    private function uploadSequentially(FilesystemAdapter $disk, array $files): array
    {
        $errors = [];

        foreach ($files as $key => $path) {
            $handle = @fopen($path, 'rb');

            if ($handle === false) {
                $errors[$key] = new RuntimeException("Unable to open file for upload: {$path}");

                continue;
            }

            try {
                if ($disk->put($key, $handle) === false) {
                    $errors[$key] = new RuntimeException("Unable to upload file: {$key}");
                }
            } catch (Throwable $e) {
                $errors[$key] = $e;
            }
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
