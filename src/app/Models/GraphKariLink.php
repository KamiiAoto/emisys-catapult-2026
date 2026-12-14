<?php

namespace App\Models;

use Database\Factories\GraphKariLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 目印の場所とグラフの点の結び付き。同じ取込みどうしかは G6 #63 で確かめる
 */
#[Fillable(['graph_run_id', 'kari_location_id', 'node_id', 'status', 'match_level', 'precision', 'basis', 'reason'])]
class GraphKariLink extends Model
{
    /** @use HasFactory<GraphKariLinkFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<GraphRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(GraphRun::class, 'graph_run_id');
    }

    /**
     * @return BelongsTo<KariLocation, $this>
     */
    public function kariLocation(): BelongsTo
    {
        return $this->belongsTo(KariLocation::class);
    }

    /**
     * 結び付いた点（空でもよい）
     *
     * @return BelongsTo<GraphNode, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(GraphNode::class, 'node_id');
    }
}
