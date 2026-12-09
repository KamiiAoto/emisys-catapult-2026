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
            'graph_run_id' => GraphRun::factory(),
            'kari_location_id' => KariLocation::factory(),
            'node_id' => null,
            'status' => 'unmatched',
        ];
    }
}
