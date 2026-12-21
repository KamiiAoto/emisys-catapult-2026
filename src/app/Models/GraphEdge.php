<?php

namespace App\Models;

use Database\Factories\GraphEdgeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * グラフの辺。両端は同じ graph_run の点だけ（複合外部キー）
 */
#[Fillable(['graph_run_id', 'edge_key', 'source_node_id', 'target_node_id', 'type', 'status', 'origin', 'site_path', 'site_line'])]
class GraphEdge extends Model
{
    /** @use HasFactory<GraphEdgeFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<GraphRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(GraphRun::class, 'graph_run_id');
    }

    /**
     * @return BelongsTo<GraphNode, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(GraphNode::class, 'source_node_id');
    }

    /**
     * @return BelongsTo<GraphNode, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(GraphNode::class, 'target_node_id');
    }
}
