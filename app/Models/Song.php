<?php

namespace App\Models;

use Database\Factories\SongFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['album_id', 'artist_id', 'title', 'track_number', 'disc_number', 'duration', 'genre', 'source_path', 'file_path', 'lyrics_path'])]
class Song extends Model
{
    /** @use HasFactory<SongFactory> */
    use HasFactory;

    public function album(): BelongsTo
    {
        return $this->belongsTo(Album::class);
    }

    public function artist(): BelongsTo
    {
        return $this->belongsTo(Artist::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'track_number' => 'integer',
            'disc_number' => 'integer',
            'duration' => 'integer',
        ];
    }
}
