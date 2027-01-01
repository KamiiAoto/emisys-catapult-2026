<?php

declare(strict_types=1);

namespace Synthetic\App\Room;

final class CapacityChecker
{
    public const MAX_PEOPLE = 20;

    public function exceeds(int $count): bool
    {
        return $count > self::MAX_PEOPLE;
    }
}
