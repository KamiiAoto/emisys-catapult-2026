<?php

namespace App\Enums;

/**
 * 質問の状態（questions.status。送信＝承認）
 */
enum QuestionStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Closed = 'closed';
}
