<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewPrecedentResource;
use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\Models\ReviewPrecedentFeedback;
use App\Models\User;
use App\MosaicCode\Precedents\PrecedentStructureExtractor;
use App\MosaicCode\Precedents\StructuralRoleFeatureExtractor;
use App\Queries\ProjectStructureMapQuery;
use App\Support\Graph\GraphInputException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 判断済みレビュー事例（確認方法の再利用パターン）の登録・一覧・検索・評価・役割訂正 API。
 *
 * - 既存の ProjectPolicy::view / update に従う。
 * - 人の事例は既定でプロジェクト専用（is_shared_pattern = false）とし、他プロジェクトへ無断共有しない。
 * - 人工初期教師データ（synthetic_pretrain）は明示オプトイン時のみ参照可能。
 * - 候補採否・仕様決定・コード反映の 3 状態は独立して記録・更新し、自動確定・自動除外はしない。
 */
class ReviewPrecedentController extends Controller
{
    public function index(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        $includePretrained = $this->resolveIncludePretrained($request);

        $query = ReviewPrecedent::query()
            ->with('feedbacks')
            ->where(function ($q) use ($project, $includePretrained): void {
                $q->where(function ($own) use ($project): void {
                    $own->where('project_id', $project->id)
                        ->where('role_source', '!=', 'synthetic_pretrain');
                })->orWhere(function ($shared): void {
                    $shared->where('is_shared_pattern', true)
                        ->where('role_source', '!=', 'synthetic_pretrain');
                });
                if ($includePretrained) {
                    $q->orWhere('role_source', 'synthetic_pretrain');
                }
            })
            ->orderByDesc('id');

        return response()->json(['data' => ReviewPrecedentResource::collection($query->get())]);
    }

    public function matchForCandidate(Request $request, Project $project, int $candidate, ProjectStructureMapQuery $query): JsonResponse
    {
        Gate::authorize('view', $project);

        $includePretrained = $this->resolveIncludePretrained($request);

        try {
            return response()->json(['data' => $query->getPrecedentsForCandidate($project, $candidate, $includePretrained)]);
        } catch (GraphInputException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }

    public function storeFromCandidate(
        Request $request,
        Project $project,
        int $candidate,
        ProjectStructureMapQuery $query,
        PrecedentStructureExtractor $extractor,
        StructuralRoleFeatureExtractor $featureExtractor,
    ): JsonResponse {
        Gate::authorize('update', $project);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'value_role' => ['sometimes', Rule::in(ReviewPrecedent::VALUE_ROLES)],
            'candidate_disposition' => ['required', Rule::in(ReviewPrecedent::CANDIDATE_DISPOSITIONS)],
            'spec_decision_status' => ['required', Rule::in(ReviewPrecedent::SPEC_DECISION_STATUSES)],
            'code_reflection_status' => ['required', Rule::in(ReviewPrecedent::CODE_REFLECTION_STATUSES)],
            'effective_evidence_types' => ['required', 'array', 'max:10'],
            'effective_evidence_types.*' => ['required', 'string', 'max:120'],
            'conditions_to_verify' => ['required', 'array', 'max:10'],
            'conditions_to_verify.*' => ['required', 'string', 'max:200'],
            'question_pattern' => ['nullable', 'string', 'max:500'],
            'developer_note' => ['nullable', 'string', 'max:1000'],
            'is_shared_pattern' => ['sometimes', 'boolean'],
        ]);

        try {
            $matched = $query->findVerifiedCandidate($project, $candidate);
        } catch (GraphInputException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }

        $sig = $extractor->extract($matched);
        if (isset($data['value_role']) && is_string($data['value_role'])) {
            $sig['value_role'] = $data['value_role'];
        }
        $usageRelations = $query->getUsageRelationsForCandidate($project, $candidate);
        $structuralFeatures = $featureExtractor->extract($matched, $usageRelations);
        /** @var User $user */
        $user = $request->user();

        $precedent = ReviewPrecedent::query()->create([
            'project_id' => $project->id,
            'source_candidate_id' => $candidate,
            'created_by' => $user->id,
            'title' => $data['title'],
            // Privacy boundary: human precedents are project-private by default (opt-in sharing only).
            'is_shared_pattern' => (bool) ($data['is_shared_pattern'] ?? false),
            'is_synthetic' => false,
            ...$sig,
            'structural_features_json' => $structuralFeatures,
            'role_source' => 'human',
            'candidate_disposition' => $data['candidate_disposition'],
            'spec_decision_status' => $data['spec_decision_status'],
            'code_reflection_status' => $data['code_reflection_status'],
            'effective_evidence_types' => array_values($data['effective_evidence_types']),
            'conditions_to_verify' => array_values($data['conditions_to_verify']),
            'question_pattern' => $data['question_pattern'] ?? null,
            'developer_note' => $data['developer_note'] ?? null,
        ]);

