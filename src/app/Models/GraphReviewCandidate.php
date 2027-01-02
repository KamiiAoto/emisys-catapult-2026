<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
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
    'match_kind',
    'origin_kind',
    'origin_symbol',
    'origin_value',
    'origin_status',
    'origin_file',
    'origin_start_line',
    'origin_end_line',
    'origin_start_offset',
    'origin_end_offset',
    'origin_content_sha256',
    'via_variable',
    'via_start_line',
    'via_end_line',
    'via_start_offset',
    'via_end_offset',
    'operator',
    'side',
    'comparison_expression',
    'enclosing_scope',
    'snippet',
    'content_sha256',
    'status',
    'evidence_status',
    'uncertainty_reason',
    'structural_features_json',
    'unresolved_relations_json',
    'canonical_form',
    'literal_guard_fingerprint',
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
#[Hidden(['literal_guard_fingerprint', 'origin_expression_fingerprint'])]
class GraphReviewCandidate extends Model
{
    protected function casts(): array
    {
        return [
            'start_line' => 'integer',
            'end_line' => 'integer',
            'start_offset' => 'integer',
            'end_offset' => 'integer',
            'origin_start_line' => 'integer',
            'origin_end_line' => 'integer',
            'origin_start_offset' => 'integer',
            'origin_end_offset' => 'integer',
            'via_start_line' => 'integer',
            'via_end_line' => 'integer',
            'via_start_offset' => 'integer',
            'via_end_offset' => 'integer',
            'is_candidate_only' => 'boolean',
            'confirmed_kari' => 'boolean',
            'g7_verified' => 'boolean',
            'counts_as_new' => 'boolean',
            'structural_features_json' => 'array',
            'unresolved_relations_json' => 'array',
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
