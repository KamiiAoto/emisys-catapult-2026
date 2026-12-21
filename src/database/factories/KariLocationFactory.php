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
            // 仮置きは、取込みと同じプロジェクトのものにそろえる
            'kari_id' => fn (array $a) => Kari::factory()->create([
                'project_id' => Import::findOrFail($a['import_id'])->project_id,
                'first_import_id' => $a['import_id'],
            ]),
            'file_path' => 'app/'.fake()->word().'.php',
            'line' => fake()->numberBetween(1, 200),
            'snippet' => '$x = 1;',
            'snippet_hash' => hash('sha256', '$x = 1;'),
            'description' => fake()->sentence(),
            'marker_present' => true,
        ];
    }
}
