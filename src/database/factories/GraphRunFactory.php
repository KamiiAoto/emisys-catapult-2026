<?php

namespace Database\Factories;

use App\Models\GraphRun;
use App\Models\Import;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GraphRun>
 */
class GraphRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'extractor_version' => 'fixture', 'coverage_status' => null, 'coverage_detail' => null,
            'import_id' => Import::factory(),
            'status' => 'processing',
        ];
    }
}
