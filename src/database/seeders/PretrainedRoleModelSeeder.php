<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Project;
use App\Models\ReviewPrecedent;
use Illuminate\Database\Seeder;

/**
 * 事前学習済みの初期構造認識事例（dataset/role_pretrain/pretrained_model.json）を
 * review_precedents へ冪等に投入する。
 *
 * - 出典を role_source = 'synthetic_pretrain' / is_synthetic = true として
 *   実際の開発者確認済み事例（human）と明確に区別する。
 * - candidate_disposition = 'deferred' / spec_decision_status = 'undecided' とし、
 *   仮置き認定・除外・確定には利用させない。
 */
final class PretrainedRoleModelSeeder extends Seeder
{
    public function run(?int $projectId = null): void
    {
        $artifactPath = base_path('dataset/role_pretrain/pretrained_model.json');
        if (! is_file($artifactPath)) {
            return;
        }

        /** @var array<string, mixed> $artifact */
        $artifact = json_decode((string) file_get_contents($artifactPath), true, 512, JSON_THROW_ON_ERROR);
        $examples = is_array($artifact['examples'] ?? null) ? $artifact['examples'] : [];
        if ($examples === []) {
            return;
        }

        $ownerProjectId = $projectId ?? Project::query()->orderBy('id')->value('id');
        if ($ownerProjectId === null) {
            return;
        }

        foreach ($examples as $ex) {
            if (! is_array($ex)) {
                continue;
            }
            $title = (string) ($ex['title'] ?? '');
            if ($title === '') {
                continue;
            }
            ReviewPrecedent::query()->updateOrCreate(
                [
                    'title' => $title,
                    'role_source' => 'synthetic_pretrain',
                    'is_synthetic' => true,
                ],
                [
                    'project_id' => (int) $ownerProjectId,
                    'source_candidate_id' => null,
                    'created_by' => null,
                    'is_shared_pattern' => true,
                    'origin_kind' => (string) $ex['origin_kind'],
                    'match_kind' => (string) $ex['match_kind'],
                    'operator_family' => (string) $ex['operator_family'],
                    'value_kind' => (string) $ex['value_kind'],
                    'usage_shape' => (string) $ex['usage_shape'],
                    'value_role' => (string) $ex['value_role'],
                    'structural_features_json' => $ex['structural_features_json'],
                    'evidence_pattern' => (string) ($ex['evidence_pattern'] ?? 'insufficient_evidence'),
                    'version_relation' => (string) ($ex['version_relation'] ?? 'version_unspecified'),
                    'candidate_disposition' => 'deferred',
                    'spec_decision_status' => 'undecided',
                    'code_reflection_status' => 'not_reflected',
                    'effective_evidence_types' => $ex['effective_evidence_types'] ?? ['人工教師パターン'],
                    'conditions_to_verify' => $ex['conditions_to_verify'] ?? ['今回の対象版で役割を確認する'],
                    'question_pattern' => $ex['question_pattern'] ?? null,
                    'developer_note' => 'synthetic_pretrain initial model example (never used for auto-confirmation or exclusion)',
                ],
            );
        }
    }
}
