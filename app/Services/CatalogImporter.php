<?php

namespace App\Services;

use App\Models\Album;
use App\Models\Artist;
use App\Models\Song;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CatalogImporter
{
    /**
     * Scan the library under the given root directory: creates the artist, album
     * and song records, uploads artist pictures and album covers, and returns the
     * songs that still need their audio (and lyrics) uploaded to B2.
     *
     * Existing records are preloaded once and missing songs are inserted in
     * batches, so the scan makes a handful of queries regardless of library size.
     *
     * @return array<int, array{song: Song, mp3: string, lrc: ?string}>
     */
    public function scan(string $root, bool $delete): array
    {
        $root = rtrim($root, '/\\');

        $artists = Artist::query()->get()->keyBy('slug');
        $albums = Album::query()->get()->keyBy(fn (Album $album): string => $album->artist_id.'|'.$album->slug);
        $songs = Song::query()->get()->keyBy('source_path');

        $pending = [];
        $newSongs = [];

        foreach ($this->childDirectories($root) as $artistDir) {
            $artist = $this->resolveArtist($artistDir, $artists);

            if ($artist === null) {
                continue;
            }

            $this->uploadArtistImage($artist, $artistDir, $delete);

            foreach ($this->childDirectories($artistDir) as $albumDir) {
                $album = $this->resolveAlbum($artist, $albumDir, $albums);

                if ($album === null) {
                    continue;
                }

                $this->uploadAlbumCover($album, $albumDir, $delete);

                foreach ($this->songFiles($albumDir) as $discNumber => $mp3Paths) {
                    foreach ($mp3Paths as $mp3Path) {
                        $sourcePath = $this->relativePath($root, $mp3Path);
                        $song = $songs->get($sourcePath);

                        if ($song === null) {
                            [$trackNumber, $title] = $this->parseTrackFilename(basename($mp3Path));

                            $newSongs[] = [
                                'album_id' => $album->id,
                                'artist_id' => $artist->id,
                                'title' => $title,
                                'track_number' => $trackNumber,
                                'disc_number' => $discNumber,
                                'source_path' => $sourcePath,
                                'mp3' => $mp3Path,
                            ];

                            continue;
                        }

                        if ($song->file_path !== null) {
                            continue;
                        }

                        $pending[] = [
                            'song' => $song,
                            'mp3' => $mp3Path,
                            'lrc' => $this->lyricsPathFor($mp3Path),
                        ];
                    }
                }
            }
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
     * @param  Collection<int, Artist>  $artists
     */
    private function resolveArtist(string $artistDir, Collection &$artists): ?Artist
    {
        $name = basename($artistDir);
        $slug = Str::slug($name);

        if ($slug === '') {
            return null;
        }

        if (! $artists->has($slug)) {
            $artists->put($slug, Artist::query()->create(['slug' => $slug, 'name' => $name]));
        }

        return $artists->get($slug);
    }

    /**
     * @param  Collection<int, Album>  $albums
     */
    private function resolveAlbum(Artist $artist, string $albumDir, Collection &$albums): ?Album
    {
        $title = basename($albumDir);
        $slug = Str::slug($title);

        if ($slug === '') {
            return null;
        }

        $key = $artist->id.'|'.$slug;

        if (! $albums->has($key)) {
            $albums->put($key, Album::query()->create([
                'artist_id' => $artist->id,
                'slug' => $slug,
                'title' => $title,
            ]));
        }

        return $albums->get($key);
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
