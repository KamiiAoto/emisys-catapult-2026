<?php

namespace Database\Factories;

use App\Models\GraphKariLink;
use App\Models\GraphRun;
use App\Models\KariLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GraphKariLink>
 */
class GraphKariLinkFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'match_level' => null, 'precision' => null, 'basis' => 'in_scope_lookup_failed', 'reason' => 'no_containing_node',
            'graph_run_id' => GraphRun::factory(),
            // 同じ取込みの場所にする。場所のほうを指定するときは、graph_run_id も同じ取込みの run を渡す
            'kari_location_id' => fn (array $a) => KariLocation::factory()->create(['import_id' => GraphRun::findOrFail($a['graph_run_id'])->import_id]),
            'node_id' => null,
            'status' => 'unmatched',
        ];
    }
}
