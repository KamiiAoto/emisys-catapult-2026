<?php

namespace App\Ai;

/**
 * 質問案生成に使うプロンプトと出力スキーマを保持する不変オブジェクト（A1 #179）。
 *
 * - 外部送信する仮置き由来のデータは description と snippet の 2 項目のみ（docs/ai.md 2.3）
 * - API キー・HTTP 通信・月次上限・応答検証は #178（担当A）の責務とし、ここでは扱わない
 * - QuestionGenerationInput・input_hash の変更は #134（担当C）の責務とし、ここでは扱わない
 * - outputSchema は型・必須キー・未知キー禁止・kind="suggested" のみ。件数・文字数・空白のみ拒否は #178 で実施する
 */
final class QuestionPrompt
{
    /**
     * @param  array<string, mixed>  $outputSchema
     */
    public function __construct(
        public readonly string $version,
        public readonly string $systemInstruction,
        public readonly string $userPayloadJson,
        public readonly array $outputSchema,
    ) {}

    /**
     * Groq 等の OpenAI 互換 Chat Completions API 向けリクエスト本文を組み立てる。
     * 認証ヘッダ・エンドポイント URL・タイムアウト・再試行は呼び出し側（#178）で設定する。
     *
     * @return array<string, mixed>
     */
    public function toChatCompletionsPayload(
        string $model,
        int $maxCompletionTokens = QuestionPromptBuilder::DEFAULT_MAX_OUTPUT_TOKENS,
        ?string $reasoningEffort = 'low',
    ): array {
        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $this->systemInstruction],
                ['role' => 'user', 'content' => $this->userPayloadJson],
            ],
            'max_completion_tokens' => $maxCompletionTokens,
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => QuestionPromptBuilder::SCHEMA_NAME,
                    'strict' => true,
                    'schema' => $this->outputSchema,
                ],
            ],
        ];

        if ($reasoningEffort !== null && $reasoningEffort !== '') {
            $payload['reasoning_effort'] = $reasoningEffort;
        }

        return $payload;
    }

    /**
     * Gemini generateContent API 向けリクエスト本文を組み立てる。
     * 認証ヘッダ・エンドポイント URL・タイムアウト・再試行は呼び出し側（#178）で設定する。
     *
     * @return array<string, mixed>
     */
    public function toGeminiGenerateContentPayload(
        int $maxOutputTokens = QuestionPromptBuilder::DEFAULT_MAX_OUTPUT_TOKENS,
        ?string $thinkingLevel = 'LOW',
    ): array {
        $generationConfig = [
            'maxOutputTokens' => $maxOutputTokens,
            'responseMimeType' => 'application/json',
            'responseJsonSchema' => $this->outputSchema,
        ];

        if ($thinkingLevel !== null && $thinkingLevel !== '') {
            $generationConfig['thinkingConfig'] = ['thinkingLevel' => $thinkingLevel];
        }

        return [
            'systemInstruction' => [
                'parts' => [['text' => $this->systemInstruction]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $this->userPayloadJson]],
                ],
            ],
            'generationConfig' => $generationConfig,
        ];
    }
}
