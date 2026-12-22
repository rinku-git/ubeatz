<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\Artist;
use App\Models\ImportRun;
use App\Models\Song;
use App\Services\B2Uploader;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class CatalogImportTest extends TestCase
{
    use RefreshDatabase;

    private string $library;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('b2');

        $this->library = sys_get_temp_dir().'/ubeatz-test-'.uniqid();
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->library);

        parent::tearDown();
    }

    public function test_imports_a_single_disc_album(): void
    {
        $this->putFile('Test Artist/Test Artist.jpg');
        $this->putFile('Test Artist/Test Album/cover.jpg');
        $this->putFile('Test Artist/Test Album/01 - Song One.mp3');
        $this->putFile('Test Artist/Test Album/01 - Song One.lrc');

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true])
            ->assertSuccessful();

        $artist = Artist::query()->where('name', 'Test Artist')->first();
        $this->assertNotNull($artist);
        $this->assertNotNull($artist->image_path);
        Storage::disk('b2')->assertExists($artist->image_path);

        $album = Album::query()->where('artist_id', $artist->id)->first();
        $this->assertNotNull($album);
        $this->assertSame('Test Album', $album->title);
        $this->assertNotNull($album->cover_path);
        Storage::disk('b2')->assertExists($album->cover_path);

        $song = Song::query()->where('album_id', $album->id)->first();
        $this->assertNotNull($song);
        $this->assertSame('Song One', $song->title);
        $this->assertSame(1, $song->track_number);
        $this->assertSame(1, $song->disc_number);
        $this->assertNotNull($song->file_path);
        $this->assertNotNull($song->lyrics_path);
        Storage::disk('b2')->assertExists($song->file_path);
        Storage::disk('b2')->assertExists($song->lyrics_path);
    }

    public function test_falls_back_to_folder_image_for_the_artist(): void
    {
        $this->putFile('Test Artist/folder.jpg');
        $this->putFile('Test Artist/Test Album/01 - Song One.mp3');

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true])
            ->assertSuccessful();

        $artist = Artist::query()->where('name', 'Test Artist')->first();

        $this->assertNotNull($artist);
        $this->assertNotNull($artist->image_path);
        Storage::disk('b2')->assertExists($artist->image_path);
    }

    public function test_ignores_unrelated_images_in_the_artist_folder(): void
    {
        $this->putFile('Test Artist/random-picture.jpg');
        $this->putFile('Test Artist/Test Album/01 - Song One.mp3');

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true])
            ->assertSuccessful();

        $artist = Artist::query()->where('name', 'Test Artist')->first();

        $this->assertNotNull($artist);
        $this->assertNull($artist->image_path);
    }

    public function test_imports_multi_disc_albums(): void
    {
        $this->putFile('Artist/folder.jpg');
        $this->putFile('Artist/Album/CD1/cover.jpg');
        $this->putFile('Artist/Album/CD1/01 - Track A.mp3');
        $this->putFile('Artist/Album/CD2/cover.jpg');
        $this->putFile('Artist/Album/CD2/01 - Track B.mp3');

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true])
            ->assertSuccessful();

        $album = Album::query()->where('title', 'Album')->first();
        $this->assertNotNull($album);
        $this->assertNotNull($album->cover_path);

        $songs = $album->songs()->orderBy('disc_number')->get();
        $this->assertCount(2, $songs);
        $this->assertSame(1, $songs[0]->disc_number);
        $this->assertSame('Track A', $songs[0]->title);
        $this->assertSame(2, $songs[1]->disc_number);
        $this->assertSame('Track B', $songs[1]->title);
    }

    public function test_import_is_idempotent(): void
    {
        $this->putFile('Artist/folder.jpg');
        $this->putFile('Artist/Album/cover.jpg');
        $this->putFile('Artist/Album/01 - Song.mp3');

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true]);
        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true]);

        $this->assertSame(1, Artist::query()->count());
        $this->assertSame(1, Album::query()->count());
        $this->assertSame(1, Song::query()->count());
    }

    public function test_delete_flag_removes_source_files(): void
    {
        $this->putFile('Artist/folder.jpg');
        $this->putFile('Artist/Album/cover.jpg');
        $this->putFile('Artist/Album/01 - Song.mp3');

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true, '--delete' => true])
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->library.'/Artist/folder.jpg');
        $this->assertFileDoesNotExist($this->library.'/Artist/Album/cover.jpg');
        $this->assertFileDoesNotExist($this->library.'/Artist/Album/01 - Song.mp3');
    }

    public function test_dry_run_does_not_create_records(): void
    {
        $this->putFile('Artist/folder.jpg');
        $this->putFile('Artist/Album/cover.jpg');
        $this->putFile('Artist/Album/01 - Song.mp3');

        $this->artisan('catalog:import', ['--path' => $this->library, '--dry-run' => true])
            ->expectsOutputToContain('1 artists, 1 albums, 1 songs')
            ->assertSuccessful();

        $this->assertSame(0, Artist::query()->count());
        $this->assertSame(0, Album::query()->count());
        $this->assertSame(0, Song::query()->count());
    }

    public function test_cover_upload_failures_do_not_block_the_import(): void
    {
        $this->putFile('Artist/folder.jpg');
        $this->putFile('Artist/Album/cover.jpg');
        $this->putFile('Artist/Album/01 - Song.mp3');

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
                    if (str_starts_with($key, 'albums/')) {
                        $failed[$key] = new RuntimeException('cover failed');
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

        $artist = Artist::query()->where('name', 'Artist')->firstOrFail();
        $album = Album::query()->where('artist_id', $artist->id)->firstOrFail();
        $song = Song::query()->where('album_id', $album->id)->firstOrFail();

        $this->assertNotNull($artist->image_path);
        $this->assertNull($album->cover_path);
        $this->assertNotNull($song->file_path);
        Storage::disk('b2')->assertExists($song->file_path);
    }

    public function test_imports_more_songs_than_one_insert_batch(): void
    {
        $this->putFile('Artist/Album/cover.jpg');

        for ($i = 1; $i <= 205; $i++) {
            $this->putFile(sprintf('Artist/Album/%03d - Song %d.mp3', $i, $i));
        }

        $this->artisan('catalog:import', ['--path' => $this->library, '--sync' => true])
            ->assertSuccessful();

        $this->assertSame(1, Album::query()->count());
        $this->assertSame(205, Song::query()->count());
        $this->assertSame(205, Song::query()->whereNotNull('file_path')->count());
        $this->assertSame(205, ImportRun::query()->first()->processed_songs);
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
