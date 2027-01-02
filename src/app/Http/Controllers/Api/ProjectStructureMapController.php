<?php

namespace App\Http\Controllers\Api;

use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Http\Controllers\Controller;
use App\Http\Resources\KariDetailResource;
use App\Http\Resources\ProjectStructureMapResource;
use App\Models\GraphKariLink;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\User;
use App\Queries\KariDetails;
use App\Queries\ProjectStructureMapQuery;
use App\Services\AdoptionEvidence;
use App\Support\Graph\GraphInputException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * プロジェクト全体のコード構造マップ読取り専用 API。
 * 既存のプロジェクト閲覧権限（ProjectPolicy::view）に従い、既存の部分グラフ API は維持する。
 */
class ProjectStructureMapController extends Controller
{
    public function show(Request $request, Project $project, ProjectStructureMapQuery $query): ProjectStructureMapResource
    {
        Gate::authorize('view', $project);

        $importId = null;
        $rawImportId = $request->query('import_id');
        if ($rawImportId !== null && $rawImportId !== '') {
            $parsed = filter_var($rawImportId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsed === false) {
                throw ValidationException::withMessages(['import_id' => 'import_id は正の整数で指定してください。']);
            }
            $importId = $parsed;
        }

        $rawIncludePretrained = $request->query('include_pretrained');
        $includePretrained = ($rawIncludePretrained === null || $rawIncludePretrained === '')
            ? (bool) config('graph.include_pretrained_roles', false)
            : in_array(strtolower((string) $rawIncludePretrained), ['1', 'true', 'yes'], true);

        try {
            return new ProjectStructureMapResource($query->get($project, $importId, $includePretrained));
        } catch (GraphInputException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }

    /**
     * 候補に対する構造化 A1 入力 JSON を返す（読取り専用・外部 AI API は呼び出さない）。
     */
    public function a1Input(Request $request, Project $project, int $candidate, ProjectStructureMapQuery $query): JsonResponse
    {
        Gate::authorize('view', $project);

        $rawIncludePretrained = $request->query('include_pretrained');
        $includePretrained = ($rawIncludePretrained === null || $rawIncludePretrained === '')
            ? (bool) config('graph.include_pretrained_roles', false)
            : in_array(strtolower((string) $rawIncludePretrained), ['1', 'true', 'yes'], true);

        try {
            return response()->json(['data' => $query->getA1Input($project, $candidate, $includePretrained)]);
        } catch (GraphInputException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }

    /**
     * 開発者が G7 検証済みの目印なし候補を明示的に採用し、既存の仮置き管理・質問作成経路へ引き渡す。
     * - 自動採用・自動送付は行わない。
     * - 目印付き（Q-xxx / marker）と目印なし候補採用（C-xxx / candidate_adopted）を区別する。
     * - G7 の位置・引用ハッシュ・対象版（import_id / commit_sha）照合を維持する。
     */
    public function adoptCandidate(Request $request, Project $project, int $candidate): JsonResponse
    {
        Gate::authorize('update', $project);

        $data = $request->validate([
            'description' => ['required', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'confirm_distinct' => ['sometimes', 'boolean'],
            'overlapping_kari_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        /** @var User $user */
        $user = $request->user();

        $result = DB::transaction(function () use ($project, $candidate, $data, $user): array {
            // 採番を案件内で直列化。G6 の imports → graph_runs 順を守り、通常読取りは待機後に開始する。
            Project::query()->lockForUpdate()->findOrFail($project->id);
            $latestImport = Import::query()
                ->where('project_id', $project->id)
                ->where('status', 'succeeded')
                ->orderByDesc('id')
                ->lockForUpdate()->first();
            $cand = GraphReviewCandidate::query()
                ->with('graphRun.import')
                ->whereKey($candidate)
                ->first();

            if ($cand === null || $cand->graphRun === null || $cand->graphRun->import === null
                || (int) $cand->graphRun->import->project_id !== (int) $project->id) {
                throw ValidationException::withMessages(['candidate' => 'このプロジェクトに属する候補を指定してください。']);
            }

            if (! $cand->g7_verified || $cand->g7_outcome !== 'candidate') {
                throw ValidationException::withMessages(['candidate' => 'G7 位置検証済みの候補のみ仮置きとして採用できます。']);
            }

            $import = $cand->graphRun->import;
            if ($latestImport === null || (int) $latestImport->id !== (int) $import->id || $latestImport->commit_sha !== $import->commit_sha
                || GraphRun::latestPublished($import->id)?->id !== $cand->graph_run_id) {
                return ['status' => 409, 'message' => '古い取込み版の候補です。最新版の取込みから確認・採用してください。'];
            }

            // 既に採用済みなら既存の仮置きを返す（冪等）
            $existing = Kari::query()
                ->where('project_id', $project->id)
                ->where('source_candidate_id', $cand->id)
                ->first();
            if ($existing !== null) {
                return ['status' => 200, 'kari' => $existing];
            }

            if ($cand->overlap_reason === 'adopted_reconciled') {
                $linked = $project->karis()->where('source_type', Kari::SOURCE_CANDIDATE_ADOPTED)
                    ->where('code', $cand->overlaps_kari_code)->first();
                if ($linked === null || AdoptionEvidence::candidate($linked, $import, $cand->graphRun)?->id !== $cand->id) {
                    throw ValidationException::withMessages(['candidate' => '採用済み候補との対応を確認できません。']);
                }

                return ['status' => 200, 'kari' => $linked];
            }

            $overlapConfirmation = null;
            if (in_array($cand->overlap_reason, [
                'same_line_kari_overlap',
                'same_via_line_kari_overlap',
                'same_constant_kari_overlap',
            ], true)) {
                $overlappingKari = $cand->overlaps_kari_code !== null
                    ? $project->karis()
                        ->where('source_type', Kari::SOURCE_MARKER)
                        ->where('code', $cand->overlaps_kari_code)
                        ->lockForUpdate()
                        ->first()
                    : null;
                $hasCurrentLocation = $overlappingKari?->locations()
                    ->where('import_id', $import->id)
                    ->exists() ?? false;
                $confirmDistinct = in_array($data['confirm_distinct'] ?? false, [true, 1, '1'], true);
                $confirmedKariId = isset($data['overlapping_kari_id']) ? (int) $data['overlapping_kari_id'] : null;
                $confirmationReason = isset($data['reason']) ? trim((string) $data['reason']) : '';

                if (! $hasCurrentLocation || ! $confirmDistinct
                    || $confirmedKariId !== (int) $overlappingKari->id || $confirmationReason === '') {
                    return [
                        'status' => 409,
                        'reason' => 'existing_kari_overlap',
                        'message' => '候補は既存の目印付き仮置きと重複しています。別の未決事項として採用する場合は対象と理由を確認してください。',
                        'overlapping_kari_id' => $overlappingKari?->id,
                        'overlapping_kari_code' => $overlappingKari?->code,
                        'overlap_reason' => $cand->overlap_reason,
                    ];
                }

                $overlapConfirmation = [
                    'id' => (int) $overlappingKari->id,
                    'code' => (string) $overlappingKari->code,
                    'reason' => $confirmationReason,
                ];
            }

            $max = 0;
            foreach ($project->karis()->pluck('code') as $code) {
                if (preg_match('/^C-(\d{3,})$/', $code, $m) === 1) {
                    $max = max($max, (int) $m[1]);
                }
            }
            $newCode = sprintf('C-%03d', $max + 1);

            $kari = Kari::query()->create([
                'project_id' => $project->id,
                'code' => $newCode,
                'description' => trim($data['description']),
                'reason' => isset($data['reason']) && trim($data['reason']) !== '' ? trim($data['reason']) : null,
                'status' => KariStatus::Unasked,
                'first_import_id' => $import->id,
                'source_type' => Kari::SOURCE_CANDIDATE_ADOPTED,
                'source_candidate_id' => $cand->id,
                'source_import_id' => $import->id,
                'source_commit_sha' => $import->commit_sha,
                'adopted_by' => $user->id,
                'adopted_at' => now(),
            ]);

            $location = KariLocation::query()->create([
                'import_id' => $import->id,
                'kari_id' => $kari->id,
                'file_path' => $cand->file_path,
                'line' => $cand->start_line,
                'snippet' => $cand->snippet,
                'snippet_hash' => hash('sha256', $cand->snippet),
                'description' => $kari->description,
                'marker_present' => false,
            ]);

            if ($cand->node_id !== null) {
                GraphKariLink::query()->create([
                    'graph_run_id' => $cand->graph_run_id,
                    'kari_location_id' => $location->id,
                    'node_id' => $cand->node_id,
                    'status' => 'linked',
                    'match_level' => 'direct',
                    'precision' => 'exact',
                    'basis' => 'candidate_adopted_g7',
                    'reason' => 'G7検証済み候補から開発者が採用（目印なし）',
                ]);
            }

            $cand->fill([
                'overlaps_kari_code' => $newCode,
                'overlap_reason' => 'adopted_as_kari',
                'counts_as_new' => false,
                'confirmed_kari' => true,
            ])->save();

            $historyNote = "G7検証済み候補 #{$cand->id} から開発者が採用（目印なし）";
            if ($overlapConfirmation !== null) {
                $historyNote .= "。別の未決事項として {$overlapConfirmation['code']} (#{$overlapConfirmation['id']}) と区別: {$overlapConfirmation['reason']}";
            }
            $kari->statusHistories()->create([
                'from_status' => null,
                'to_status' => KariStatus::Unasked,
                'cause' => KariStatusCause::Manual,
                'changed_by' => $user->id,
                'note' => $historyNote,
            ]);

            return ['status' => 201, 'kari' => $kari];
        });

        if ($result['status'] === 409) {
            $payload = [
                'message' => $result['message'],
                'reason' => $result['reason'] ?? 'version_mismatch',
            ];
            if (($result['reason'] ?? null) === 'existing_kari_overlap') {
                $payload += [
                    'overlapping_kari_id' => $result['overlapping_kari_id'],
                    'overlapping_kari_code' => $result['overlapping_kari_code'],
                    'overlap_reason' => $result['overlap_reason'],
                ];
            }

            return response()->json($payload, 409);
        }

        /** @var Kari $kari */
        $kari = $result['kari'];

        return (new KariDetailResource(KariDetails::loadInto($kari)))
            ->response()
            ->setStatusCode($result['status']);
    }
}
