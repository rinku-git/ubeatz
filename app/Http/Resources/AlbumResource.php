<?php

namespace App\Http\Resources;

use App\Services\SignedUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AlbumResource extends JsonResource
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
            'title' => $this->title,
            'slug' => $this->slug,
            'year' => $this->year,
            'cover_url' => SignedUrl::make($this->cover_path),
            'artist' => $this->whenLoaded('artist', fn () => new ArtistResource($this->artist)),
            'songs_count' => $this->whenCounted('songs'),
            'songs' => SongResource::collection($this->whenLoaded('songs')),
        ];
    }
}
