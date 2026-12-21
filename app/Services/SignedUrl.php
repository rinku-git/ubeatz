<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

class SignedUrl
{
    /**
     * Build a signed, temporary URL for a private object in Backblaze B2.
     */
    public static function make(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return Storage::disk('b2')->temporaryUrl(
            $path,
            now()->addMinutes((int) config('ubeatz.download.ttl', 60)),
        );
    }
}
