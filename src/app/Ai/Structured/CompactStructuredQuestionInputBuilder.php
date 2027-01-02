<?php

declare(strict_types=1);

namespace App\Ai\Structured;

/**
 * 既存の構造化 A1 入力（`A1CandidateInputBuilder::build()` / v2）を、
 * 外部 AI 送信用に軽量投影するビルダー（`a1_candidate_input_v3`）。
 *
 * 構造認識・事例学習・G7・QuestionPurposeRouter は変更せずそのまま維持し、
 * AI へ渡すデータのみ以下の 4 要素へ絞り込む:
 * 1. 決めるべき仕様（status + decision [+ 必要時のみ scope_note]）
 * 2. 現行の仮値と使用箇所（current: value + snippet）
 * 3. 適用可能な根拠（evidences: usable_for_current_target === true のみ）
 * 4. 必要な場合のみ類似事例の確認観点（check_hints: 定型・人工テンプレートのみなら省略）
 *
 * 内部識別子・分類スコア・グラフ全体・無関係/除外根拠・参考事例の全文は送らない。
 */
final class CompactStructuredQuestionInputBuilder
{
    public const SCHEMA_VERSION = 'a1_candidate_input_v3';

    /** @var list<string> 汎用テンプレートのみで情報価値の低い定型文 */
    private const BOILERPLATE_HINTS = [
        '今回の対象版・対象業務の仕様書で実際の役割を確認してください',
        '正式な値・単位・適用条件をご教示ください。',
        '人工教師パターン（実案件根拠なし）',
    ];

    /**
     * @param  array<string, mixed>  $v2Input  `A1CandidateInputBuilder::build()` 形式の配列
     * @return array<string, mixed> 外部 AI 送信用軽量ペイロード（`schema_version` / `input_hash` を含まない純ペイロード）
     */
    public function projectForAi(array $v2Input): array
    {
        $status = (string) ($v2Input['assessment_status'] ?? 'insufficient_evidence');
        $decision = $this->cleanDecision((string) ($v2Input['what_is_undecided'] ?? ''));

        $impl = is_array($v2Input['current_implementation'] ?? null) ? $v2Input['current_implementation'] : [];
        $usage = is_array($v2Input['usage'] ?? null) ? $v2Input['usage'] : [];
        $currentValue = $impl['origin_value'] ?? null;
        $snippet = trim((string) ($usage['comparison_snippet'] ?? ''));
        if ($snippet === '' && isset($impl['comparison_expression']) && is_string($impl['comparison_expression'])) {
            $snippet = trim($impl['comparison_expression']);
        }

        $current = [];
        if ($currentValue !== null && $currentValue !== '') {
            $current['value'] = (string) $currentValue;
        }
        if ($snippet !== '') {
            $current['snippet'] = $snippet;
        }

        $payload = [
            'status' => $status,
            'decision' => $decision,
            'current' => $current,
        ];

        // 同一行などに別候補が存在する場合のみ 1 行でスコープを限定
        $scope = is_array($v2Input['question_scope'] ?? null) ? $v2Input['question_scope'] : [];
        $siblings = is_array($scope['sibling_candidates_excluded'] ?? null) ? $scope['sibling_candidates_excluded'] : [];
        if ($siblings !== []) {
            $payload['scope_note'] = '対象箇所のみを確認し、同じ行・周辺の別条件は質問に含めないこと。';
        }

        // 適用可能な根拠のみ抽出（パス・ハッシュ・照合スコア・除外根拠は送らない）
        $evidences = $this->compactEvidences(
            is_array($v2Input['evidences'] ?? null) ? $v2Input['evidences'] : [],
            includeStance: $status === 'conflicting_evidence',
        );
        if ($evidences !== []) {
            $payload['evidences'] = $evidences;
        }

        // 非定型かつ有用な類似事例の確認観点がある場合のみ付与
        $checkHints = $this->extractCheckHints(
            is_array($v2Input['reference_precedents'] ?? null) ? $v2Input['reference_precedents'] : null,
        );
        if ($checkHints !== []) {
            $payload['check_hints'] = $checkHints;
        }

        return $payload;
    }

    /**
     * 監査・比較用にメタ情報（版・対象hash）と軽量ペイロードを分離したレコードを返す。
     *
     * @param  array<string, mixed>  $v2Input
     * @return array{schema_version: string, source_input_hash: ?string, ai_payload: array<string, mixed>}
     */
    public function buildEnvelope(array $v2Input): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'source_input_hash' => isset($v2Input['input_hash']) && is_string($v2Input['input_hash'])
                ? $v2Input['input_hash']
                : null,
            'ai_payload' => $this->projectForAi($v2Input),
        ];
    }

    private function cleanDecision(string $raw): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw);
        // 内部シンボル表記（self::CONST / $var）が先頭に重複する場合に抑制し、顧客質問への露出リスクも下げる
        $text = preg_replace('/\bself::[A-Za-z_][A-Za-z0-9_]*\s*/', '', $text) ?? $text;
        $text = preg_replace('/\$[A-Za-z_][A-Za-z0-9_]*\s*/', '', $text) ?? $text;
        $text = preg_replace('/\(\s*=\s*([^)]+)\)/', '$1', $text) ?? $text;
        $text = trim(preg_replace('/\s{2,}/u', ' ', $text) ?? $text);

        return $text !== '' ? $text : trim($raw);
    }

    /**
     * @param  array<int, mixed>  $rawEvidences
     * @return list<array<string, string>>
     */
    private function compactEvidences(array $rawEvidences, bool $includeStance): array
    {
        $out = [];
        foreach ($rawEvidences as $ev) {
            if (! is_array($ev)) {
                continue;
            }
            if (($ev['usable_for_current_target'] ?? true) !== true) {
                continue;
            }
            $title = trim((string) ($ev['title'] ?? ''));
            $quote = $this->stripEvidenceMetadata((string) ($ev['quote'] ?? ''));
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
     * Markdown 見出し行（title と重複）と `- version:` / `- scope:` メタ行を除去し、本文のみ残す。
     */
    private function stripEvidenceMetadata(string $quote): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $quote);
        if (! is_array($lines)) {
            return trim($quote);
        }
        $kept = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (str_starts_with($trimmed, '#')) {
                continue;
            }
            if (preg_match('/^-\s*(?:version|scope|status|owner|date)\s*:/i', $trimmed) === 1) {
                continue;
            }
            $kept[] = $trimmed;
        }

        return implode("\n", $kept);
    }

    /**
     * 非人工事例または定型文でない具体的な確認観点だけを最大 3 件まで抽出する。
     * 人工教師テンプレートの汎用定型文のみの場合は空配列を返し、入力サイズと指示ノイズを削減する。
     *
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
            // 過去の正式値・合意の転用を防ぎつつ、非人工事例または非定型の観点のみ採用
            $isSynthetic = (bool) ($prec['is_synthetic'] ?? false);
            $conditions = is_array($prec['conditions_to_verify'] ?? null) ? $prec['conditions_to_verify'] : [];
            foreach ($conditions as $cond) {
                if (! is_string($cond)) {
                    continue;
                }
                $c = trim($cond);
                if ($c === '' || $this->isBoilerplate($c)) {
                    continue;
                }
                if ($isSynthetic && ! $this->hasConcreteHint($c)) {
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
                ? trim($prec['question_pattern'])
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
