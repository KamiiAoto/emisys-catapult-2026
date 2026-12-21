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
     */
    public function __construct(
        public string $description,
        public string $snippet,
    ) {}
}
