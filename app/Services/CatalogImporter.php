<?php

namespace App\Services;

use App\Models\Album;
use App\Models\Artist;
use App\Models\Song;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CatalogImporter
{
    public function __construct(
        private B2Uploader $uploader,
    ) {}

    /**
     * Scan the library under the given root directory: creates the artist, album
     * and song records, uploads artist pictures and album covers, and returns the
     * songs that still need their audio (and lyrics) uploaded to B2.
     *
     * The filesystem is discovered first; existing records are preloaded once,
     * missing artists, albums and songs are inserted in batches, and images are
     * uploaded concurrently, so the scan makes a handful of queries regardless
     * of library size.
     *
     * @return array<int, array{song: Song, mp3: string, lrc: ?string}>
     */
    public function scan(string $root, bool $delete): array
    {
        $root = rtrim($root, '/\\');

        [$artistDirs, $albumDirs, $songEntries] = $this->discover($root);

        $artists = Artist::query()->get()->keyBy('slug');
        $albums = Album::query()->get()->keyBy(fn (Album $album): string => $album->artist_id.'|'.$album->slug);
        $songs = Song::query()->get()->keyBy('source_path');

        $this->ensureArtists($artists, $artistDirs);
        $this->ensureAlbums($albums, $albumDirs, $artists);
        $this->uploadImages($artistDirs, $albumDirs, $artists, $albums, $delete);

        $pending = [];
        $newSongs = [];

        foreach ($songEntries as $entry) {
            $artist = $artists->get($entry['artist_slug']);
            $album = $artist !== null ? $albums->get($artist->id.'|'.$entry['album_slug']) : null;

            if ($artist === null || $album === null) {
                continue;
            }

            $song = $songs->get($entry['source_path']);

            if ($song === null) {
                $newSongs[] = [
                    'album_id' => $album->id,
                    'artist_id' => $artist->id,
                    'title' => $entry['title'],
                    'track_number' => $entry['track_number'],
                    'disc_number' => $entry['disc_number'],
                    'source_path' => $entry['source_path'],
                    'mp3' => $entry['mp3'],
                ];

                continue;
            }

            if ($song->file_path !== null) {
                continue;
            }

            $pending[] = [
                'song' => $song,
                'mp3' => $entry['mp3'],
                'lrc' => $this->lyricsPathFor($entry['mp3']),
            ];
        }

        return array_merge($pending, $this->insertMissingSongs($newSongs));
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

    /**
     * Walk the library tree and describe the artists, albums and songs found on disk.
     *
     * @return array{
     *     0: array<string, array{name: string, dirs: array<int, string>}>,
     *     1: array<string, array{artist_slug: string, slug: string, title: string, dirs: array<int, string>}>,
     *     2: array<int, array{artist_slug: string, album_slug: string, mp3: string, disc_number: int, track_number: ?int, title: string, source_path: string}>
     * }
     */
    private function discover(string $root): array
    {
        $artistDirs = [];
        $albumDirs = [];
        $songEntries = [];

        foreach ($this->childDirectories($root) as $artistDir) {
            $artistName = basename($artistDir);
            $artistSlug = Str::slug($artistName);

            if ($artistSlug === '') {
                continue;
            }

            $artistDirs[$artistSlug] ??= ['name' => $artistName, 'dirs' => []];
            $artistDirs[$artistSlug]['dirs'][] = $artistDir;

            foreach ($this->childDirectories($artistDir) as $albumDir) {
                $albumTitle = basename($albumDir);
                $albumSlug = Str::slug($albumTitle);

                if ($albumSlug === '') {
                    continue;
                }

                $albumKey = $artistSlug.'|'.$albumSlug;
                $albumDirs[$albumKey] ??= [
                    'artist_slug' => $artistSlug,
                    'slug' => $albumSlug,
                    'title' => $albumTitle,
                    'dirs' => [],
                ];
                $albumDirs[$albumKey]['dirs'][] = $albumDir;

                foreach ($this->songFiles($albumDir) as $discNumber => $mp3Paths) {
                    foreach ($mp3Paths as $mp3Path) {
                        [$trackNumber, $title] = $this->parseTrackFilename(basename($mp3Path));

                        $songEntries[] = [
                            'artist_slug' => $artistSlug,
                            'album_slug' => $albumSlug,
                            'mp3' => $mp3Path,
                            'disc_number' => $discNumber,
                            'track_number' => $trackNumber,
                            'title' => $title,
                            'source_path' => $this->relativePath($root, $mp3Path),
                        ];
                    }
                }
            }
        }

        return [$artistDirs, $albumDirs, $songEntries];
    }

    /**
     * @param  Collection<string, Artist>  $artists
     * @param  array<string, array{name: string, dirs: array<int, string>}>  $artistDirs
     */
    private function ensureArtists(Collection $artists, array $artistDirs): void
    {
        $missing = [];

        foreach ($artistDirs as $slug => $meta) {
            if (! $artists->has($slug)) {
                $missing[] = ['name' => $meta['name'], 'slug' => $slug];
            }
        }

        if ($missing === []) {
            return;
        }

        foreach (array_chunk($missing, 200) as $chunk) {
            $now = now();

            Artist::query()->insert(array_map(fn (array $item): array => [
                'name' => $item['name'],
                'slug' => $item['slug'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));

            $created = Artist::query()
                ->whereIn('slug', array_column($chunk, 'slug'))
                ->get();

            foreach ($created as $artist) {
                $artists->put($artist->slug, $artist);
            }
        }
    }

    /**
     * @param  Collection<string, Album>  $albums
     * @param  array<string, array{artist_slug: string, slug: string, title: string, dirs: array<int, string>}>  $albumDirs
     * @param  Collection<string, Artist>  $artists
     */
    private function ensureAlbums(Collection $albums, array $albumDirs, Collection $artists): void
    {
        $missing = [];

        foreach ($albumDirs as $meta) {
            $artist = $artists->get($meta['artist_slug']);

            if ($artist === null) {
                continue;
            }

            $key = $artist->id.'|'.$meta['slug'];

            if (! $albums->has($key)) {
                $missing[$key] = [
                    'artist_id' => $artist->id,
                    'slug' => $meta['slug'],
                    'title' => $meta['title'],
                ];
            }
        }

        if ($missing === []) {
            return;
        }

        foreach (array_chunk($missing, 200) as $chunk) {
            $now = now();

            Album::query()->insert(array_map(fn (array $item): array => [
                'artist_id' => $item['artist_id'],
                'slug' => $item['slug'],
                'title' => $item['title'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));

            $created = Album::query()
                ->whereIn('slug', array_column($chunk, 'slug'))
                ->get();

            foreach ($created as $album) {
                $key = $album->artist_id.'|'.$album->slug;

                if (isset($missing[$key])) {
                    $albums->put($key, $album);
                }
            }
        }
    }

    /**
     * Upload missing artist pictures and album covers concurrently and persist
     * their paths with batched upserts.
     *
     * @param  array<string, array{name: string, dirs: array<int, string>}>  $artistDirs
     * @param  array<string, array{artist_slug: string, slug: string, title: string, dirs: array<int, string>}>  $albumDirs
     * @param  Collection<string, Artist>  $artists
     * @param  Collection<string, Album>  $albums
     */
    private function uploadImages(array $artistDirs, array $albumDirs, Collection $artists, Collection $albums, bool $delete): void
    {
        $uploads = [];
        $owners = [];

        foreach ($artistDirs as $slug => $meta) {
            $artist = $artists->get($slug);

            if ($artist === null || $artist->image_path !== null) {
                continue;
            }

            $image = $this->firstPath($meta['dirs'], fn (string $dir): ?string => $this->artistImagePath($dir));

            if ($image === null) {
                continue;
            }

            $key = "artists/{$artist->id}/image.jpg";
            $uploads[$key] = $image;
            $owners[$key] = ['type' => 'artist', 'model' => $artist, 'source' => $image];
        }

        foreach ($albumDirs as $meta) {
            $artist = $artists->get($meta['artist_slug']);

            if ($artist === null) {
                continue;
            }

            $album = $albums->get($artist->id.'|'.$meta['slug']);

            if ($album === null || $album->cover_path !== null) {
                continue;
            }

            $cover = $this->firstPath($meta['dirs'], fn (string $dir): ?string => $this->albumCoverPath($dir));

            if ($cover === null) {
                continue;
            }

            $key = "albums/{$album->id}/cover.jpg";
            $uploads[$key] = $cover;
            $owners[$key] = ['type' => 'album', 'model' => $album, 'source' => $cover];
        }

        if ($uploads === []) {
            return;
        }

        $errors = $this->uploader->uploadMany($uploads);

        $now = now();
        $artistRows = [];
        $albumRows = [];

        foreach ($owners as $key => $owner) {
            if (isset($errors[$key])) {
                continue;
            }

            $model = $owner['model'];

            if ($owner['type'] === 'artist') {
                $artistRows[] = [
                    'id' => $model->id,
                    'name' => $model->name,
                    'slug' => $model->slug,
                    'image_path' => $key,
                    'created_at' => $model->created_at ?? $now,
                    'updated_at' => $now,
                ];
            } else {
                $albumRows[] = [
                    'id' => $model->id,
                    'artist_id' => $model->artist_id,
                    'title' => $model->title,
                    'slug' => $model->slug,
                    'cover_path' => $key,
                    'created_at' => $model->created_at ?? $now,
                    'updated_at' => $now,
                ];
            }

            if ($delete) {
                @unlink($owner['source']);
            }
        }

        if ($artistRows !== []) {
            DB::table('artists')->upsert($artistRows, ['id'], ['image_path', 'updated_at']);
        }

        if ($albumRows !== []) {
            DB::table('albums')->upsert($albumRows, ['id'], ['cover_path', 'updated_at']);
        }
    }

    /**
     * @param  array<int, string>  $dirs
     * @param  callable(string): ?string  $finder
     */
    private function firstPath(array $dirs, callable $finder): ?string
    {
        foreach ($dirs as $dir) {
            $path = $finder($dir);

            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Insert newly discovered songs in chunks and return them as pending work.
     *
     * @param  array<int, array{album_id: int, artist_id: int, title: string, track_number: ?int, disc_number: int, source_path: string, mp3: string}>  $newSongs
     * @return array<int, array{song: Song, mp3: string, lrc: ?string}>
     */
    private function insertMissingSongs(array $newSongs): array
    {
        if ($newSongs === []) {
            return [];
        }

        $pending = [];

        foreach (array_chunk($newSongs, 200) as $chunk) {
            $now = now();

            Song::query()->insert(array_map(fn (array $item): array => [
                'album_id' => $item['album_id'],
                'artist_id' => $item['artist_id'],
                'title' => $item['title'],
                'track_number' => $item['track_number'],
                'disc_number' => $item['disc_number'],
                'source_path' => $item['source_path'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));

            $inserted = Song::query()
                ->whereIn('source_path', array_column($chunk, 'source_path'))
                ->get()
                ->keyBy('source_path');

            foreach ($chunk as $item) {
                $song = $inserted->get($item['source_path']);

                if ($song === null) {
                    continue;
                }

                $pending[] = [
                    'song' => $song,
                    'mp3' => $item['mp3'],
                    'lrc' => $this->lyricsPathFor($item['mp3']),
                ];
            }
        }

        return $pending;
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
