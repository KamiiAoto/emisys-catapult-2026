<?php

namespace App\Ai;

use App\Enums\AiRequestStatus;

/**
 * QuestionGenerator の結果。status が candidate のときだけ、body と options を使う。
 * 残りは ai_requests にそのまま記録する（docs/ai.md 4.4）
 */
final class GeneratedQuestion
{
    /**
     * @param  list<string>  $options  選択肢の文（AI の label）。A・B・C は B4 が振る
     * @param  list<string>  $warnings  AI が付けた注意（7-5 の ai_warnings）
     * @param  array<string, mixed>|null  $response  AI の返事をそのまま（ai_requests.response）。秘密値は入れない
     */
    public function __construct(
        public readonly AiRequestStatus $status,
        public readonly string $body = '',
        public readonly array $options = [],
        public readonly array $warnings = [],
        public readonly ?string $provider = null,
        public readonly ?string $model = null,
        public readonly ?string $promptVersion = null,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        public readonly ?array $response = null,
        public readonly ?string $noQuestionReason = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->status === AiRequestStatus::Candidate;
    }
}
