<?php

namespace App\Models;

use Database\Factories\GraphNodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * グラフの点
 */
#[Fillable(['graph_run_id', 'node_key', 'type', 'name', 'path', 'start_line', 'end_line'])]
class GraphNode extends Model
{
    /** @use HasFactory<GraphNodeFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<GraphRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(GraphRun::class, 'graph_run_id');
    }

    /**
     * この点から出る辺
     *
     * @return HasMany<GraphEdge, $this>
     */
    public function outgoingEdges(): HasMany
    {
        return $this->hasMany(GraphEdge::class, 'source_node_id');
    }

    /**
     * この点に入る辺
     *
     * @return HasMany<GraphEdge, $this>
     */
    public function incomingEdges(): HasMany
    {
        return $this->hasMany(GraphEdge::class, 'target_node_id');
    }

    /**
     * この点に結び付いた目印の場所
     *
     * @return HasMany<GraphKariLink, $this>
     */
    public function kariLinks(): HasMany
    {
        return $this->hasMany(GraphKariLink::class, 'node_id');
    }
}
