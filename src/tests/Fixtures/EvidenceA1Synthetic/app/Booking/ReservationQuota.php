<?php

declare(strict_types=1);

namespace Synthetic\App\Booking;

final class ReservationQuota
{
    public const MAX_ACTIVE = 3;

    public function isAtLimit(int $current): bool
    {
        $limit = self::MAX_ACTIVE;

        return $current >= $limit;
    }
}