        return response()->json(['data' => new ReviewPrecedentResource($precedent->refresh()->load('feedbacks'))], 201);
    }

    public function update(Request $request, Project $project, ReviewPrecedent $precedent): JsonResponse
    {
        Gate::authorize('update', $project);

        $isOwner = (int) $precedent->project_id === (int) $project->id;
        $isSynthetic = (string) ($precedent->role_source ?? 'human') === 'synthetic_pretrain';
        $isVisible = $isOwner
            || ($isSynthetic && (bool) config('graph.include_pretrained_roles', false))
            || ($isSynthetic && $request->boolean('include_pretrained'))
            || (! $isSynthetic && (bool) $precedent->is_shared_pattern);
        if (! $isVisible) {
            abort(404);
        }

        $data = $request->validate([
            'value_role' => ['sometimes', Rule::in(ReviewPrecedent::VALUE_ROLES)],
            'role_correction_note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'candidate_disposition' => ['sometimes', Rule::in(ReviewPrecedent::CANDIDATE_DISPOSITIONS)],
            'spec_decision_status' => ['sometimes', Rule::in(ReviewPrecedent::SPEC_DECISION_STATUSES)],
            'code_reflection_status' => ['sometimes', Rule::in(ReviewPrecedent::CODE_REFLECTION_STATUSES)],
            'effective_evidence_types' => ['sometimes', 'array', 'max:10'],
            'effective_evidence_types.*' => ['required', 'string', 'max:120'],
            'conditions_to_verify' => ['sometimes', 'array', 'max:10'],
            'conditions_to_verify.*' => ['required', 'string', 'max:200'],
            'question_pattern' => ['sometimes', 'nullable', 'string', 'max:500'],
            'developer_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'is_shared_pattern' => ['sometimes', 'boolean'],
            'include_pretrained' => ['sometimes', 'boolean'],
            'feedback' => ['sometimes', 'array:verdict,reason,source_candidate_id', 'required_array_keys:verdict'],
            'feedback.verdict' => ['required_with:feedback', Rule::in(ReviewPrecedentFeedback::VERDICTS)],
            'feedback.source_candidate_id' => [
                'bail', 'nullable', 'integer', 'min:1',
                Rule::exists('graph_review_candidates', 'id')->where(
                    fn (Builder $query) => $query->whereIn('graph_run_id', function (Builder $runs) use ($project): void {
                        $runs->select('graph_runs.id')->from('graph_runs')
                            ->join('imports', 'imports.id', '=', 'graph_runs.import_id')
                            ->where('imports.project_id', $project->id);
                    })
                ),
            ],
            'feedback.reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (! $precedent->canEditInProject((int) $project->id) && $request->except(['feedback', 'include_pretrained']) !== []) {
            abort(403, 'この事例は評価記録のみ可能です。');
        }

        // Feedback is appended independently — NEVER modifies the 3 judgment states or formal values.
        if (isset($data['feedback']) && is_array($data['feedback'])) {
            /** @var User $user */
            $user = $request->user();
            ReviewPrecedentFeedback::query()->create([
                'review_precedent_id' => $precedent->id,
                'project_id' => $project->id,
                'source_candidate_id' => $data['feedback']['source_candidate_id'] ?? null,
                'recorded_by' => $user->id,
                'verdict' => $data['feedback']['verdict'],
                'reason' => $data['feedback']['reason'] ?? null,
                'created_at' => now(),
            ]);
        }

        $mutable = $data;
        $correctionNote = isset($mutable['role_correction_note']) && is_string($mutable['role_correction_note'])
            ? trim($mutable['role_correction_note'])
            : null;
        unset($mutable['feedback'], $mutable['role_correction_note'], $mutable['include_pretrained']);
        if ($mutable !== []) {
            if (isset($mutable['value_role']) && $mutable['value_role'] !== $precedent->value_role) {
                /** @var User $user */
                $user = $request->user();
                $history = is_array($precedent->role_correction_history) ? $precedent->role_correction_history : [];
                $history[] = [
                    'from' => (string) $precedent->value_role,
                    'to' => (string) $mutable['value_role'],
                    'note' => $correctionNote !== '' ? $correctionNote : null,
                    'corrected_by' => (int) $user->id,
                    'corrected_at' => now()->toIso8601String(),
                ];
                $mutable['role_correction_history'] = $history;
                $mutable['role_source'] = 'human';
            }
            $precedent->fill($mutable)->save();
        }

        return response()->json(['data' => new ReviewPrecedentResource($precedent->refresh()->load('feedbacks'))]);
    }

    private function resolveIncludePretrained(Request $request): bool
    {
        $raw = $request->query('include_pretrained');
        if ($raw === null || $raw === '') {
            return (bool) config('graph.include_pretrained_roles', false);
        }

        return in_array(strtolower((string) $raw), ['1', 'true', 'yes'], true);
    }
}
