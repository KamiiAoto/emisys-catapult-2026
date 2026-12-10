<?php

namespace App\Enums;

/**
 * 仮置きの状態が変わったきっかけ（kari_status_histories.cause。docs/db.md §6）
 */
enum KariStatusCause: string
{
    case Import = 'import';
    case QuestionSent = 'question_sent';
    case QuestionWithdrawn = 'question_withdrawn';
    case Answered = 'answered';
    case Manual = 'manual';
}
