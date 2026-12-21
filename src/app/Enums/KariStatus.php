<?php

namespace App\Enums;

/**
 * 仮置きの状態（karis.status。docs/db.md §6、docs/api.md 2 章）
 */
enum KariStatus: string
{
    case Unasked = 'unasked';
    case Asked = 'asked';
    case Answered = 'answered';
    case Fixed = 'fixed';
}
