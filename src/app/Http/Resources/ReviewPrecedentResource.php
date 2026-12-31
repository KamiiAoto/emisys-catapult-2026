<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\Models\ReviewPrecedentFeedback;
use App\MosaicCode\Precedents\PrecedentMatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ReviewPrecedentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ReviewPrecedent $p */
        $p = $this->resource;
        $project = $request->route('project');
        $projectId = $project instanceof Project ? (int) $project->id : null;
        $own = $projectId !== null && (int) $p->project_id === $projectId;
        $data = $p->only(['id', 'title', 'is_shared_pattern', 'is_synthetic', 'origin_kind', 'match_kind', 'operator_family', 'value_kind', 'usage_shape', 'value_role', 'structural_features_json', 'role_source', 'evidence_pattern', 'version_relation', 'effective_evidence_types', 'conditions_to_verify', 'question_pattern']);
        $data['visibility'] = $own ? 'own' : ($p->is_synthetic ? 'synthetic' : 'shared');
        $data['feedback_summary'] = app(PrecedentMatcher::class)->summarizeFeedback($p, $projectId);
        if (! $own) {
            if (! $p->is_synthetic) {
                $data['title'] = '共有パターン #'.$p->id;
            }

            return $data;
        }

        $data['feedbacks'] = $p->feedbacks->where('project_id', $projectId)->values()
            ->map(fn (ReviewPrecedentFeedback $row) => $row->only(['id', 'review_precedent_id', 'project_id', 'source_candidate_id', 'recorded_by', 'verdict', 'reason', 'created_at']));

        return $data + $p->only(['project_id', 'source_candidate_id', 'created_by', 'role_correction_history', 'target_version', 'target_scope', 'candidate_disposition', 'spec_decision_status', 'code_reflection_status', 'developer_note', 'created_at', 'updated_at']);
    }
}
