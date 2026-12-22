<?php

namespace Tests\Feature;

use App\Enums\ImportRunStatus;
use App\Jobs\ProcessSongJob;
use App\Models\ImportRun;
use App\Models\Song;
use App\Models\User;
use App\Services\B2Uploader;
use App\Services\ImportRunner;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ImportProgressTest extends TestCase
{
    use RefreshDatabase;

    private string $library;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('b2');

        $this->library = sys_get_temp_dir().'/ubeatz-progress-'.uniqid();
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->library);

        parent::tearDown();
    }

    public function test_a_sync_import_records_a_completed_run_with_counters(): void
    {
        $this->putFile('Artist/folder.jpg');
        $this->putFile('Artist/Album/cover.jpg');
        $this->putFile('Artist/Album/01 - Song.mp3');
        $this->putFile('Artist/Album/01 - Song.lrc');

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true])
            ->assertSuccessful();

        $run = ImportRun::query()->first();

        $this->assertNotNull($run);
        $this->assertSame(ImportRunStatus::Completed, $run->status);
        $this->assertSame(1, $run->total_songs);
        $this->assertSame(1, $run->processed_songs);
        $this->assertSame(0, $run->failed_songs);
        $this->assertSame(1, $run->lyrics_songs);
        $this->assertNotNull($run->finished_at);
    }

    public function test_a_second_import_of_an_uploaded_library_has_no_pending_songs(): void
    {
        $this->putFile('Artist/folder.jpg');
        $this->putFile('Artist/Album/01 - Song.mp3');

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true]);
        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true]);

        $runs = ImportRun::query()->orderBy('id')->get();

        $this->assertCount(2, $runs);
        $this->assertSame(ImportRunStatus::Completed, $runs[1]->status);
        $this->assertSame(0, $runs[1]->total_songs);
    }

    public function test_import_is_blocked_while_another_run_is_active(): void
    {
        ImportRun::factory()->active()->create(['root' => $this->library]);

        $this->putFile('Artist/Album/01 - Song.mp3');

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true])
            ->expectsOutputToContain('en curso')
            ->assertFailed();
    }

    public function test_record_failure_marks_the_run_completed_with_failures(): void
    {
        $run = ImportRun::factory()->create([
            'status' => ImportRunStatus::Running,
            'total_songs' => 2,
            'processed_songs' => 0,
            'finished_at' => null,
        ]);

        $run->recordSuccess(false);
        $run->recordFailure(42);

        $run = $run->fresh();

        $this->assertSame(ImportRunStatus::Completed, $run->status);
        $this->assertSame(1, $run->processed_songs);
        $this->assertSame(1, $run->failed_songs);
        $this->assertSame([42], $run->failed_song_ids);
        $this->assertNotNull($run->finished_at);
    }

    public function test_retry_failed_requeues_the_failed_songs(): void
    {
        $this->putFile('Artist/Album/01 - Song.mp3');

        $song = Song::factory()->create([
            'source_path' => 'Artist/Album/01 - Song.mp3',
            'file_path' => null,
        ]);

        ImportRun::factory()->create([
            'root' => $this->library,
            'status' => ImportRunStatus::Completed,
            'failed_song_ids' => [$song->id],
        ]);

        Queue::fake();

        $run = app(ImportRunner::class)->retryFailed();

        $this->assertNotNull($run);
        $this->assertSame(1, $run->total_songs);

        Queue::assertPushed(ProcessSongJob::class, 1);
    }

    public function test_import_page_shows_an_active_run(): void
    {
        ImportRun::factory()->active()->create([
            'root' => 'C:/somewhere',
            'total_songs' => 10,
            'processed_songs' => 3,
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->get('/admin/import-catalog')
            ->assertOk()
            ->assertSee('Importación en curso')
            ->assertSee('Últimas importaciones');
    }

    public function test_record_successes_updates_counters_and_completes_only_at_the_end(): void
    {
        $run = ImportRun::factory()->create([
            'status' => ImportRunStatus::Running,
            'total_songs' => 3,
            'processed_songs' => 0,
            'lyrics_songs' => 0,
            'finished_at' => null,
        ]);

        $run->recordSuccesses(2, 1);
        $run->refresh();

        $this->assertSame(ImportRunStatus::Running, $run->status);
        $this->assertSame(2, $run->processed_songs);
        $this->assertSame(1, $run->lyrics_songs);
        $this->assertNull($run->finished_at);

        $run->recordSuccesses(1, 1);
        $run->refresh();

        $this->assertSame(ImportRunStatus::Completed, $run->status);
        $this->assertSame(3, $run->processed_songs);
        $this->assertSame(2, $run->lyrics_songs);
        $this->assertNotNull($run->finished_at);
    }

    public function test_sync_import_processes_songs_in_batches(): void
    {
        config(['ubeatz.import.concurrency' => 1]);

        $this->putFile('Artist/folder.jpg');
        $this->putFile('Artist/Album/cover.jpg');

        for ($i = 1; $i <= 5; $i++) {
            $name = sprintf('%02d - Song %d', $i, $i);
            $this->putFile("Artist/Album/{$name}.mp3");

            if ($i % 2 === 0) {
                $this->putFile("Artist/Album/{$name}.lrc");
            }
        }

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true])
            ->assertSuccessful();

        $run = ImportRun::query()->first();

        $this->assertNotNull($run);
        $this->assertSame(ImportRunStatus::Completed, $run->status);
        $this->assertSame(5, $run->total_songs);
        $this->assertSame(5, $run->processed_songs);
        $this->assertSame(0, $run->failed_songs);
        $this->assertSame(2, $run->lyrics_songs);

        $songs = Song::query()->orderBy('id')->get();
        $this->assertCount(5, $songs);
        $this->assertSame(2, $songs->whereNotNull('lyrics_path')->count());

        foreach ($songs as $song) {
            $this->assertNotNull($song->file_path);
            Storage::disk('b2')->assertExists($song->file_path);
        }
    }

    public function test_sync_import_records_failed_uploads_without_blocking_the_batch(): void
    {
        $this->putFile('Artist/Album/01 - Song One.mp3');
        $this->putFile('Artist/Album/02 - Song Two.mp3');

        $this->app->instance(B2Uploader::class, new class extends B2Uploader
        {
            /**
             * @param  array<string, string>  $files
             * @param  (Closure(string, ?\Throwable): void)|null  $onSettled
             * @return array<string, \Throwable>
             */
            public function uploadMany(array $files, ?Closure $onSettled = null): array
            {
                $failed = [];

                foreach ($files as $key => $path) {
                    if (str_contains($path, 'Song One')) {
                        $failed[$key] = new RuntimeException('upload failed');
                    } else {
                        Storage::disk('b2')->put($key, fopen($path, 'rb'));
                    }

                    $onSettled?->call($this, $key, $failed[$key] ?? null);
                }

                return $failed;
            }
        });

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true])
            ->assertSuccessful();

        $run = ImportRun::query()->first();
        $failedSong = Song::query()->where('title', 'Song One')->firstOrFail();
        $uploadedSong = Song::query()->where('title', 'Song Two')->firstOrFail();

        $this->assertNotNull($run);
        $this->assertSame(ImportRunStatus::Completed, $run->status);
        $this->assertSame(1, $run->processed_songs);
        $this->assertSame(1, $run->failed_songs);
        $this->assertSame([$failedSong->id], $run->failed_song_ids);
        $this->assertNull($failedSong->file_path);
        $this->assertNotNull($uploadedSong->file_path);
        Storage::disk('b2')->assertExists($uploadedSong->file_path);
    }

    private function putFile(string $relative, string $contents = 'dummy file contents'): void
    {
        $path = $this->library.'/'.$relative;

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir.'/'.$item;
            is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }
}
