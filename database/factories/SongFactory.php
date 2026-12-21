<?php

namespace Database\Factories;

use App\Models\Album;
use App\Models\Song;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Song>
 */
class SongFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'album_id' => Album::factory(),
            'artist_id' => function (array $attributes) {
                return Album::find($attributes['album_id'])->artist_id;
            },
            'title' => fake()->unique()->words(3, true),
            'track_number' => fake()->numberBetween(1, 20),
            'disc_number' => 1,
            'duration' => fake()->numberBetween(120, 400),
            'genre' => fake()->word(),
            'source_path' => null,
            'file_path' => null,
            'lyrics_path' => null,
        ];
    }
}
