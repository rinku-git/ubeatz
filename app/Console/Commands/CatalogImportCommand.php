<?php

namespace App\Console\Commands;

use App\Jobs\ProcessSongJob;
use App\Models\Album;
use App\Models\Artist;
use App\Models\Song;
use App\Services\MetadataReader;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

#[Signature('catalog:import
    {--path= : Root directory of the music library}
    {--dry-run : Report what would be imported without uploading or deleting anything}
    {--delete : Delete local source files after a successful upload}
    {--sync : Run upload jobs inline instead of dispatching to the queue}')]
#[Description('Import the local music library into the catalog and upload files to Backblaze B2')]
class CatalogImportCommand extends Command
{
    public function handle(): int
    {
        $root = $this->option('path') ?: config('ubeatz.library.path');

        if (blank($root) || ! is_dir($root)) {
            $this->error('Library path not found: '.($root ?: '(empty)'));

            return self::FAILURE;
        }

        $root = rtrim((string) $root, '/\\');

        $delete = (bool) $this->option('delete');
        $sync = (bool) $this->option('sync');

        if ($this->option('dry-run')) {
            $this->reportDryRun($root);

            return self::SUCCESS;
        }

        $artists = $albums = $songs = $uploads = 0;

        foreach ($this->childDirectories($root) as $artistDir) {
            $artist = $this->findOrCreateArtist($artistDir);

            if ($artist === null) {
                continue;
            }

            $artists++;

            if ($this->uploadArtistImage($artist, $artistDir, $delete)) {
                $uploads++;
            }

            foreach ($this->childDirectories($artistDir) as $albumDir) {
                $album = $this->findOrCreateAlbum($artist, $albumDir);

                if ($album === null) {
                    continue;
                }

                $albums++;

                if ($this->uploadAlbumCover($album, $albumDir, $delete)) {
                    $uploads++;
                }

                foreach ($this->songFiles($albumDir) as $discNumber => $mp3Paths) {
                    foreach ($mp3Paths as $mp3Path) {
                        $song = $this->findOrCreateSong($artist, $album, $root, $mp3Path, $discNumber);

                        if ($song === null) {
                            continue;
                        }

                        $songs++;

                        if ($song->file_path !== null) {
                            continue;
                        }

                        $job = new ProcessSongJob($song, $mp3Path, $this->lyricsPathFor($mp3Path), $delete);

                        if ($sync) {
                            $job->handle(app(MetadataReader::class));
                        } else {
                            dispatch($job);
                        }
                    }
                }
            }
        }

        $this->info("Import finished: {$artists} artists, {$albums} albums, {$songs} songs queued.");

        if (! $sync && $songs > 0) {
            $this->warn('Song processing is queued. Run `php artisan queue:work` to process the jobs.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, string>
     */
    private function childDirectories(string $dir): array
    {
        $directories = glob($dir.'/*', GLOB_ONLYDIR);

        return $directories === false ? [] : $directories;
    }

    /**
     * Map disc number to the directory that holds its tracks.
     *
     * @return array<int, string>
     */
    private function discFolders(string $albumDir): array
    {
        $discs = [];

        foreach ($this->childDirectories($albumDir) as $dir) {
            if (preg_match('/^cd\s*(\d+)$/i', basename($dir), $matches) === 1) {
                $discs[(int) $matches[1]] = $dir;
            }
        }

        return $discs;
    }

    /**
     * Map disc number to the list of mp3 files within an album directory.
     *
     * @return array<int, array<int, string>>
     */
    private function songFiles(string $albumDir): array
    {
        $discs = $this->discFolders($albumDir);

        if ($discs === []) {
            $discs = [1 => $albumDir];
        }

        ksort($discs);

        $result = [];

        foreach ($discs as $discNumber => $dir) {
            $mp3s = glob($dir.'/*.mp3');
            $result[$discNumber] = $mp3s === false ? [] : $mp3s;
        }

        return $result;
    }

    private function findOrCreateArtist(string $artistDir): ?Artist
    {
        $name = basename($artistDir);
        $slug = Str::slug($name);

        if ($slug === '') {
            $this->warn("Skipping artist with empty slug: {$name}");

            return null;
        }

        return Artist::query()->firstOrCreate(['slug' => $slug], ['name' => $name]);
    }

    private function findOrCreateAlbum(Artist $artist, string $albumDir): ?Album
    {
        $title = basename($albumDir);
        $slug = Str::slug($title);

        if ($slug === '') {
            $this->warn("Skipping album with empty slug: {$title}");

            return null;
        }

        return Album::query()->firstOrCreate(
            ['artist_id' => $artist->id, 'slug' => $slug],
            ['title' => $title],
        );
    }

    private function findOrCreateSong(Artist $artist, Album $album, string $root, string $mp3Path, int $discNumber): ?Song
    {
        [$trackNumber, $title] = $this->parseTrackFilename(basename($mp3Path));
        $sourcePath = $this->relativePath($root, $mp3Path);

        return Song::query()->firstOrCreate(
            ['source_path' => $sourcePath],
            [
                'album_id' => $album->id,
                'artist_id' => $artist->id,
                'title' => $title,
                'track_number' => $trackNumber,
                'disc_number' => $discNumber,
            ],
        );
    }

    private function uploadArtistImage(Artist $artist, string $artistDir, bool $delete): bool
    {
        $image = $artistDir.'/folder.jpg';

        if ($artist->image_path !== null || ! is_file($image)) {
            return false;
        }

        $key = "artists/{$artist->id}/image.jpg";
        Storage::disk('b2')->put($key, fopen($image, 'rb'));
        $artist->update(['image_path' => $key]);

        if ($delete) {
            @unlink($image);
        }

        return true;
    }

    private function uploadAlbumCover(Album $album, string $albumDir, bool $delete): bool
    {
        $cover = $this->albumCoverPath($albumDir);

        if ($album->cover_path !== null || $cover === null) {
            return false;
        }

        $key = "albums/{$album->id}/cover.jpg";
        Storage::disk('b2')->put($key, fopen($cover, 'rb'));
        $album->update(['cover_path' => $key]);

        if ($delete) {
            @unlink($cover);
        }

        return true;
    }

    private function albumCoverPath(string $albumDir): ?string
    {
        $direct = $albumDir.'/cover.jpg';

        if (is_file($direct)) {
            return $direct;
        }

        $discs = $this->discFolders($albumDir);

        if ($discs !== []) {
            ksort($discs);
            $cover = reset($discs).'/cover.jpg';

            if (is_file($cover)) {
                return $cover;
            }
        }

        return null;
    }

    private function lyricsPathFor(string $mp3Path): ?string
    {
        $lrc = preg_replace('/\.mp3$/i', '.lrc', $mp3Path);

        return is_file($lrc) ? $lrc : null;
    }

    /**
     * @return array{0: ?int, 1: string}
     */
    private function parseTrackFilename(string $filename): array
    {
        $base = pathinfo($filename, PATHINFO_FILENAME);

        if (preg_match('/^(\d+)\s*[-.]\s*(.+)$/', $base, $matches) === 1) {
            return [(int) $matches[1], trim($matches[2])];
        }

        return [null, trim($base)];
    }

    private function relativePath(string $root, string $path): string
    {
        $relative = substr($path, strlen($root));

        return ltrim(str_replace('\\', '/', $relative), '/');
    }

    private function reportDryRun(string $root): void
    {
        $artists = $albums = $songs = $lyrics = 0;

        foreach ($this->childDirectories($root) as $artistDir) {
            $artists++;

            foreach ($this->childDirectories($artistDir) as $albumDir) {
                $albums++;

                foreach ($this->songFiles($albumDir) as $mp3s) {
                    foreach ($mp3s as $mp3) {
                        $songs++;

                        if ($this->lyricsPathFor($mp3) !== null) {
                            $lyrics++;
                        }
                    }
                }
            }
        }

        $this->info("Dry run: {$artists} artists, {$albums} albums, {$songs} songs ({$lyrics} with lyrics) would be imported.");
    }
}
