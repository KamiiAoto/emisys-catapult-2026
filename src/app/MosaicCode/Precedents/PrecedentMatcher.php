<?php

declare(strict_types=1);

namespace App\MosaicCode\Precedents;

use App\Models\ReviewPrecedent;

/**
 * 新規 G3 候補の共通構造・値の役割（value_role）から類似する過去事例を検索し、
 * 過去の評価履歴（役立った / 役立たなかった）を反映した順位・提示内容で返す。
 *
 * - 役割が 'unknown' の場合は無理に一致・不一致ペナルティを付けず不明として扱う。
 * - 異なる既知の役割（例：time_boundary と technical_guard）が混同されないようペナルティを付与。
 * - 過去の正式値・合意内容・内部メモ（developer_note）は一切転用しない（facts_transferable=false）。
 * - 評価蓄積で順位・提示は変えても、自動確定・自動除外は行わない。
 */
final class PrecedentMatcher
{
    public const MIN_SCORE = 6;

    public const ROLE_MATCH_BONUS = 4;

    public const ROLE_MISMATCH_PENALTY = -3;

    public const MAX_FEEDBACK_ADJUSTMENT = 4;

    private const WEIGHTS = [
        'origin_kind' => 2,
        'match_kind' => 2,
        'usage_shape' => 3,
        'operator_family' => 1,
        'value_kind' => 1,
        'evidence_pattern' => 2,
        'version_relation' => 1,
    ];

    public function __construct(
        private readonly PrecedentStructureExtractor $extractor = new PrecedentStructureExtractor,
    ) {}

    /**
     * @param  array<string, mixed>  $candidate
     * @param  iterable<ReviewPrecedent>  $precedents
     * @param  array<string, mixed>|null  $rolePrediction  補助役割推定（高/中信頼かつ固定規則 unknown 時のみ +2 の補助加点）
     * @return array{
     *   status: 'matched'|'no_match',
     *   query_structure: array<string, mixed>,
     *   match_count: int,
     *   matched_precedents: list<array<string, mixed>>,
     *   next_checks: list<array{kind: string, text: string}>,
     *   facts_transferable: false,
     *   auto_confirmed: false,
     *   auto_excluded: false,
     *   requires_human_confirmation: true
     * }
     */
    public function match(array $candidate, iterable $precedents, int $limit = 3, ?array $rolePrediction = null, ?int $projectId = null): array
    {
        $sig = $this->extractor->extract($candidate);
        $candidateRole = $sig['value_role'];
        $auxRole = null;
        if ($candidateRole === 'unknown'
            && is_array($rolePrediction)
            && in_array($rolePrediction['confidence_status'] ?? '', ['high', 'medium'], true)
            && is_string($rolePrediction['predicted_role'] ?? null)
            && $rolePrediction['predicted_role'] !== ''
            && $rolePrediction['predicted_role'] !== 'unknown') {
            $auxRole = $rolePrediction['predicted_role'];
        }
        $maxBaseScore = array_sum(self::WEIGHTS) + self::ROLE_MATCH_BONUS;
        $scored = [];

        foreach ($precedents as $p) {
            $baseScore = 0;
            $reasons = [];
            $coreHits = 0;

            foreach (self::WEIGHTS as $field => $weight) {
                $pVal = (string) $p->getAttribute($field);
                $cVal = $sig[$field];
                if ($cVal !== '' && $pVal === $cVal) {
                    $baseScore += $weight;
                    $reasons[] = "{$field}:{$cVal}";
                    if (in_array($field, ['origin_kind', 'match_kind', 'usage_shape', 'evidence_pattern'], true)) {
                        $coreHits++;
                    }
                }
            }

            // Role-aware matching: unknown role gets neutral 0; auxiliary v2 prediction gives soft +2 only (no penalty)
            $pRole = (string) ($p->getAttribute('value_role') ?? 'unknown');
            if ($candidateRole !== 'unknown' && $pRole !== 'unknown') {
                if ($candidateRole === $pRole) {
                    $baseScore += self::ROLE_MATCH_BONUS;
                    $reasons[] = "value_role:{$pRole}(+4)";
                    $coreHits++;
                } else {
                    $baseScore += self::ROLE_MISMATCH_PENALTY;
                    $reasons[] = "value_role_mismatch:{$pRole}!={$candidateRole}(-3)";
                }
            } elseif ($auxRole !== null && $pRole === $auxRole) {
                $baseScore += 2;
                $reasons[] = "aux_predicted_role:{$auxRole}(+2)";
                $coreHits++;
            }

            if ($baseScore < self::MIN_SCORE || $coreHits < 2) {
                continue;
            }

            $feedback = $this->summarizeFeedback($p, $projectId);
            $effectiveScore = max(0, $baseScore + $feedback['adjustment']);

            $scored[] = [
                'effective_score' => $effectiveScore,
                'base_score' => $baseScore,
                'presentation_status' => $feedback['presentation_status'],
                'record' => $this->toReferenceEntry($p, $baseScore, $effectiveScore, $maxBaseScore, $reasons, $feedback, $projectId),
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($b['effective_score'] !== $a['effective_score']) {
                return $b['effective_score'] <=> $a['effective_score'];
            }
            if ($b['base_score'] !== $a['base_score']) {
                return $b['base_score'] <=> $a['base_score'];
            }

            return ($b['record']['id'] ?? 0) <=> ($a['record']['id'] ?? 0);
        });

        $top = array_map(static fn (array $item): array => $item['record'], array_slice($scored, 0, max(1, $limit)));

        $nextChecks = $this->buildNextChecks($top);

        return [
            'status' => $top === [] ? 'no_match' : 'matched',
            'query_structure' => $sig,
            'match_count' => count($top),
            'matched_precedents' => $top,
            'next_checks' => $nextChecks,
            'facts_transferable' => false,
            'auto_confirmed' => false,
            'auto_excluded' => false,
            'requires_human_confirmation' => true,
        ];
    }

