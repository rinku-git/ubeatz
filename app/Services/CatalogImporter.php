<?php

namespace App\Services;

use App\Jobs\ProcessSongJob;
use App\Models\Album;
use App\Models\Artist;
use App\Models\Song;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CatalogImporter
{
    /**
     * Import the music library under the given root directory.
     *
     * @return array{artists: int, albums: int, songs: int, uploads: int}
     */
    public function run(string $root, bool $delete, bool $sync = false): array
    {
        $root = rtrim($root, '/\\');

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

        return [
            'artists' => $artists,
            'albums' => $albums,
            'songs' => $songs,
            'uploads' => $uploads,
        ];
    }

    /**
     * Count what would be imported without touching the database or storage.
     *
     * @return array{artists: int, albums: int, songs: int, lyrics: int}
     */
    public function preview(string $root): array
    {
        $root = rtrim($root, '/\\');

        $artists = $albums = $songs = $lyrics = 0;

        foreach ($this->childDirectories($root) as $artistDir) {
            $artists++;

            foreach ($this->childDirectories($artistDir) as $albumDir) {
                $albums++;

                foreach ($this->songFiles($albumDir) as $mp3Paths) {
                    foreach ($mp3Paths as $mp3) {
                        $songs++;

                        if ($this->lyricsPathFor($mp3) !== null) {
                            $lyrics++;
                        }
                    }
                }
            }
        }

        return [
            'artists' => $artists,
            'albums' => $albums,
            'songs' => $songs,
            'lyrics' => $lyrics,
        ];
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
            return null;
        }

        return Artist::query()->firstOrCreate(['slug' => $slug], ['name' => $name]);
    }

    private function findOrCreateAlbum(Artist $artist, string $albumDir): ?Album
    {
        $title = basename($albumDir);
        $slug = Str::slug($title);

        if ($slug === '') {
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
        $image = $this->artistImagePath($artistDir);

        if ($artist->image_path !== null || $image === null) {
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

    /**
     * Find the artist picture: deemix names it after the artist (`Anuel AA.jpg`),
     * but a `folder.jpg` is also accepted as a fallback.
     */
    private function artistImagePath(string $artistDir): ?string
    {
        $artistName = mb_strtolower(basename($artistDir));
        $extensions = ['jpg', 'jpeg', 'png', 'webp'];

        $files = glob($artistDir.'/*');

        if ($files === false) {
            return null;
        }

        $fallback = null;

        foreach ($files as $file) {
            if (! is_file($file)) {
                continue;
            }

            $base = pathinfo($file, PATHINFO_FILENAME);
            $extension = mb_strtolower(pathinfo($file, PATHINFO_EXTENSION));

            if (! in_array($extension, $extensions, true)) {
                continue;
            }

            if (mb_strtolower($base) === $artistName) {
                return $file;
            }

            if (mb_strtolower($base) === 'folder') {
                $fallback = $file;
            }
        }

        return $fallback;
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
}
