<?php

namespace App\Services;

class MetadataReader
{
    /**
     * Read ID3 metadata from an audio file.
     *
     * @return array{title: ?string, track_number: ?int, disc_number: ?int, duration: ?int, genre: ?string, year: ?int}
     */
    public function read(string $path): array
    {
        $empty = [
            'title' => null,
            'track_number' => null,
            'disc_number' => null,
            'duration' => null,
            'genre' => null,
            'year' => null,
        ];

        if (! is_file($path) || ! is_readable($path)) {
            return $empty;
        }

        $info = (new \getID3)->analyze($path);

        if (! is_array($info)) {
            return $empty;
        }

        $tags = $info['tags']['id3v2'] ?? [];
        $tagsV1 = $info['tags']['id3v1'] ?? [];

        return [
            'title' => $this->first($tags['title'] ?? null) ?? $this->first($tagsV1['title'] ?? null),
            'track_number' => $this->leadingInt($this->first($tags['track_number'] ?? null) ?? $this->first($tagsV1['track'] ?? null)),
            'disc_number' => $this->leadingInt($this->first($tags['part_of_a_set'] ?? null)),
            'duration' => isset($info['playtime_seconds']) ? (int) round((float) $info['playtime_seconds']) : null,
            'genre' => $this->first($tags['genre'] ?? null) ?? $this->first($tagsV1['genre'] ?? null),
            'year' => $this->leadingInt($this->first($tags['year'] ?? null) ?? $this->first($tagsV1['year'] ?? null) ?? $this->first($tags['date'] ?? null)),
        ];
    }

    private function first(mixed $value): ?string
    {
        if (is_array($value)) {
            return isset($value[0]) ? (string) $value[0] : null;
        }

        return $value === null ? null : (string) $value;
    }

    private function leadingInt(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (preg_match('/\d+/', $value, $matches) === 1) {
            return (int) $matches[0];
        }

        return null;
    }
}
