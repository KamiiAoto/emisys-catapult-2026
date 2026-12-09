<?php

namespace App\Enums;

/**
 * 取込みの状態（imports.status。docs/db.md §1）
 */
enum ImportStatus: string
{
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
