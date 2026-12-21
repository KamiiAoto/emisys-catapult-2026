<?php

namespace Sample\ReservationApp;

use DateTimeImmutable;

/**
 * 予約を受け付けてよいかを判定する。
 */
class ReservationRules
{
    public const SLOT_MINUTES = 15;

    public const OPEN_HOUR = 10;

    public const CLOSE_HOUR = 20;

    public const MAX_DAYS_AHEAD = 60;

    public const MAX_ACTIVE_PER_CUSTOMER = 5;

    /**
     * 受け付けられない理由を返す。受け付けられるときは空の配列。
     *
     * @return list<string>
     */
    public function errors(Reservation $reservation, DateTimeImmutable $now, int $activeCount): array
    {
        $errors = [];

        if ($reservation->minutes() % self::SLOT_MINUTES !== 0) {
            $errors[] = self::SLOT_MINUTES.' 分単位で予約してください。';
        }

        $startHour = (int) $reservation->startsAt->format('G');
        $endHour = (int) $reservation->endsAt->format('G');
        $endMinute = (int) $reservation->endsAt->format('i');
        if ($startHour < self::OPEN_HOUR || $endHour > self::CLOSE_HOUR || ($endHour === self::CLOSE_HOUR && $endMinute > 0)) {
            $errors[] = '営業時間外です。';
        }

        if ($reservation->startsAt > $now->modify('+'.self::MAX_DAYS_AHEAD.' days')) {
            $errors[] = self::MAX_DAYS_AHEAD.' 日先までしか予約できません。';
        }

        if ($activeCount >= self::MAX_ACTIVE_PER_CUSTOMER) {
            $errors[] = '同時に持てる予約は '.self::MAX_ACTIVE_PER_CUSTOMER.' 件までです。';
        }

        return $errors;
    }
}
