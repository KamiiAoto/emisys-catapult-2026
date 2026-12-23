<?php

declare(strict_types=1);

namespace App\Ai\Structured;

/**
 * 外部 API を呼ばないオフライン質問生成プレビュー（Fake / 決定論的生成）。
 *
 * - 後続の Groq 実モデル確認では、同じ `StructuredQuestionPromptBuilder` と
 *   `StructuredQuestionValidator` に実トランスポートの出力 JSON をそのまま渡して検証できる。
 * - ここでは未承認 G3 候補のプレビュー UX・3 値分離・品質検証を安全に実証するため、
 *   構造化入力の根拠区分・実装値・比較条件・不足情報のみから JSON を生成する。
 * - 特定の変数名・業務名・値を暗記せず、内部識別子を質問文へ露出しない。
 */
final class OfflineStructuredQuestionGenerator
{
    public const PROVIDER = 'offline-fake';

    public const MODEL = 'deterministic-template-v1';

    public function __construct(
        private readonly StructuredQuestionValidator $validator = new StructuredQuestionValidator,
        private readonly QuestionPurposeRouter $router = new QuestionPurposeRouter,
    ) {}

    /**
     * @param  array<string, mixed>  $structuredInput
     */
    public function preview(array $structuredInput): StructuredQuestionResult
    {
        $routing = $this->router->route($structuredInput);
        if (! $routing['generate_customer_question']) {
            $evidenceCategory = match ($structuredInput['assessment_status'] ?? 'insufficient_evidence') {
                'undecided' => 'undecided',
                'formal_agreed' => 'formal_agreed',
                'technical_non_spec' => 'technical_non_spec',
                'conflicting_evidence' => 'conflicting_evidence',
                default => 'insufficient_evidence',
            };
            $inputHash = isset($structuredInput['input_hash']) && is_string($structuredInput['input_hash'])
                ? $structuredInput['input_hash']
                : null;
            $warnings = $routing['warning'] !== null ? [$routing['warning']] : [];
            $missing = is_array($structuredInput['missing_information'] ?? null) ? $structuredInput['missing_information'] : [];
            if (in_array('old_or_other_version_doc_only_found', $missing, true)) {
                $warnings[] = '旧版・別版の記録のみ見つかりました。現行版へ引き継ぐか開発者が確認してください。';
            }
            if (in_array('other_scope_doc_found_excluded', $missing, true)) {
                $warnings[] = '別対象の記録のみ見つかりました。適用対象を開発者が確認してください（自動除外しません）。';
            }
            if (in_array('config_origin_unresolved', $missing, true)) {
                $warnings[] = '設定値の由来が一意に解決できていません。設定ファイルの確認が必要です。';
            }

            return new StructuredQuestionResult(
                outcome: 'no_question',
                evidenceCategory: $evidenceCategory,
                draftQuestion: '',
                suggestedOptions: [],
                noQuestionReason: $routing['reason'],
                warnings: $warnings,
                qualityViolations: [],
                failureReason: null,
                provider: self::PROVIDER,
                model: self::MODEL,
                promptVersion: StructuredQuestionPromptBuilder::PROMPT_VERSION,
                inputHash: $inputHash,
                externalAiCalled: false,
                sendable: false,
                autoConfirmed: false,
                autoExcluded: false,
                requiresHumanConfirmation: true,
                purpose: $routing['purpose'],
                aiOutputSuppressed: false,
            );
        }

        $rawJson = $this->synthesizeJson($structuredInput);

        return $this->validator->validate(
            rawJson: $rawJson,
            structuredInput: $structuredInput,
            provider: self::PROVIDER,
            model: self::MODEL,
            promptVersion: StructuredQuestionPromptBuilder::PROMPT_VERSION,
            externalAiCalled: false,
        );
    }

