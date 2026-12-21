<?php

namespace App\Jobs;

use App\Models\Song;
use App\Services\MetadataReader;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

class ProcessSongJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Song $song,
        public string $mp3Path,
        public ?string $lrcPath,
        public bool $deleteSource,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(MetadataReader $reader): void
    {
        if (! is_file($this->mp3Path)) {
            return;
        }

        $metadata = $reader->read($this->mp3Path);

        $this->song->forceFill([
            'title' => $metadata['title'] ?? $this->song->title,
            'track_number' => $metadata['track_number'] ?? $this->song->track_number,
            'disc_number' => $metadata['disc_number'] ?? $this->song->disc_number,
            'duration' => $metadata['duration'] ?? $this->song->duration,
            'genre' => $metadata['genre'] ?? $this->song->genre,
        ])->save();

        if ($metadata['year'] !== null) {
            $this->song->album()->whereNull('year')->update(['year' => $metadata['year']]);
        }

        if ($this->song->file_path === null) {
            $key = "songs/{$this->song->id}.mp3";
            Storage::disk('b2')->put($key, fopen($this->mp3Path, 'rb'));
            $this->song->update(['file_path' => $key]);
        }

        if ($this->lrcPath !== null && $this->song->lyrics_path === null) {
            $key = "songs/{$this->song->id}.lrc";
            Storage::disk('b2')->put($key, fopen($this->lrcPath, 'rb'));
            $this->song->update(['lyrics_path' => $key]);
        }

        if ($this->deleteSource) {
            @unlink($this->mp3Path);

            if ($this->lrcPath !== null) {
                @unlink($this->lrcPath);
            }
        }
    }
}
