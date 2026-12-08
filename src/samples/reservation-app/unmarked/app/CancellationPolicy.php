<?php

namespace Sample\ReservationApp;

use DateTimeImmutable;

/**
 * キャンセルできるか、キャンセル料がいくらかを決める。
 */
class CancellationPolicy
{
    public function canCancel(Reservation $reservation, DateTimeImmutable $now): bool
    {
        $deadline = $reservation->startsAt->modify('-1 day')->setTime(23, 59, 59);

        return $now <= $deadline;
    }

    public function fee(int $price, Reservation $reservation, DateTimeImmutable $now): int
    {
        if ($this->canCancel($reservation, $now)) {
            return 0;
        }

        return (int) floor($price * 0.5);
    }
}
