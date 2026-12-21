<?php

declare(strict_types=1);

namespace App\Ai;

/**
 * AI の API の返事。content は検証する前の生の文字列。トークン数は提供元が返さなければ null
 */
final readonly class QuestionDraftReply
{
    public function __construct(
        public string $content,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
    ) {}
}