    /**
     * @return array{
     *   helpful_count: int,
     *   not_helpful_count: int,
     *   net_feedback: int,
     *   adjustment: int,
     *   presentation_status: 'recommended'|'neutral'|'deprioritized',
     *   recent_history: list<array{id: int, verdict: string, source_candidate_id: ?int, created_at: ?string}>
     * }
     */
    public function summarizeFeedback(ReviewPrecedent $p, ?int $projectId): array
    {
        $rows = $p->relationLoaded('feedbacks') ? $p->feedbacks : $p->feedbacks()->get();
        $helpful = 0;
        $notHelpful = 0;
        $history = [];

        foreach ($rows as $row) {
            if ($row->verdict === 'helpful') {
                $helpful++;
            } elseif ($row->verdict === 'not_helpful') {
                $notHelpful++;
            }
            if ($projectId !== null && (int) $row->project_id === $projectId && count($history) < 5) {
                $history[] = [
                    'id' => (int) $row->id,
                    'verdict' => (string) $row->verdict,
                    'source_candidate_id' => $row->source_candidate_id !== null ? (int) $row->source_candidate_id : null,
                    'created_at' => $row->created_at->toIso8601String(),
                ];
            }
        }

        $net = $helpful - $notHelpful;
        $adjustment = max(-self::MAX_FEEDBACK_ADJUSTMENT, min(self::MAX_FEEDBACK_ADJUSTMENT, $net * 2));

        $status = 'neutral';
        if ($notHelpful > 0 && ($helpful === 0 || $net <= -1)) {
            $status = 'deprioritized';
        } elseif ($helpful > 0 && $net > 0) {
            $status = 'recommended';
        }

        return [
            'helpful_count' => $helpful,
            'not_helpful_count' => $notHelpful,
            'net_feedback' => $net,
            'adjustment' => $adjustment,
            'presentation_status' => $status,
            'recent_history' => $history,
        ];
    }

