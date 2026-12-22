<?php

namespace App\Models;

use App\Enums\ImportRunStatus;
use Database\Factories\ImportRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

#[Fillable(['status', 'root', 'delete_source', 'triggered_by', 'total_songs', 'processed_songs', 'failed_songs', 'lyrics_songs', 'failed_song_ids', 'error', 'started_at', 'finished_at'])]
class ImportRun extends Model
{
    /** @use HasFactory<ImportRunFactory> */
    use HasFactory;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [ImportRunStatus::Queued, ImportRunStatus::Running]);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [ImportRunStatus::Queued, ImportRunStatus::Running], true);
    }

    public function pendingCount(): int
    {
        return max(0, $this->total_songs - $this->processed_songs - $this->failed_songs);
    }

    public function progressPercent(): int
    {
        if ($this->total_songs <= 0) {
            return 0;
        }

        return (int) round((($this->processed_songs + $this->failed_songs) / $this->total_songs) * 100);
    }

    public function duration(): string
    {
        if ($this->started_at === null) {
            return '—';
        }

        return $this->started_at->diff($this->finished_at ?? now())->format('%H:%I:%S');
    }

    public function recordSuccess(bool $withLyrics): void
    {
        $this->recordSuccesses(1, $withLyrics ? 1 : 0);
    }

    public function recordSuccesses(int $processed, int $withLyrics = 0): void
    {
        static::incrementProgress($this->getKey(), $processed, $withLyrics);
    }

    /**
     * Atomically bump a run's counters in a single query and complete it once every
     * song has been processed or failed.
     */
    public static function incrementProgress(int $runId, int $processed = 1, int $lyrics = 0): void
    {
        $processed = max(0, $processed);
        $lyrics = max(0, $lyrics);

        if ($processed === 0 && $lyrics === 0) {
            return;
        }

        $completed = ImportRunStatus::Completed->value;
        $reachedCompletion = "total_songs > 0 AND processed_songs + failed_songs + {$processed} >= total_songs";

        DB::table('import_runs')->where('id', $runId)->update([
            'processed_songs' => DB::raw("processed_songs + {$processed}"),
            'lyrics_songs' => DB::raw("lyrics_songs + {$lyrics}"),
            'status' => DB::raw("CASE WHEN {$reachedCompletion} THEN '{$completed}' ELSE status END"),
            'finished_at' => DB::raw("CASE WHEN {$reachedCompletion} THEN CURRENT_TIMESTAMP ELSE finished_at END"),
            'updated_at' => now(),
        ]);
    }

    public function recordFailure(int $songId): void
    {
        DB::transaction(function () use ($songId): void {
            $run = static::query()->whereKey($this->getKey())->lockForUpdate()->first();

            if ($run === null) {
                return;
            }

            $run->failed_songs++;

            $failed = $run->failed_song_ids ?? [];
            $failed[] = $songId;
            $run->failed_song_ids = array_values(array_unique($failed));

            $run->touchCompletion();
            $run->save();
        });
    }

    public function markCompleted(): void
    {
        $this->update([
            'status' => ImportRunStatus::Completed,
            'finished_at' => now(),
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status' => ImportRunStatus::Failed,
            'error' => $error,
            'finished_at' => now(),
        ]);
    }

    public function markRunning(): void
    {
        $this->update([
            'status' => ImportRunStatus::Running,
            'started_at' => $this->started_at ?? now(),
            'error' => null,
            'finished_at' => null,
        ]);
    }

    private function touchCompletion(): void
    {
        if ($this->total_songs > 0 && $this->processed_songs + $this->failed_songs >= $this->total_songs) {
            $this->status = ImportRunStatus::Completed;
            $this->finished_at = now();
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ImportRunStatus::class,
            'delete_source' => 'boolean',
            'total_songs' => 'integer',
            'processed_songs' => 'integer',
            'failed_songs' => 'integer',
            'lyrics_songs' => 'integer',
            'failed_song_ids' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
