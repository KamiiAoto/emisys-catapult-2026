<?php

namespace Database\Factories;

use App\Models\GraphEdge;
use App\Models\GraphNode;
use App\Models\GraphRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GraphEdge>
 */
class GraphEdgeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => 'CONTAINS', 'status' => 'confirmed', 'origin' => 'parser', 'site_path' => null, 'site_line' => null,
            'graph_run_id' => GraphRun::factory(),
            'edge_key' => hash('sha256', fake()->unique()->uuid()),
            // 両端は同じ graph_run の点にする（複合外部キー）
            'source_node_id' => fn (array $a) => GraphNode::factory()->create(['graph_run_id' => $a['graph_run_id']]),
            'target_node_id' => fn (array $a) => GraphNode::factory()->create(['graph_run_id' => $a['graph_run_id'], 'type' => 'CLASS', 'name' => 'Example']),
        ];
    }
}
