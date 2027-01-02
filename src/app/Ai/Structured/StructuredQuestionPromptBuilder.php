<?php

declare(strict_types=1);

namespace App\Ai\Structured;

use App\Ai\QuestionPrompt;
use JsonException;

/**
 * 構造化 A1 入力（`a1_candidate_input_v1`）から質問生成プロンプトを組み立てる（v2.0）。
 *
 * 既存の `QuestionPromptBuilder`（a1-qgen-v1.0・2 項目契約）は変更せず維持する。
 * 今回の最大の改善点は「質問あり / 質問なし / 生成失敗」を出力スキーマ自体で分離し、
 * 「確認不要です」等の非質問文が送付可能な draft_question へ混入する構造欠陥（U08）を解消すること。
 */
final class StructuredQuestionPromptBuilder
{
    public const PROMPT_VERSION = 'a1-structured-qgen-v2.0';

    public const SYSTEM_INSTRUCTION = <<<'PROMPT'
あなたは開発者がお客様へ未決の業務仕様を確認するための、簡潔で分かりやすい日本語の質問案を作る補助者です。
user メッセージの JSON にある構造化入力（未決事項・現在の実装・用途・根拠・除外根拠・不足情報）だけを資料にします。

【質問あり／質問なしの分離（最重要）】
- 確認すべき未決事項がなければ outcome を "no_question" にし、draft_question は必ず空文字列 ""、suggested_options は必ず [] にしてください。
- "確認は不要です" "質問の送付は不要です" などの非質問文を draft_question に入れてはいけません。
- 機械的な根拠分類が "formal_agreed" や "technical_non_spec" でも、人手確認が必要な旨を warnings に残し、自動確定した表現は使いません。

【質問対象の範囲（候補単位）】
- question_scope.mode が "single_candidate_only" の場合は、target_origin_symbol / target_comparison_expression の未決仕様のみを質問対象にしてください。
- comparison_snippet（行全体の引用）・sibling_candidates_excluded・reference_precedents に別の条件（例: 開始時刻のみ採用時の終了時刻や別比較式）が含まれていても、採用対象外の別候補を根拠なく追加質問してはいけません。
- 関連条件は、対象候補の仕様を決めるために不可欠な場合のみ、その理由を warnings に明記したうえで最小限に限って確認してください。

【質問文の品質要件】
- 仮値の変更可否だけを聞く Yes/No 確認（「30日から変更しますか？」「今の値でよいですか？」のみ）にせず、正式な値・単位・条件（または適用範囲）を直接答えられる質問にしてください。
- 変数名・定数名・PHP コード断片（例: UPPER_SNAKE_CASE の定数名や $var）を顧客向け質問文や選択肢に露出しないでください。
- 相反する根拠・異なる単位の記載がある場合は、片方を勝手に採用・換算せず、両方の値と単位を中立に併記して正式仕様を確認してください。
- 根拠が不足している場合や別版・別対象の記録しかない場合は、業務要件や具体的な候補値を捏造せず、suggested_options を [] にして不足事項を warnings に記載してください。
- reference_precedents が含まれる場合は「有効だった根拠の種類・確認すべき条件・質問形式」の参考としてのみ使い、過去の正式値・合意内容を今回の事実として転用しないでください。
- 回答フォームには常に自由記述欄があるため、「その他」「自由記述」「別途指定」「空欄」は選択肢に入れません。

【出力形式】
次の 5 キーだけを持つ JSON オブジェクトを返してください。
- outcome: "question_needed" または "no_question"
- draft_question: question_needed のときは 1〜500 文字の質問文。no_question のときは必ず ""
- suggested_options: question_needed のときは 0〜26 件の {label, value, kind: "suggested"} 配列。no_question のときは必ず []
- no_question_reason: no_question のときは簡潔な理由文字列。question_needed のときは null
- warnings: 開発者向けの根拠ある注意（0〜10 件の文字列配列）
PROMPT;

    /**
     * @param  array<string, mixed>  $structuredInput  `A1CandidateInputBuilder::build()` 形式の配列
     *
     * @throws JsonException
     */
    public function build(array $structuredInput): QuestionPrompt
    {
        $payload = json_encode([
            'assessment_status' => $structuredInput['assessment_status'] ?? 'insufficient_evidence',
            'what_is_undecided' => $structuredInput['what_is_undecided'] ?? '',
            'question_scope' => $structuredInput['question_scope'] ?? null,
            'current_implementation' => $structuredInput['current_implementation'] ?? [],
            'usage' => $structuredInput['usage'] ?? [],
            'verification_separation' => $structuredInput['verification_separation'] ?? [],
            'evidences' => $structuredInput['evidences'] ?? [],
            'excluded_or_mismatched_evidences' => $structuredInput['excluded_or_mismatched_evidences'] ?? [],
            'missing_information' => $structuredInput['missing_information'] ?? [],
            'reference_precedents' => $structuredInput['reference_precedents'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return new QuestionPrompt(
            version: self::PROMPT_VERSION,
            systemInstruction: self::SYSTEM_INSTRUCTION,
            userPayloadJson: $payload,
            outputSchema: self::outputSchema(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function outputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'outcome',
                'draft_question',
                'suggested_options',
                'no_question_reason',
                'warnings',
            ],
            'properties' => [
                'outcome' => [
                    'type' => 'string',
                    'enum' => ['question_needed', 'no_question'],
                ],
                'draft_question' => [
                    'type' => 'string',
                ],
                'suggested_options' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['label', 'value', 'kind'],
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'value' => ['type' => 'string'],
                            'kind' => ['type' => 'string', 'enum' => ['suggested']],
                        ],
                    ],
                ],
                'no_question_reason' => [
                    'type' => ['string', 'null'],
                ],
                'warnings' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
        ];
    }
}
