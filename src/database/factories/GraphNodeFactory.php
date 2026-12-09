<?php

namespace Database\Factories;

use App\Models\GraphNode;
use App\Models\GraphRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GraphNode>
 */
class GraphNodeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'graph_run_id' => GraphRun::factory(),
            'node_key' => fake()->unique()->uuid(),
        ];
    }
}
