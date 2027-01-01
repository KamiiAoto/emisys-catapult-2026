<?php

declare(strict_types=1);

namespace App\MosaicCode\Precedents;

/**
 * 既存の架空事例（Q-001・Q-003・U08・U09・設定経由カットオフ・業務時間境界 vs 技術的ガード）から
 * 「具体的な値や合意を除いた再利用可能な確認方法パターン」だけを切り出した少数セット。
 * 特定業務名・変数名・正式値は含めない。
 */
final class SyntheticPrecedentLibrary
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            [
                'title' => '刻み幅・剰余判定の直接定数（未決パターン）',
                'is_shared_pattern' => true,
                'is_synthetic' => true,
                'origin_kind' => 'class_const',
                'match_kind' => 'direct',
                'operator_family' => 'modulo',
                'value_kind' => 'integer',
                'usage_shape' => 'modulo_step',
                'value_role' => 'step_unit',
                'evidence_pattern' => 'undecided',
                'version_relation' => 'same_version_match',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'undecided',
                'code_reflection_status' => 'not_reflected',
                'effective_evidence_types' => ['仕様メモ・要件定義書', '未決記録（Issue/PR）'],
                'conditions_to_verify' => [
                    '正式な刻み幅・単位を確認する（現行仮値を前提にしない）',
                    '端数・境界値の扱いと例外対象を確認する',
                ],
                'question_pattern' => '正式な単位・刻み幅と、適用対象・境界条件をご教示ください（現行の仮実装値を前提にせず回答できる形式）。',
            ],
            [
                'title' => '上限値の直接定数（未決パターン）',
                'is_shared_pattern' => true,
                'is_synthetic' => true,
                'origin_kind' => 'class_const',
                'match_kind' => 'direct',
                'operator_family' => 'range_bound',
                'value_kind' => 'integer',
                'usage_shape' => 'numeric_threshold',
                'value_role' => 'upper_limit',
                'evidence_pattern' => 'undecided',
                'version_relation' => 'same_version_match',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'undecided',
                'code_reflection_status' => 'not_reflected',
                'effective_evidence_types' => ['同版・同対象の仕様書', '未決議論の記録'],
                'conditions_to_verify' => [
                    '正式な上限値と単位（暦日／営業日・件数等）を確認する',
                    '起算点および例外条件を確認する',
                ],
                'question_pattern' => '正式な上限値・単位（例：暦日／営業日など）と起算条件・例外条件をご教示ください。',
            ],
            [
                'title' => '時刻境界の業務条件（未決パターン）',
                'is_shared_pattern' => true,
                'is_synthetic' => true,
                'origin_kind' => 'class_const',
                'match_kind' => 'direct',
                'operator_family' => 'range_bound',
                'value_kind' => 'time_string',
                'usage_shape' => 'time_of_day_bound',
                'value_role' => 'time_boundary',
                'evidence_pattern' => 'undecided',
                'version_relation' => 'same_version_match',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'undecided',
                'code_reflection_status' => 'not_reflected',
                'effective_evidence_types' => ['業務受付ルール・運用仕様書', '同版の議事メモ'],
                'conditions_to_verify' => [
                    '顧客向けの正式な受付開始・終了・締切時刻とタイムゾーンを確認する',
                    '境界時刻ちょうどを含むか・土日祝等の例外があるかを確認する',
                ],
                'question_pattern' => '正式な業務上の開始・終了（または締切）時刻、境界の扱い、および例外条件をご教示ください。',
            ],
            [
                'title' => '時刻・周期の技術的ガード（内部運用パターン）',
                'is_shared_pattern' => true,
                'is_synthetic' => true,
                'origin_kind' => 'class_const',
                'match_kind' => 'direct',
                'operator_family' => 'range_bound',
                'value_kind' => 'time_string',
                'usage_shape' => 'time_of_day_bound',
                'value_role' => 'technical_guard',
                'evidence_pattern' => 'technical_non_spec',
                'version_relation' => 'same_version_match',
                'candidate_disposition' => 'rejected_not_kari',
                'spec_decision_status' => 'not_applicable',
                'code_reflection_status' => 'not_needed',
                'effective_evidence_types' => ['運用設計書・インフラ手順書', '開発者技術メモ'],
                'conditions_to_verify' => [
                    '純粋な内部運用・保守ウィンドウであり顧客仕様に影響しないか開発者が確認する',
                    '顧客への再質問は作らず、技術ガードである根拠を保持する',
                ],
                'question_pattern' => null,
            ],
            [
                'title' => '境界条件の直接定数（正式合意済み・開発者確認パターン）',
                'is_shared_pattern' => true,
                'is_synthetic' => true,
                'origin_kind' => 'class_const',
                'match_kind' => 'direct',
                'operator_family' => 'range_bound',
                'value_kind' => 'integer',
                'usage_shape' => 'numeric_threshold',
                'value_role' => 'upper_limit',
                'evidence_pattern' => 'formal_agreed',
                'version_relation' => 'same_version_match',
                'candidate_disposition' => 'rejected_not_kari',
                'spec_decision_status' => 'confirmed',
                'code_reflection_status' => 'not_needed',
                'effective_evidence_types' => ['正式合意済みの仕様書', '決定ログ'],
                'conditions_to_verify' => [
                    '根拠文書が現行対象版・対象範囲と一致しているか開発者が確認する',
                    '顧客へ再質問せず、除外可否を人手で判断する',
                ],
                'question_pattern' => null,
            ],
            [
                'title' => '上限値の直接定数（根拠相反パターン）',
                'is_shared_pattern' => true,
                'is_synthetic' => true,
                'origin_kind' => 'class_const',
                'match_kind' => 'direct',
                'operator_family' => 'range_bound',
                'value_kind' => 'integer',
                'usage_shape' => 'numeric_threshold',
                'value_role' => 'upper_limit',
                'evidence_pattern' => 'conflicting_evidence',
                'version_relation' => 'same_version_match',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'conflicting',
                'code_reflection_status' => 'not_reflected',
                'effective_evidence_types' => ['相反する各資料の出典', '現行実装値との比較記録'],
                'conditions_to_verify' => [
                    '異なる値・単位を勝手に換算したり片方を正としたりしない',
                    '両方の記載と単位を中立に併記し、優先すべき正式基準を確認する',
                ],
                'question_pattern' => '複数の資料間で記載値・単位が分かれているため、双方を前提にせず正式に採用すべき値・単位・適用条件をご教示ください。',
            ],
            [
                'title' => '設定値経由の上限カットオフ（由来照合＋未決パターン）',
                'is_shared_pattern' => true,
                'is_synthetic' => true,
                'origin_kind' => 'config_key',
                'match_kind' => 'config_hop',
                'operator_family' => 'range_bound',
                'value_kind' => 'integer',
                'usage_shape' => 'config_cutoff',
                'value_role' => 'upper_limit',
                'evidence_pattern' => 'undecided',
                'version_relation' => 'same_version_match',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'undecided',
                'code_reflection_status' => 'pending_review',
                'effective_evidence_types' => ['設定ファイル由来の照合記録', '同版の Issue/PR 記録'],
                'conditions_to_verify' => [
                    '設定ファイルの値と G7 コード位置検証を混同せず別々に確認する',
                    '環境別上書きの有無と、正式値・単位・例外条件を確認する',
                ],
                'question_pattern' => '該当する期限・しきい値の正式な値・単位・適用範囲をご教示ください（設定値の初期値を前提にせず回答できる形式）。',
            ],
        ];
    }
}
