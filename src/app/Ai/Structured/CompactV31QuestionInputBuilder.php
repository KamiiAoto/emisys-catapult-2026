<?php

declare(strict_types=1);

namespace App\Ai\Structured;

/**
 * 内部反映情報（`internal_binding`）と外部 AI 送信データ（`ai_payload`）を完全分離する
 * A1 軽量入力版 v3.1（`a1_candidate_input_v3_1`）。
 *
 * - 内部（`internal_binding`）：ファイル・行・バイト位置・シンボル・ノード・版・ハッシュをそのまま保持し、
 *   回答が返った後に開発者が反映箇所を特定できる状態を維持する。
 * - 外部 AI 送信用（`ai_payload`）：定数名・変数名・クラス名・PHP スニペットを一切含めず、
 *   値の役割・用途と根拠本文の業務条件（部屋別料金表など）だけを渡す。
 * - 現行の `StructuredQuestionValidator`・`QuestionPurposeRouter`・構造認識・G7・事例学習は変更しない。
 */
final class CompactV31QuestionInputBuilder
{
    public const SCHEMA_VERSION = 'a1_candidate_input_v3_1';

    /** @var list<string> 汎用テンプレートのみで情報価値の低い定型文 */
    private const BOILERPLATE_HINTS = [
        '今回の対象版・対象業務の仕様書で実際の役割を確認してください',
        '正式な値・単位・適用条件をご教示ください。',
        '人工教師パターン（実案件根拠なし）',
    ];

    public function __construct(
        private readonly BusinessTermSanitizer $sanitizer = new BusinessTermSanitizer,
    ) {}

    /**
     * 外部 AI 送信用ペイロード（内部識別子・コード断片 0%）。
     *
     * @param  array<string, mixed>  $v2Input  `A1CandidateInputBuilder::build()` 形式の配列
     * @return array<string, mixed>
     */
    public function projectForAi(array $v2Input, ?string $predictedRole = null): array
    {
        $status = (string) ($v2Input['assessment_status'] ?? 'insufficient_evidence');
        $impl = is_array($v2Input['current_implementation'] ?? null) ? $v2Input['current_implementation'] : [];
        $usage = is_array($v2Input['usage'] ?? null) ? $v2Input['usage'] : [];

        $operator = isset($impl['comparison_operator']) && is_string($impl['comparison_operator'])
            ? $impl['comparison_operator']
            : null;
        $snippet = (string) ($usage['comparison_snippet'] ?? ($impl['comparison_expression'] ?? ''));
        $usageSummary = $this->sanitizer->describeUsage($operator, $snippet, $predictedRole);

        $evidences = $this->compactSanitizedEvidences(
            is_array($v2Input['evidences'] ?? null) ? $v2Input['evidences'] : [],
            includeStance: $status === 'conflicting_evidence',
        );

        $targetLabel = $this->sanitizer->deriveTargetLabel($evidences, $predictedRole);
        $decision = $this->buildDecision($status, $targetLabel, (string) ($v2Input['what_is_undecided'] ?? ''));

        $current = ['usage' => $usageSummary];
        if (isset($impl['origin_value']) && $impl['origin_value'] !== '') {
            $current = ['value' => (string) $impl['origin_value']] + $current;
        }

        $payload = [
            'status' => $status,
            'target' => $targetLabel,
            'decision' => $decision,
            'current' => $current,
        ];

        $scope = is_array($v2Input['question_scope'] ?? null) ? $v2Input['question_scope'] : [];
        $siblings = is_array($scope['sibling_candidates_excluded'] ?? null) ? $scope['sibling_candidates_excluded'] : [];
        if ($siblings !== []) {
            $payload['scope_note'] = '対象箇所のみを確認し、同じ行・周辺の別条件は質問に含めないこと。';
        }

        if ($evidences !== []) {
            $payload['evidences'] = $evidences;
        }

        $checkHints = $this->extractCheckHints(
            is_array($v2Input['reference_precedents'] ?? null) ? $v2Input['reference_precedents'] : null,
        );
        if ($checkHints !== []) {
            $payload['check_hints'] = $checkHints;
        }

        return $payload;
    }

    /**
     * 開発者向けの内部反映バインディング情報（外部 AI へは絶対に送らない）。
     *
     * @param  array<string, mixed>  $v2Input
     * @return array<string, mixed>
     */
    public function buildInternalBinding(array $v2Input, ?string $predictedRole = null): array
    {
        $impl = is_array($v2Input['current_implementation'] ?? null) ? $v2Input['current_implementation'] : [];
        $scope = is_array($v2Input['question_scope'] ?? null) ? $v2Input['question_scope'] : [];
        $usage = is_array($v2Input['usage'] ?? null) ? $v2Input['usage'] : [];

        return [
            'source_input_hash' => $v2Input['input_hash'] ?? null,
            'target_candidate_id' => $scope['target_candidate_id'] ?? null,
            'file' => $impl['file'] ?? null,
            'start_line' => $impl['start_line'] ?? null,
            'end_line' => $impl['end_line'] ?? null,
            'start_offset' => $impl['start_offset'] ?? null,
            'end_offset' => $impl['end_offset'] ?? null,
            'origin_symbol' => $impl['origin_symbol'] ?? null,
            'origin_value' => $impl['origin_value'] ?? null,
            'origin_location' => $impl['origin_location'] ?? null,
            'via' => $impl['via'] ?? null,
            'enclosing_node' => $usage['enclosing_node'] ?? null,
            'target_version' => $impl['target_version'] ?? null,
            'target_scope' => $impl['target_scope'] ?? null,
            'commit_sha' => $impl['commit_sha'] ?? null,
            'import_id' => $impl['import_id'] ?? null,
            'graph_run_id' => $impl['graph_run_id'] ?? null,
            'predicted_role' => $predictedRole,
        ];
    }

