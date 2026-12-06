<?php

namespace Sample\ReservationApp;

/**
 * 予約の料金を計算する。
 */
class PriceCalculator
{
    public function price(Reservation $reservation): int
    {
        // KARI(Q-006): 料金表をもらっていないので、ひとまず全部屋 1 時間 1,000 円（税込み）にしている
        $yenPerHour = 1000;

        return (int) ceil($reservation->minutes() / 60 * $yenPerHour);
    }
}
