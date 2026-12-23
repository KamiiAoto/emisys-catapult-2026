<?php

namespace App\Ai;

/**
 * 外部の AI に渡す仮置きの情報。渡すのはこの 2 つだけ（docs/ai.md 2.3）。
 * 記録する指紋（ai_requests.input_hash）と同じ 1 回の読み取りから作る（App\Queries\KariInput）
 */
final readonly class QuestionGenerationInput
{
    /**
     * @param  string  $description  仮置きの説明。無ければ ""
     * @param  string  $snippet  目印の下のコードの 1 行
     * @param  array<string, mixed>|null  $structuredInput  構造化方式（a1_candidate_input_v1）用の追加文脈。取得不能時は null
     * @param  array{subject?: string, decision_item?: string, unit?: string, scope?: list<string>}  $decisionOverrides  開発者が確認・修正した決定事項
     */
    public function __construct(
        public string $description,
        public string $snippet,
        public ?array $structuredInput = null,
        public array $decisionOverrides = [],
    ) {}
}
