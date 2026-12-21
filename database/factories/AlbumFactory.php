<?php

namespace Database\Factories;

use App\Models\Album;
use App\Models\Artist;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Album>
 */
class AlbumFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = fake()->unique()->words(3, true);

        return [
            'artist_id' => Artist::factory(),
            'title' => $title,
            'slug' => Str::slug($title),
            'year' => fake()->numberBetween(1990, 2026),
            'cover_path' => null,
        ];
    }
}
