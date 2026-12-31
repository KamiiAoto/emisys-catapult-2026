<?php

declare(strict_types=1);

namespace Synthetic\App\Gate;

final class EntrySchedule
{
    public const OPEN_HOUR = 9;

    public function isTooEarly(int $hour): bool
    {
        return $hour < self::OPEN_HOUR;
    }
}