    /**
     * 内部バインディングと外部 AI 送信用軽量ペイロードを明確に分離した封筒を返す。
     *
     * @param  array<string, mixed>  $v2Input
     * @return array{schema_version: string, internal_binding: array<string, mixed>, ai_payload: array<string, mixed>}
     */
    public function buildEnvelope(array $v2Input, ?string $predictedRole = null): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'internal_binding' => $this->buildInternalBinding($v2Input, $predictedRole),
            'ai_payload' => $this->projectForAi($v2Input, $predictedRole),
        ];
    }

    private function buildDecision(string $status, string $targetLabel, string $rawDecision): string
    {
        if ($status === 'conflicting_evidence') {
            $cleaned = $this->sanitizer->sanitizeText($rawDecision);

            return $cleaned !== '' ? $cleaned : "{$targetLabel}について、根拠間の記述が相反しているため正式仕様が未確定。";
        }
        $cleaned = $this->sanitizer->sanitizeText($rawDecision);
        if ($cleaned !== '' && ! BusinessTermSanitizer::containsInternalIdentifier($cleaned)) {
            $cleaned = preg_replace('/^実装値\s+/', "{$targetLabel}（現行の仮値 ", $cleaned) ?? $cleaned;
            if (str_contains($cleaned, '（現行の仮値 ') && str_contains($cleaned, ' が')) {
                $cleaned = preg_replace('/（現行の仮値 ([^ ]+) が/', '（現行の仮値 $1）が', $cleaned) ?? $cleaned;
            }

            return $cleaned;
        }

        return "{$targetLabel}の正式仕様が未確定。";
    }

    /**
     * @param  array<int, mixed>  $rawEvidences
     * @return list<array<string, string>>
     */
    private function compactSanitizedEvidences(array $rawEvidences, bool $includeStance): array
    {
        $out = [];
        foreach ($rawEvidences as $ev) {
            if (! is_array($ev) || ($ev['usable_for_current_target'] ?? true) !== true) {
                continue;
            }
            $title = $this->sanitizer->sanitizeText((string) ($ev['title'] ?? ''));
            $quote = $this->sanitizer->sanitizeEvidenceQuote((string) ($ev['quote'] ?? ''));
            if ($quote === '' && $title === '') {
                continue;
            }
            $item = [];
            if ($title !== '') {
                $item['title'] = $title;
            }
            if ($quote !== '') {
                $item['quote'] = $quote;
            }
            if ($includeStance && isset($ev['doc_stance']) && is_string($ev['doc_stance']) && $ev['doc_stance'] !== '') {
                $item['stance'] = $ev['doc_stance'];
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>|null  $referencePrecedents
     * @return list<string>
     */
    private function extractCheckHints(?array $referencePrecedents): array
    {
        if ($referencePrecedents === null) {
            return [];
        }
        $matched = is_array($referencePrecedents['matched_precedents'] ?? null)
            ? $referencePrecedents['matched_precedents']
            : [];

        $hints = [];
        foreach ($matched as $prec) {
            if (! is_array($prec)) {
                continue;
            }
            $isSynthetic = (bool) ($prec['is_synthetic'] ?? false);
            foreach (is_array($prec['conditions_to_verify'] ?? null) ? $prec['conditions_to_verify'] : [] as $cond) {
                if (! is_string($cond)) {
                    continue;
                }
                $c = $this->sanitizer->sanitizeText($cond);
                if ($c === '' || $this->isBoilerplate($c) || ($isSynthetic && ! $this->hasConcreteHint($c))) {
                    continue;
                }
                if (! in_array($c, $hints, true)) {
                    $hints[] = $c;
                }
                if (count($hints) >= 3) {
                    return $hints;
                }
            }
            $qPattern = isset($prec['question_pattern']) && is_string($prec['question_pattern'])
                ? $this->sanitizer->sanitizeText($prec['question_pattern'])
                : '';
            if ($qPattern !== '' && ! $this->isBoilerplate($qPattern) && ! $isSynthetic && ! in_array($qPattern, $hints, true)) {
                $hints[] = $qPattern;
                if (count($hints) >= 3) {
                    return $hints;
                }
            }
        }

        return $hints;
    }

    private function isBoilerplate(string $text): bool
    {
        foreach (self::BOILERPLATE_HINTS as $bp) {
            if ($text === $bp || str_contains($text, '人工教師パターン')) {
                return true;
            }
        }

        return false;
    }

    private function hasConcreteHint(string $text): bool
    {
        return mb_strlen($text) >= 6 && preg_match('/実際の役割を確認してください|正式な値・単位・適用条件をご教示ください/u', $text) !== 1;
    }
}
