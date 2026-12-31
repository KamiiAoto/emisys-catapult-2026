<?php

declare(strict_types=1);

namespace Synthetic\App\Support;

final class RetryPolicy
{
    public const MAX_RETRY = 3;

    public function canRetry(int $attempts): bool
    {
        return $attempts < self::MAX_RETRY;
    }
}
