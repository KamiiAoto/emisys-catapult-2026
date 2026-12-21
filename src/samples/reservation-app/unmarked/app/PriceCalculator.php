<?php

namespace Sample\ReservationApp;

/**
 * 予約の料金を計算する。
 */
class PriceCalculator
{
    public function price(Reservation $reservation): int
    {
        $yenPerHour = 1000;

        return (int) ceil($reservation->minutes() / 60 * $yenPerHour);
    }
}
