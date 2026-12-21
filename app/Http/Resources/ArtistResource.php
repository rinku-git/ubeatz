<?php

namespace App\Http\Resources;

use App\Services\SignedUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ArtistResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'image_url' => SignedUrl::make($this->image_path),
            'albums_count' => $this->whenCounted('albums'),
            'albums' => AlbumResource::collection($this->whenLoaded('albums')),
        ];
    }
}
