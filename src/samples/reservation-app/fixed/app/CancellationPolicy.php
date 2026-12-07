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
        $deadline = $reservation->startsAt->modify('-3 hours');

        return $now <= $deadline;
    }

    public function fee(int $price, Reservation $reservation, DateTimeImmutable $now): int
    {
        if ($this->canCancel($reservation, $now)) {
            return 0;
        }

        return $price;
    }
}
