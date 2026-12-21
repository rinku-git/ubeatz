<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SongResource extends JsonResource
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
            'track_number' => $this->track_number,
            'disc_number' => $this->disc_number,
            'duration' => $this->duration,
            'genre' => $this->genre,
            'artist' => $this->whenLoaded('artist', fn () => new ArtistResource($this->artist)),
            'album' => $this->whenLoaded('album', fn () => new AlbumResource($this->album)),
        ];
    }
}
