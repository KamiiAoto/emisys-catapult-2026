<?php

namespace Database\Factories;

use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KariLocation>
 */
class KariLocationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'import_id' => Import::factory(),
            'kari_id' => Kari::factory(),
            'file_path' => 'app/'.fake()->word().'.php',
            'line' => fake()->numberBetween(1, 200),
            'snippet' => '$x = 1;',
            'snippet_hash' => hash('sha256', '$x = 1;'),
            'description' => fake()->sentence(),
            'marker_present' => true,
        ];
    }
}
