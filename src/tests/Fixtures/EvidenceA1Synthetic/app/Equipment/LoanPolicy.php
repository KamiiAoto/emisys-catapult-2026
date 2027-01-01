<?php

declare(strict_types=1);

namespace Synthetic\App\Equipment;

final class LoanPolicy
{
    public const MAX_LOAN_DAYS = 14;

    public function isOverdue(int $days): bool
    {
        return $days > self::MAX_LOAN_DAYS;
    }
}
