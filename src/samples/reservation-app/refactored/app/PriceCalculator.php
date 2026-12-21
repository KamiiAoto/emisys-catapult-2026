<?php

namespace Sample\ReservationApp;

/**
 * 予約の料金を計算する。
 */
class PriceCalculator
{
    private const YEN_PER_HOUR = 1000;

    public function price(Reservation $reservation): int
    {
        // KARI(Q-006): 料金表をもらっていないので、ひとまず全部屋 1 時間 1,000 円（税込み）にしている
        $yenPerHour = self::YEN_PER_HOUR;

        return (int) ceil($reservation->minutes() / 60 * $yenPerHour);
    }
}
