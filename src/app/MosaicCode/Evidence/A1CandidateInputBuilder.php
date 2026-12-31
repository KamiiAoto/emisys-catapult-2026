<?php

declare(strict_types=1);

namespace App\MosaicCode\Evidence;

/**
 * Builds a structured, deterministic A1 input payload for a review candidate.
 *
 * Strictly does NOT call any external AI/LLM API and does NOT auto-confirm
 * candidates as tentative KARI or formal specs.
 */
final class A1CandidateInputBuilder
{
    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $evidenceResult  Output of `CandidateEvidenceMatcher::match()`
     * @param  array<string, mixed>  $snapshot
     * @param  array{enclosing_node: ?string, called_by: list<string>, calls: list<string>}  $usageRelations
     * @param  array<string, mixed>|null  $precedentGuidance  Output of `PrecedentMatcher::match()` (method reference only; never facts)
     * @return array<string, mixed>
     */
    public function build(
        array $candidate,
        array $evidenceResult,
        array $snapshot,
        array $usageRelations,
        ?array $precedentGuidance = null,
    ): array {
        $originInfo = is_array($candidate['origin_info'] ?? null) ? $candidate['origin_info'] : [];
        $originSymbol = (string) ($originInfo['symbol'] ?? $candidate['token'] ?? '');
        $originValue = $originInfo['value'] ?? null;
        $status = (string) $evidenceResult['assessment_status'];

        $whatIsUndecided = match ($status) {
            'conflicting_evidence' => "実装値 {$originSymbol}".($originValue !== null ? " (= {$originValue})" : '').' について、同版・同対象の根拠間で記載が相反・競合している。片方を勝手に採用せず、正式な値・単位・条件の確認が必要。',
            'formal_agreed' => "実装値 {$originSymbol}".($originValue !== null ? " (= {$originValue})" : '').' については同版・同対象の文書に正式合意の記載がある。念のため対象範囲と現行仕様への一致を確認し、仮置き対象から外してよいか判断が必要。',
            'technical_non_spec' => "実装値 {$originSymbol}".($originValue !== null ? " (= {$originValue})" : '').' については技術パラメータであり業務仕様の暫定値ではない旨の記載がある。業務確認が不要か人手確認が必要。',
            'undecided' => "実装値 {$originSymbol}".($originValue !== null ? " (= {$originValue})" : '').' が同版・同対象の記録で未決／仮置きと記載されており、正式値・承認状況が未確定。',
            default => "実装値 {$originSymbol}".($originValue !== null ? " (= {$originValue})" : '').' は比較条件で使用されているが、同版・同対象の根拠文書が不足しているため、正式仕様か仮置きかが未確定。',
        };

        $payload = [
            'schema_version' => 'a1_candidate_input_v1',
            'external_ai_called' => false,
            'auto_confirmed' => false,
            'requires_human_confirmation' => true,
            'assessment_status' => $status,
            'status_label' => $evidenceResult['status_label'],
            'what_is_undecided' => $whatIsUndecided,
            'question_scope' => is_array($candidate['question_scope'] ?? null) ? $candidate['question_scope'] : [
                'mode' => 'default',
                'target_origin_symbol' => $originSymbol,
                'target_comparison_expression' => $candidate['comparison']['expression'] ?? $candidate['full_line_quote'] ?? '',
                'target_file' => $candidate['file'] ?? null,
                'target_line' => $candidate['start_line'] ?? null,
                'target_offset' => $candidate['start_offset'] ?? null,
                'target_version' => $evidenceResult['target_version_used'] ?? ($snapshot['revision'] ?? null),
                'sibling_candidates_excluded' => [],
                'scope_instruction' => '質問対象はこの候補の未決仕様のみに限定し、無関係な周辺条件を根拠なく追加質問しないこと。',
            ],
            'current_implementation' => [
                'file' => $candidate['file'] ?? null,
                'start_line' => $candidate['start_line'] ?? null,
                'end_line' => $candidate['end_line'] ?? null,
                'start_offset' => $candidate['start_offset'] ?? null,
                'end_offset' => $candidate['end_offset'] ?? null,
                'match_kind' => $candidate['match_kind'] ?? 'direct',
                'origin_symbol' => $originSymbol,
                'origin_value' => $originValue,
                'origin_status' => $originInfo['status'] ?? 'unresolved',
                'origin_location' => $originInfo['location'] ?? null,
                'via' => $candidate['via'] ?? null,
                'comparison_operator' => $candidate['operator'] ?? null,
                'comparison_side' => $candidate['side'] ?? null,
                'comparison_expression' => $candidate['comparison']['expression'] ?? $candidate['full_line_quote'] ?? '',
                'target_version' => $evidenceResult['target_version_used'] ?? ($snapshot['revision'] ?? null),
                'target_scope' => $evidenceResult['target_scope_used'],
                'commit_sha' => $snapshot['full_revision'] ?? null,
                'import_id' => $snapshot['import_id'] ?? null,
                'graph_run_id' => $snapshot['graph_run_id'] ?? null,
            ],
            'usage' => [
                'enclosing_scope' => $candidate['enclosing_scope'] ?? null,
                'enclosing_node' => $usageRelations['enclosing_node'],
                'called_by' => $usageRelations['called_by'],
                'calls' => $usageRelations['calls'],
                'comparison_snippet' => $candidate['full_line_quote'] ?? '',
            ],
            'verification_separation' => [
                'g7_code_verification' => [
                    'verified' => (bool) ($candidate['g7_verified'] ?? false),
                    'outcome' => $candidate['g7_outcome'] ?? 'unverified',
                    'classification' => $candidate['g7_classification'] ?? null,
                    'scope' => 'php_code_position_quote_version_only',
                    'note' => 'G7 は PHP ソース上の位置・引用・版・包含ノードのみを検証し、設定値の意味や業務上の仮置き有無は保証しない。',
                ],
                'config_origin_verification' => $evidenceResult['config_origin_check'],
            ],
            'evidences' => $evidenceResult['usable_evidences'],
            'excluded_or_mismatched_evidences' => $evidenceResult['excluded_evidences'],
            'missing_information' => $evidenceResult['missing_information'],
            'reference_precedents' => $precedentGuidance === null ? [
                'status' => 'no_match',
                'match_count' => 0,
                'matched_precedents' => [],
                'next_checks' => [],
                'facts_transferable' => false,
                'note' => '該当する過去事例なし（正常）。確認方法は今回の根拠から判断してください。',
            ] : [
                'status' => $precedentGuidance['status'] ?? 'no_match',
                'match_count' => $precedentGuidance['match_count'] ?? 0,
                'matched_precedents' => $precedentGuidance['matched_precedents'] ?? [],
                'next_checks' => $precedentGuidance['next_checks'] ?? [],
                'facts_transferable' => false,
                'note' => '過去の確認方法（根拠種別・確認条件・質問形式）の参考情報のみ。過去の正式値や合意を今回の案件の事実として転用しないこと。',
            ],
        ];

        $canonical = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload['input_hash'] = hash('sha256', $canonical);

        return $payload;
    }
}
