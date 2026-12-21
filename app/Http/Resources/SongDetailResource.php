<?php

namespace App\Http\Resources;

use App\Services\SignedUrl;
use Illuminate\Http\Request;

class SongDetailResource extends SongResource
{
    /**
     * Transform the resource into an array, including the signed download URLs.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'download_url' => SignedUrl::make($this->file_path),
            'lyrics_url' => SignedUrl::make($this->lyrics_path),
        ]);
    }
}
