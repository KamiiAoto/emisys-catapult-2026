<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * G3 未確認候補レコード（confirmed 事実グラフ・既知 KARI と分離保存）
 */
#[Fillable([
    'graph_run_id',
    'node_id',
    'file_path',
    'file_path_sha256',
    'start_line',
    'end_line',
    'start_offset',
    'end_offset',
    'constant_name',
    'operator',
    'side',
    'enclosing_scope',
    'snippet',
    'content_sha256',
    'status',
    'is_candidate_only',
    'confirmed_kari',
    'g7_verified',
    'g7_outcome',
    'g7_classification',
    'g7_request_binding',
    'overlaps_kari_code',
    'overlap_reason',
    'counts_as_new',
    'origin',
])]
class GraphReviewCandidate extends Model
{
    protected function casts(): array
    {
        return [
            'start_line' => 'integer',
            'end_line' => 'integer',
            'start_offset' => 'integer',
            'end_offset' => 'integer',
            'is_candidate_only' => 'boolean',
            'confirmed_kari' => 'boolean',
            'g7_verified' => 'boolean',
            'counts_as_new' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<GraphRun, $this>
     */
    public function graphRun(): BelongsTo
    {
        return $this->belongsTo(GraphRun::class);
    }

    /**
     * @return BelongsTo<GraphNode, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(GraphNode::class);
    }
}