    /**
     * @param  array<string, mixed>  $structuredInput
     */
    private function synthesizeJson(array $structuredInput): string
    {
        $status = (string) ($structuredInput['assessment_status'] ?? 'insufficient_evidence');
        $impl = is_array($structuredInput['current_implementation'] ?? null) ? $structuredInput['current_implementation'] : [];
        $evidences = is_array($structuredInput['evidences'] ?? null) ? $structuredInput['evidences'] : [];
        $excluded = is_array($structuredInput['excluded_or_mismatched_evidences'] ?? null) ? $structuredInput['excluded_or_mismatched_evidences'] : [];
        $missing = is_array($structuredInput['missing_information'] ?? null) ? $structuredInput['missing_information'] : [];
        $value = isset($impl['origin_value']) ? (string) $impl['origin_value'] : null;
        $label = $this->humanizePurpose($structuredInput);
        $targetVersion = isset($impl['target_version']) && is_string($impl['target_version']) ? $impl['target_version'] : null;

        if ($status === 'formal_agreed') {
            $reason = $targetVersion !== null
                ? "対象版（{$targetVersion}）の根拠文書に正式合意済みの記載があるため、現時点では追加の送付質問を作成しません。"
                : '根拠文書に正式合意済みの記載があるため、現時点では追加の送付質問を作成しません。';

            return $this->encode([
                'outcome' => 'no_question',
                'draft_question' => '',
                'suggested_options' => [],
                'no_question_reason' => $reason,
                'warnings' => [
                    '機械的な根拠分類だけでは仕様確定・候補除外をしません。該当箇所と適用範囲が現行仕様と一致しているか人手で確認してください。',
                ],
            ]);
        }

        if ($status === 'technical_non_spec') {
            return $this->encode([
                'outcome' => 'no_question',
                'draft_question' => '',
                'suggested_options' => [],
                'no_question_reason' => '根拠文書に純粋な技術パラメータであり業務仕様の暫定値ではない旨の記載があるため、現時点では追加の送付質問を作成しません。',
                'warnings' => [
                    '機械的な根拠分類だけでは除外を確定しません。業務上の制約へ影響しないか開発者側で確認してください。',
                ],
            ]);
        }

        if ($status === 'conflicting_evidence') {
            $conflicts = $this->extractConflictingQuotes($evidences);
            $detail = $conflicts !== [] ? implode(' / ', $conflicts) : '複数の根拠文書間で記載内容が分かれています';
            $valueNote = $value !== null ? "現在の実装値は「{$value}」です。" : '';

            return $this->encode([
                'outcome' => 'question_needed',
                'draft_question' => "{$label}の正式な値と単位・適用条件を教えてください。現在の根拠資料では記載が分かれており（{$detail}）、{$valueNote}片方を前提にせず確認したいです。",
                'suggested_options' => [],
                'no_question_reason' => null,
                'warnings' => [
                    '相反する根拠が見つかりました。片方を勝手に採用したり異なる単位を換算したりせず、必ず顧客または責任者へ確認してください。',
                ],
            ]);
        }

        $questionScope = is_array($structuredInput['question_scope'] ?? null) ? $structuredInput['question_scope'] : [];
        $hasExcludedSiblings = ($questionScope['mode'] ?? 'default') === 'single_candidate_only'
            && is_array($questionScope['sibling_candidates_excluded'] ?? null)
            && $questionScope['sibling_candidates_excluded'] !== [];

        if ($status === 'undecided') {
            $valuePhrase = $value !== null ? "（現在の仮実装値は「{$value}」）" : '';
            $unitHint = $this->inferUnitHint($value, $evidences);
            $question = "{$label}について、正式な値・単位・適用条件を教えてください{$valuePhrase}。{$unitHint}";

            $warnings = ['プレビュー（offline-fake）です。送信前に内容・表現を必ず開発者が確認してください。'];
            if ($hasExcludedSiblings) {
                $warnings[] = '同一行の別候補は今回の質問対象外として分離しています（必要な関連条件のみ追加確認してください）。';
            }
            if ($excluded !== []) {
                $warnings[] = '別版または別対象の記録が除外されています（混同しないようご確認ください）。';
            }

            return $this->encode([
                'outcome' => 'question_needed',
                'draft_question' => $question,
                'suggested_options' => [],
                'no_question_reason' => null,
                'warnings' => $warnings,
            ]);
        }

        // insufficient_evidence: never fabricate values or options!
        $warnings = ['同版・同対象の業務根拠が不足しているため、具体的な値や選択肢は作成していません。開発者側で仕様背景を補ってから送付可否を判断してください。'];
        if ($hasExcludedSiblings) {
            $warnings[] = '同一行の別候補は今回の質問対象外として分離しています（必要な関連条件のみ追加確認してください）。';
        }
        if (in_array('old_or_other_version_doc_only_found', $missing, true)) {
            $warnings[] = '旧版・別版の記録のみ見つかりました。現行版へ引き継ぐか確認が必要です。';
        }
        if (in_array('other_scope_doc_found_excluded', $missing, true)) {
            $warnings[] = '別対象の記録のみ見つかりました。今回の対象に適用しないようご注意ください。';
        }
        if (in_array('config_origin_unresolved', $missing, true)) {
            $warnings[] = '設定値の由来が一意に解決できていません。設定ファイルの確認が必要です。';
        }

        $valuePhrase = $value !== null ? "現在コード上では「{$value}」で比較されていますが、" : '';

        return $this->encode([
            'outcome' => 'question_needed',
            'draft_question' => "{$label}について、{$valuePhrase}同版・同対象の正式な根拠が見当たらないため、正式な値・単位・適用条件（または確定済みの仕様）をご教示ください。",
            'suggested_options' => [],
            'no_question_reason' => null,
            'warnings' => $warnings,
        ]);
    }

