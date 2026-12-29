<?php

namespace App\Enums;

/**
 * 質問に答えられない理由（docs/api.md 8-2 の reason）
 */
enum AnswerLinkGoneReason: string
{
    case Expired = 'expired';
    case Answered = 'answered';
    case Closed = 'closed';

    public function message(): string
    {
        return match ($this) {
            self::Expired => '回答の期限が切れています。',
            self::Answered => 'この質問には、すでに回答をいただいています。',
            self::Closed => 'この質問は取り下げられました。',
        };
    }
}
