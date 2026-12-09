<?php

namespace Database\Factories;

use App\Enums\KariStatus;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Kari>
 */
class KariFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'code' => sprintf('Q-%03d', fake()->unique()->numberBetween(1, 999)),
            'description' => fake()->sentence(),
            'reason' => null,
            'alternatives' => null,
            'status' => KariStatus::Unasked,
            // 仮置きは必ず取込みから生まれる。同じプロジェクトの取込みにそろえる
            'first_import_id' => fn (array $a) => Import::factory()->create(['project_id' => $a['project_id']]),
        ];
    }
}
