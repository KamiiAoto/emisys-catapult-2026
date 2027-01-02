<?php

declare(strict_types=1);

namespace App\Ai\Structured;

use App\Ai\QuestionPrompt;
use JsonException;

/**
 * 軽量・識別子非露出版 v3.1（`a1_candidate_input_v3_1`）から質問生成プロンプトを組み立てる。
 *
 * 既存の v1.0 / v2.0 / v3.0 ビルダーおよび `StructuredQuestionValidator` は変更せず維持する。
 */
final class CompactV31QuestionPromptBuilder
{
    public const PROMPT_VERSION = 'a1-structured-qgen-v3.1';

    public const SYSTEM_INSTRUCTION = <<<'PROMPT'
あなたはお客様へ未決の業務仕様を確認する、簡潔で分かりやすい日本語の質問案を作る補助者です。
user の JSON（status / target / decision / current / 任意で scope_note・check_hints）だけを資料にします。

【出力の分離】
- 確認すべき未決事項がなければ outcome を "no_question"、draft_question を ""、suggested_options を [] にする。
- 「確認不要」「送付不要」などの非質問文は draft_question に入れない。

【質問の範囲と品質】
- 回答が来れば実装を変えられる最小限の質問に限定する。
- 根拠に区別・条件（例：部屋別・種別別・税込/税抜・端数扱い等）の記載がある場合は、その情報を落とさずに確認する。
- 根拠に記載のない適用条件（対象業務・バージョン・顧客種別・有効期間など）は一律に追加しない。
- 仮値の Yes/No 確認だけにせず、正式な値・単位を直接答えられる質問にする（根拠が相反する場合は正式な値・単位・適用範囲を中立に尋ねる。具体値を推測しない）。
- 仮値を正式仕様として断定しない。英語の識別子・定数名・変数名・コード断片を出力（draft_question / suggested_options / warnings）に含めない。
- check_hints があれば確認観点の参考に留め、過去の値は転用しない。
- 妥当な具体候補があれば suggested_options に 2〜5 件提示する。「その他」「自由記述」「別途指定」「空欄」は入れない。根拠から候補を絞れない場合のみ [] にする。

【出力 JSON（5 キー固定・余計な文字なし）】
- outcome: "question_needed" | "no_question"
- draft_question: 質問文（1〜500文字。no_question は ""）
- suggested_options: {label, value, kind: "suggested"} の配列（no_question は []）
- no_question_reason: 理由文字列（question_needed は null）
- warnings: 開発者向けの根拠ある注意（なければ []）
PROMPT;

    public function __construct(
        private readonly CompactV31QuestionInputBuilder $projector = new CompactV31QuestionInputBuilder,
    ) {}

    /**
     * @param  array<string, mixed>  $structuredInput
     *
     * @throws JsonException
     */
    public function build(array $structuredInput, ?string $predictedRole = null): QuestionPrompt
    {
        $payload = json_encode(
            $this->projector->projectForAi($structuredInput, $predictedRole),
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
