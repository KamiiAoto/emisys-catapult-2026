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
        return $now <= $this->deadline($reservation);
    }

    public function fee(int $price, Reservation $reservation, DateTimeImmutable $now): int
    {
        if ($this->canCancel($reservation, $now)) {
            return 0;
        }

        // KARI(Q-005): 期限を過ぎたときのキャンセル料が分からないので、ひとまず料金の 50% にしている
        return (int) floor($price * 0.5);
    }

    /** キャンセルできる最後の日時 */
    private function deadline(Reservation $reservation): DateTimeImmutable
    {
        return $reservation->startsAt->modify('-1 day')->setTime(23, 59, 59);
    }
}
