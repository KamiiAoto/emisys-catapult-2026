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
            'type' => 'FILE', 'path' => 'app/Example.php', 'name' => 'app/Example.php', 'start_line' => 1, 'end_line' => 1,
            'graph_run_id' => GraphRun::factory(),
            'node_key' => hash('sha256', fake()->unique()->uuid()),
        ];
    }
}
