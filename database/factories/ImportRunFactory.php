<?php

namespace Database\Factories;

use App\Enums\ImportRunStatus;
use App\Models\ImportRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportRun>
 */
class ImportRunFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'status' => ImportRunStatus::Completed,
            'root' => $this->faker->filePath(),
            'delete_source' => false,
            'triggered_by' => User::factory(),
            'total_songs' => 0,
            'processed_songs' => 0,
            'failed_songs' => 0,
            'lyrics_songs' => 0,
            'started_at' => now(),
            'finished_at' => now(),
        ];
    }

    public function active(): static
    {
        return $this->state([
            'status' => ImportRunStatus::Running,
            'finished_at' => null,
        ]);
    }
}
