<?php

declare(strict_types=1);

namespace Synthetic\App\Gate;

final class ClosingNotice
{
    public const LAST_ENTRY_HOUR = 20;

    public function shouldWarn(int $hour): bool
    {
        return $hour >= self::LAST_ENTRY_HOUR;
    }
}
