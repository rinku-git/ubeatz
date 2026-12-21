<?php

namespace App\Services;

use App\Enums\ImportRunStatus;
use App\Jobs\ImportCatalogJob;
use App\Jobs\ProcessSongJob;
use App\Models\ImportRun;
use App\Models\Song;
use App\Models\User;
use Closure;
use RuntimeException;
use Throwable;

class ImportRunner
{
    public function __construct(
        private CatalogImporter $importer,
        private MetadataReader $reader,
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
     * Process the pending songs inline, updating the run's progress counters.
     *
     * @param  array<int, array{song: Song, mp3: string, lrc: ?string}>  $pending
     */
    public function processSync(ImportRun $run, array $pending, ?Closure $onProgress = null): void
    {
        foreach ($pending as $index => $item) {
            $job = new ProcessSongJob($item['song'], $item['mp3'], $item['lrc'], $run->delete_source, $run->id);

            try {
                $job->handle($this->reader);
            } catch (Throwable) {
                $run->recordFailure($item['song']->id);
            }

            $onProgress?->call($this, $index + 1);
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