    /**
     * 過去の正式値・合意・developer_note を除外し、確認方法のパターン＋評価による順位理由を返す。
     *
     * @param  list<string>  $reasons
     * @param  array{
     *   helpful_count: int,
     *   not_helpful_count: int,
     *   net_feedback: int,
     *   adjustment: int,
     *   presentation_status: 'recommended'|'neutral'|'deprioritized',
     *   recent_history: list<array{id: int, verdict: string, source_candidate_id: ?int, created_at: ?string}>
     * }  $feedback
     * @return array<string, mixed>
     */
    private function toReferenceEntry(
        ReviewPrecedent $p,
        int $baseScore,
        int $effectiveScore,
        int $maxBaseScore,
        array $reasons,
        array $feedback,
        ?int $projectId,
    ): array {
        $adjSign = $feedback['adjustment'] >= 0 ? '+'.$feedback['adjustment'] : (string) $feedback['adjustment'];
        $statusLabel = match ($feedback['presentation_status']) {
            'recommended' => '上位表示（高評価実績）',
            'deprioritized' => '下位表示（低評価あり）',
            default => '通常表示（評価なし/均衡）',
        };
        $rankingNote = "構造スコア {$baseScore} ＋ 評価補正 {$adjSign}（役立った {$feedback['helpful_count']} / 役立たなかった {$feedback['not_helpful_count']}）→ 総合 {$effectiveScore}［{$statusLabel}］";

        return [
            'id' => $p->id,
            'can_edit' => $p->canEditInProject($projectId),
            'title' => $p->title,
            'score' => $effectiveScore,
            'base_score' => $baseScore,
            'feedback_adjustment' => $feedback['adjustment'],
            'max_score' => $maxBaseScore,
            'ranking_change_note' => $rankingNote,
            'match_reasons' => $reasons,
            'matched_structure' => [
                'origin_kind' => $p->origin_kind,
                'match_kind' => $p->match_kind,
                'operator_family' => $p->operator_family,
                'value_kind' => $p->value_kind,
                'usage_shape' => $p->usage_shape,
                'value_role' => (string) ($p->getAttribute('value_role') ?? 'unknown'),
                'evidence_pattern' => $p->evidence_pattern,
                'version_relation' => $p->version_relation,
            ],
            'feedback_summary' => $feedback,
            ...($p->is_synthetic || ($projectId !== null && (int) $p->project_id === $projectId) ? [
                'candidate_disposition' => $p->candidate_disposition,
                'spec_decision_status' => $p->spec_decision_status,
                'code_reflection_status' => $p->code_reflection_status,
            ] : []),
            'effective_evidence_types' => $p->effective_evidence_types,
            'conditions_to_verify' => $p->conditions_to_verify,
            'question_pattern' => $p->question_pattern,
            'is_synthetic' => (bool) $p->is_synthetic,
            'role_source' => (string) ($p->getAttribute('role_source') ?? 'human'),
            'is_reference_pattern_only' => true,
            'facts_transferable' => false,
            'auto_confirmed' => false,
            'auto_excluded' => false,
            'requires_human_confirmation' => true,
        ];
    }

    /**
     * 高評価・通常評価の事例から先に提示し、低評価のみの事例は他がある場合は前面に出さない。
     *
     * @param  list<array<string, mixed>>  $matched
     * @return list<array{kind: string, text: string}>
     */
    private function buildNextChecks(array $matched): array
    {
        $hasPreferred = false;
        foreach ($matched as $entry) {
            if (($entry['feedback_summary']['presentation_status'] ?? 'neutral') !== 'deprioritized') {
                $hasPreferred = true;
                break;
            }
        }

        $items = [];
        $seen = [];

        foreach ($matched as $entry) {
            $pres = (string) ($entry['feedback_summary']['presentation_status'] ?? 'neutral');
            if ($hasPreferred && $pres === 'deprioritized') {
                continue;
            }
            $prefix = $pres === 'deprioritized' ? '[低評価あり・要確認] ' : '';

            foreach ($entry['effective_evidence_types'] ?? [] as $evType) {
                $text = "{$prefix}根拠確認: {$evType}（今回の対象版・対象範囲で照合）";
                if (! isset($seen[$text])) {
                    $seen[$text] = true;
                    $items[] = ['kind' => 'evidence', 'text' => $text];
                }
            }
            foreach ($entry['conditions_to_verify'] ?? [] as $cond) {
                $text = $prefix.(string) $cond;
                if (trim((string) $cond) !== '' && ! isset($seen[$text])) {
                    $seen[$text] = true;
                    $items[] = ['kind' => 'condition', 'text' => $text];
                }
            }
            if (is_string($entry['question_pattern'] ?? null) && trim($entry['question_pattern']) !== '') {
                $text = "{$prefix}質問形式の参考: ".trim($entry['question_pattern']);
                if (! isset($seen[$text])) {
                    $seen[$text] = true;
                    $items[] = ['kind' => 'question_pattern', 'text' => $text];
                }
            }
        }

        return $items;
    }
}