    /**
     * 内部識別子（UPPER_SNAKE_CASE / self:: / $var）を出さないよう、根拠文書の題名や汎用表現から用途を説明する。
     *
     * @param  array<string, mixed>  $structuredInput
     */
    private function humanizePurpose(array $structuredInput): string
    {
        $evidences = is_array($structuredInput['evidences'] ?? null) ? $structuredInput['evidences'] : [];
        foreach ($evidences as $ev) {
            if (! is_array($ev) || ! isset($ev['title']) || ! is_string($ev['title'])) {
                continue;
            }
            $title = trim($ev['title']);
            // Strip issue/PR prefixes & any internal identifiers in backticks or UPPER_SNAKE_CASE
            $clean = preg_replace('/^(?:Issue\s*#\d+|PR\s*#\d+|議事メモ)\s*[:：]\s*/iu', '', $title) ?? $title;
            $clean = preg_replace('/`[^`]+`/u', '', $clean) ?? $clean;
            $clean = preg_replace('/\b[A-Z][A-Z0-9]*_[A-Z0-9_]+\b/', '', $clean) ?? $clean;
            $clean = preg_replace('/（仮値）|\(仮値\)|が未決のため仮置き/u', '', $clean) ?? $clean;
            $clean = trim($clean);
            if ($clean !== '') {
                return "「{$clean}」に関する判定条件";
            }
        }

        $impl = is_array($structuredInput['current_implementation'] ?? null) ? $structuredInput['current_implementation'] : [];
        $matchKind = (string) ($impl['match_kind'] ?? 'direct');

        return match ($matchKind) {
            'config_hop' => '設定値で参照している比較条件',
            'literal_direct' => 'コード内に直接記述された比較条件',
            'local_var_hop' => '変数経由で使用している比較条件',
            default => 'コード内の比較条件',
        };
    }

    /**
     * @param  list<mixed>  $evidences
     */
    private function inferUnitHint(?string $value, array $evidences): string
    {
        if ($value !== null && preg_match('/\A\d{1,2}:\d{2}(?::\d{2})?\z/', $value) === 1) {
            return '時分（24時間表記など）や対象条件も含めてご回答ください。';
        }
        $joined = implode("\n", array_map(static fn (mixed $ev): string => is_array($ev) ? (string) ($ev['quote'] ?? '') : '', $evidences));
        if (str_contains($joined, '日前')) {
            return '何日前までか、起算時点（利用日・営業日等）と例外条件も含めてご回答ください。';
        }
        if (preg_match('/\d+\s*分|分刻み|分単位/u', $joined) === 1) {
            return '何分刻み（または別の時間単位）かをご回答ください。';
        }
        if (str_contains($joined, '件')) {
            return '何件までか、カウント対象・除外条件も含めてご回答ください。';
        }
        if (str_contains($joined, '日')) {
            return '何日間（または何日前まで）か、暦日・営業日の別も含めてご回答ください。';
        }

        return '該当する値・単位・例外条件をご回答ください。';
    }

    /**
     * @param  list<mixed>  $evidences
     * @return list<string>
     */
    private function extractConflictingQuotes(array $evidences): array
    {
        $items = [];
        foreach (array_slice($evidences, 0, 3) as $ev) {
            if (! is_array($ev)) {
                continue;
            }
            $path = (string) ($ev['path'] ?? '資料');
            $quote = trim((string) preg_replace('/\s+/u', ' ', (string) ($ev['quote'] ?? '')));
            if ($quote !== '') {
                $items[] = $path.': '.mb_substr($quote, 0, 60);
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
