<?php

namespace App\Services;

use App\Enums\ImportRunStatus;
use App\Jobs\ImportCatalogJob;
use App\Jobs\ProcessSongJob;
use App\Models\ImportRun;
use App\Models\Song;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ImportRunner
{
    public function __construct(
        private CatalogImporter $importer,
        private MetadataReader $reader,
        private B2Uploader $uploader,
    ) {}

    /**
     * Start an import, either inline (sync) or dispatched to the queue.
     */
    public function start(string $root, bool $delete, bool $sync = false, ?User $user = null): ImportRun
    {
        $run = $this->createRun($root, $delete, $user);

        if ($sync) {
            $pending = $this->prepare($run);

            if ($run->status !== ImportRunStatus::Failed) {
                $this->processSync($run, $pending);
            }

            return $run->fresh();
        }

        ImportCatalogJob::dispatch($run->id);

        return $run->fresh();
    }

    /**
     * Whether another import is currently queued or running.
     */
    public function hasActiveRun(): bool
    {
        return ImportRun::query()->active()->exists();
    }

    /**
     * Create a new import run, guarding against concurrent imports.
     */
    public function createRun(string $root, bool $delete, ?User $user = null): ImportRun
    {
        if ($this->hasActiveRun()) {
            throw new RuntimeException('Ya hay una importación en curso.');
        }

        return ImportRun::query()->create([
            'status' => ImportRunStatus::Running,
            'root' => rtrim($root, '/\\'),
            'delete_source' => $delete,
            'triggered_by' => $user?->id,
            'started_at' => now(),
        ]);
    }

    /**
     * Scan the library for a run, store the pending total and return the pending
     * songs. Marks the run as failed if the scan throws.
     *
     * @return array<int, array{song: Song, mp3: string, lrc: ?string}>
     */
    public function prepare(ImportRun $run): array
    {
        $run->markRunning();

        try {
            $pending = $this->importer->scan($run->root, $run->delete_source);
        } catch (Throwable $e) {
            $run->markFailed($e->getMessage());

            return [];
        }

        $run->update(['total_songs' => count($pending)]);

        if ($pending === []) {
            $run->markCompleted();
        }

        return $pending;
    }

    /**
     * Process the pending songs inline: files are uploaded with a sliding window
     * of concurrent requests and the database is updated in flush batches.
     *
     * @param  array<int, array{song: Song, mp3: string, lrc: ?string}>  $pending
     */
    public function processSync(ImportRun $run, array $pending, ?Closure $onProgress = null): void
    {
        $concurrency = max(1, (int) config('ubeatz.import.concurrency', 8));
        $batchSize = max(1, $concurrency * 3);

        foreach (array_chunk($pending, $batchSize) as $chunk) {
            $this->processSyncChunk($run, $chunk, $onProgress);
        }
    }

    /**
     * @param  array<int, array{song: Song, mp3: string, lrc: ?string}>  $chunk
     */
    private function processSyncChunk(ImportRun $run, array $chunk, ?Closure $onProgress): void
    {
        $uploads = [];
        $items = [];
        $keyOwners = [];
        $remaining = [];
        $signaled = [];
        $progressed = 0;

        $signal = function (int $songId) use (&$signaled, &$progressed, $onProgress): void {
            if (isset($signaled[$songId])) {
                return;
            }

            $signaled[$songId] = true;
            $progressed++;
            $onProgress?->call($this, $progressed);
        };

        foreach ($chunk as $item) {
            $song = $item['song'];

            if (! is_file($item['mp3'])) {
                $items[$song->id] = ['song' => $song];
                $signal($song->id);

                continue;
            }

            $mp3Key = "songs/{$song->id}.mp3";
            $lrcKey = $item['lrc'] !== null && $song->lyrics_path === null ? "songs/{$song->id}.lrc" : null;

            $uploads[$mp3Key] = $item['mp3'];
            $keyOwners[$mp3Key] = $song->id;
            $remaining[$song->id] = 1;

            if ($lrcKey !== null) {
                $uploads[$lrcKey] = $item['lrc'];
                $keyOwners[$lrcKey] = $song->id;
                $remaining[$song->id]++;
            }

            $items[$song->id] = [
                'song' => $song,
                'mp3' => $item['mp3'],
                'lrc' => $item['lrc'],
                'mp3_key' => $mp3Key,
                'lrc_key' => $lrcKey,
                'metadata' => $this->reader->read($item['mp3']),
            ];
        }

        $errors = $this->uploader->uploadMany($uploads, function (string $key) use (&$remaining, $keyOwners, $signal): void {
            $songId = $keyOwners[$key] ?? null;

            if ($songId === null) {
                return;
            }

            $remaining[$songId]--;

            if ($remaining[$songId] <= 0) {
                $signal($songId);
            }
        });

        $now = now();
        $rows = [];
        $albumYears = [];
        $processed = 0;
        $withLyrics = 0;

        foreach ($items as $item) {
            $song = $item['song'];

            if (! isset($item['mp3_key'])) {
                $processed++;
                $withLyrics += $song->lyrics_path !== null ? 1 : 0;

                continue;
            }

            $failedUpload = isset($errors[$item['mp3_key']])
                || ($item['lrc_key'] !== null && isset($errors[$item['lrc_key']]));

            if ($failedUpload) {
                $run->recordFailure($song->id);

                continue;
            }

            $metadata = $item['metadata'];
            $lyricsPath = $song->lyrics_path ?? $item['lrc_key'];

            $rows[] = [
                'id' => $song->id,
                'album_id' => $song->album_id,
                'artist_id' => $song->artist_id,
                'source_path' => $song->source_path,
                'title' => $metadata['title'] ?? $song->title,
                'track_number' => $metadata['track_number'] ?? $song->track_number,
                'disc_number' => $metadata['disc_number'] ?? $song->disc_number,
                'duration' => $metadata['duration'] ?? $song->duration,
                'genre' => $metadata['genre'] ?? $song->genre,
                'file_path' => $item['mp3_key'],
                'lyrics_path' => $lyricsPath,
                'created_at' => $song->created_at ?? $now,
                'updated_at' => $now,
            ];

            if ($metadata['year'] !== null) {
                $albumYears[$song->album_id] = $metadata['year'];
            }

            if ($run->delete_source) {
                @unlink($item['mp3']);

                if ($item['lrc'] !== null) {
                    @unlink($item['lrc']);
                }
            }

            $processed++;
            $withLyrics += $lyricsPath !== null ? 1 : 0;
        }

        if ($rows !== []) {
            DB::table('songs')->upsert($rows, ['id'], [
                'title', 'track_number', 'disc_number', 'duration', 'genre', 'file_path', 'lyrics_path', 'updated_at',
            ]);
        }

        $this->updateAlbumYears($albumYears, $now);

        if ($processed > 0) {
            $run->recordSuccesses($processed, $withLyrics);
        }
    }

    /**
     * @param  array<int, int>  $albumYears  album id => year
     */
    private function updateAlbumYears(array $albumYears, CarbonInterface $now): void
    {
        if ($albumYears === []) {
            return;
        }

        $byYear = [];

        foreach ($albumYears as $albumId => $year) {
            $byYear[$year][] = $albumId;
        }

        foreach ($byYear as $year => $albumIds) {
            DB::table('albums')->whereIn('id', $albumIds)->whereNull('year')->update([
                'year' => $year,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Dispatch the pending songs to the queue (called from ImportCatalogJob).
     *
     * @param  array<int, array{song: Song, mp3: string, lrc: ?string}>  $pending
     */
    public function processQueued(ImportRun $run, array $pending): void
    {
        foreach ($pending as $item) {
            dispatch(new ProcessSongJob($item['song'], $item['mp3'], $item['lrc'], $run->delete_source, $run->id));
        }
    }

    /**
     * Run the queued import for a given run (called by ImportCatalogJob).
     */
    public function executeQueued(ImportRun $run): void
    {
        $pending = $this->prepare($run);

        if ($run->status !== ImportRunStatus::Failed) {
            $this->processQueued($run, $pending);
        }
    }

    /**
     * Re-enqueue the songs that failed in the most recent import that had errors.
     */
    public function retryFailed(?User $user = null): ?ImportRun
    {
        $last = ImportRun::query()->whereNotNull('failed_song_ids')->latest()->first();

        if ($last === null || $last->failed_song_ids === []) {
            return null;
        }

        $run = $this->createRun($last->root, $last->delete_source, $user);

        $pending = [];

        foreach (Song::query()->whereIn('id', $last->failed_song_ids)->whereNull('file_path')->get() as $song) {
            $mp3 = $run->root.'/'.$song->source_path;

            if (! is_file($mp3)) {
                continue;
            }

            $lrc = preg_replace('/\.mp3$/i', '.lrc', $mp3);
            $pending[] = [
                'song' => $song,
                'mp3' => $mp3,
                'lrc' => is_file($lrc) ? $lrc : null,
            ];
        }

        $run->update(['total_songs' => count($pending)]);

        if ($pending === []) {
            $run->markCompleted();

            return $run->fresh();
        }

        $this->processQueued($run, $pending);

        return $run->fresh();
    }
}
