<?php

namespace App\Jobs;

use App\Models\ImportRun;
use App\Models\Song;
use App\Services\MetadataReader;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessSongJob implements ShouldQueue
{
    use Queueable;

    /**
     * The number of times the job may be attempted before being marked failed.
     */
    public int $tries = 3;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Song $song,
        public string $mp3Path,
        public ?string $lrcPath,
        public bool $deleteSource,
        public ?int $importRunId = null,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(MetadataReader $reader): void
    {
        if (! is_file($this->mp3Path)) {
            $this->recordSuccess();

            return;
        }

        $metadata = $reader->read($this->mp3Path);

        $filePath = $this->song->file_path;

        if ($filePath === null) {
            $filePath = "songs/{$this->song->id}.mp3";
            Storage::disk('b2')->put($filePath, fopen($this->mp3Path, 'rb'));
        }

        $lyricsPath = $this->song->lyrics_path;

        if ($this->lrcPath !== null && $lyricsPath === null) {
            $lyricsPath = "songs/{$this->song->id}.lrc";
            Storage::disk('b2')->put($lyricsPath, fopen($this->lrcPath, 'rb'));
        }

        $this->song->forceFill([
            'title' => $metadata['title'] ?? $this->song->title,
            'track_number' => $metadata['track_number'] ?? $this->song->track_number,
            'disc_number' => $metadata['disc_number'] ?? $this->song->disc_number,
            'duration' => $metadata['duration'] ?? $this->song->duration,
            'genre' => $metadata['genre'] ?? $this->song->genre,
            'file_path' => $filePath,
            'lyrics_path' => $lyricsPath,
        ])->save();

        if ($metadata['year'] !== null) {
            $this->song->album()->whereNull('year')->update(['year' => $metadata['year']]);
        }

        if ($this->deleteSource) {
            @unlink($this->mp3Path);

            if ($this->lrcPath !== null) {
                @unlink($this->lrcPath);
            }
        }

        $this->recordSuccess();
    }

    /**
     * Handle a job failure after all attempts have been exhausted.
     */
    public function failed(Throwable $exception): void
    {
        $this->importRun()?->recordFailure($this->song->id);
    }

    private function recordSuccess(): void
    {
        if ($this->importRunId !== null) {
            ImportRun::incrementProgress($this->importRunId, 1, $this->song->lyrics_path !== null ? 1 : 0);
        }
    }

    private function importRun(): ?ImportRun
    {
        if ($this->importRunId === null) {
            return null;
        }

        return ImportRun::query()->find($this->importRunId);
    }
}
