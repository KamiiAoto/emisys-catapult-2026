<?php

declare(strict_types=1);

namespace App\Ai\Structured;

use App\Ai\QuestionPrompt;
use JsonException;

/**
 * 軽量入力版（`a1_candidate_input_v3`）から質問生成プロンプトを組み立てる（v3.0）。
 *
 * 既存の `QuestionPromptBuilder`（v1.0）および `StructuredQuestionPromptBuilder`（v2.0）は
 * 比較可能性を保つため変更せず維持する。出力スキーマは v2.0 と同一の 5 キー契約とし、
 * 既存の `StructuredQuestionValidator` をそのまま再利用できる。
 */
final class CompactStructuredQuestionPromptBuilder
{
    public const PROMPT_VERSION = 'a1-structured-qgen-v3.0';

    public const SYSTEM_INSTRUCTION = <<<'PROMPT'
あなたはお客様へ未決の業務仕様を確認する、簡潔で分かりやすい日本語の質問案を作る補助者です。
user の JSON（status / decision / current / evidences / 任意で scope_note・check_hints）だけを資料にします。

【出力の分離】
- 確認すべき未決事項がなければ outcome を "no_question"、draft_question を ""、suggested_options を [] にする。
- 「確認不要」「送付不要」などの非質問文は draft_question に入れない。

【質問の範囲と品質】
- 回答が来れば実装を変えられる最小限の質問に限定する。
- 適用条件（対象業務・バージョン・部屋・顧客種別・有効期間など）を一律に追加しない。根拠に条件差や例外が書かれている場合だけ確認する。
- 仮値の Yes/No 確認だけにせず、正式な値・単位を直接答えられる質問にする（根拠が相反する場合は両方の中立な併記とする）。
- 仮値を正式仕様として断定しない。定数名・変数名・コード断片は質問文・選択肢に露出しない。
- check_hints があれば確認観点の参考に留め、過去の値は転用しない。
- 実装上妥当で一般的な具体候補があれば suggested_options に 2〜5 件提示する。「その他」「自由記述」「別途指定」「空欄」は入れない。根拠不足で候補を出せない場合のみ [] にする。

【出力 JSON（5 キー固定・余計な文字なし）】
- outcome: "question_needed" | "no_question"
- draft_question: 質問文（1〜500文字。no_question は ""）
- suggested_options: {label, value, kind: "suggested"} の配列（no_question は []）
- no_question_reason: 理由文字列（question_needed は null）
- warnings: 開発者向けの根拠ある注意（なければ []）
PROMPT;

    public function __construct(
        private readonly CompactStructuredQuestionInputBuilder $projector = new CompactStructuredQuestionInputBuilder,
    ) {}

    /**
     * @param  array<string, mixed>  $structuredInput  `A1CandidateInputBuilder::build()` 形式の配列
     *
     * @throws JsonException
     */
    public function build(array $structuredInput): QuestionPrompt
    {
        $payload = json_encode(
            $this->projector->projectForAi($structuredInput),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return new QuestionPrompt(
            version: self::PROMPT_VERSION,
            systemInstruction: self::SYSTEM_INSTRUCTION,
            userPayloadJson: $payload,
            outputSchema: StructuredQuestionPromptBuilder::outputSchema(),
        );
    }
}
