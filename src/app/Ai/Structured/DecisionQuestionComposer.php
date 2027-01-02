<?php

declare(strict_types=1);

namespace App\Ai\Structured;

/**
 * 構造化された決定事項（`DecisionSpec`）から、
 * - 単純な決定事項（`route_mode = 'direct_template'`）：外部 AI 不要で直接質問案を組み立てる。
 * - 複雑・相反する根拠（`route_mode = 'use_ai'`）：AI へ渡す識別子非露出の補助ペイロードを組み立てる。
 *
 * どちらの経路も既存の `StructuredQuestionValidator`（無変更）と確認・編集・送信経路を通す。
 */
final class DecisionQuestionComposer
{
    public const DIRECT_PROVIDER = 'decision-direct-template';

    public const DIRECT_MODEL = 'deterministic-v1';

    public const DIRECT_PROMPT_VERSION = 'decision-spec-direct-v1';

    public function __construct(
        private readonly StructuredQuestionValidator $validator = new StructuredQuestionValidator,
    ) {}

    /**
     * 単純な決定事項（`route_mode === 'direct_template'`）から直接質問案を組み立て、
     * 既存の `StructuredQuestionValidator` で検証済みの `StructuredQuestionResult` を返す。
     *
     * @param  array<string, mixed>  $decisionSpec
     * @param  array<string, mixed>  $v2Input
     */
    public function composeDirect(array $decisionSpec, array $v2Input): StructuredQuestionResult
    {
        $subject = trim((string) ($decisionSpec['subject'] ?? '対象の設定'));
        $unit = trim((string) ($decisionSpec['unit'] ?? ''));
        $scope = is_array($decisionSpec['scope'] ?? null) ? array_values(array_filter($decisionSpec['scope'], 'is_string')) : [];
        $provisional = $decisionSpec['provisional_value'] ?? null;
        $role = $decisionSpec['internal_binding']['predicted_role'] ?? null;

        // 対象範囲が根拠にある場合のみ自然な前置きにする
        $scopePrefix = $scope !== [] ? implode('・', $scope).'の' : '';
        if ($role === 'step_unit' && $unit === '分') {
            $question = "{$scopePrefix}{$subject}は、正式には何分刻みにしますか？";
        } elseif ($unit !== '') {
            $question = "{$scopePrefix}{$subject}は、正式には何{$unit}にしますか？";
        } else {
            $question = "{$scopePrefix}{$subject}について、正式な値をご教示ください。";
        }

        if ($provisional !== null && $provisional !== '') {
            $unitSuffix = $unit !== '' ? " {$unit}" : '';
            $question .= "（現在は暫定で {$provisional}{$unitSuffix} としています）";
        }

        // 根拠のない値は捏造しない。分刻み（step_unit + 分）のみ一般的な60分の約数を候補提示。
        $options = [];
        if ($role === 'step_unit' && $unit === '分') {
            foreach (['15', '30', '60'] as $min) {
                $options[] = ['label' => "{$min} 分", 'value' => $min, 'kind' => 'suggested'];
            }
        }

        $rawJson = json_encode([
            'outcome' => 'question_needed',
            'draft_question' => $question,
            'suggested_options' => $options,
            'no_question_reason' => null,
            'warnings' => is_array($decisionSpec['missing_or_ambiguous'] ?? null)
                ? array_values(array_filter($decisionSpec['missing_or_ambiguous'], 'is_string'))
                : [],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $this->validator->validate(
            rawJson: $rawJson,
            structuredInput: $v2Input,
            provider: self::DIRECT_PROVIDER,
            model: self::DIRECT_MODEL,
            promptVersion: self::DIRECT_PROMPT_VERSION,
            externalAiCalled: false,
        );
    }

    /**
     * 複雑・相反ケースで AI へ渡すための、決定事項中心の軽量ペイロード（内部識別子 0%）。
     *
     * @param  array<string, mixed>  $decisionSpec
     * @return array<string, mixed>
     */
    public function buildAiPayload(array $decisionSpec): array
    {
        $payload = [
            'status' => (string) ($decisionSpec['assessment_status'] ?? 'undecided'),
            'decision_spec' => [
                'subject' => (string) ($decisionSpec['subject'] ?? ''),
                'decision_item' => (string) ($decisionSpec['decision_item'] ?? ''),
                'unit' => (string) ($decisionSpec['unit'] ?? ''),
                'scope' => is_array($decisionSpec['scope'] ?? null) ? $decisionSpec['scope'] : [],
                'provisional_value' => $decisionSpec['provisional_value'] ?? null,
            ],
            'evidences' => is_array($decisionSpec['evidence_quotes'] ?? null) ? $decisionSpec['evidence_quotes'] : [],
        ];

        return $payload;
    }
}
