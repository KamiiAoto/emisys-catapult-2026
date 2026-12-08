<?php

namespace Sample\ReservationApp;

use DateTimeImmutable;

/**
 * 予約を受け付けてよいかを判定する。
 */
class ReservationRules
{
    // ---- 時間の決まり ----

    public const SLOT_LENGTH_MINUTES = 30;

    // KARI(Q-002): 営業時間を聞いていないので、ひとまず 9 時〜18 時にしている
    public const OPEN_HOUR = 9;

    public const CLOSE_HOUR = 18;

    // ---- 予約の数と期間の決まり ----

    // KARI(Q-003): 何日先まで予約できるか分からないので、ひとまず 30 日先までにしている
    public const MAX_DAYS_AHEAD = 30;

    // KARI(Q-007): 1 人が同時に持てる予約の数が分からないので、ひとまず 3 件までにしている
    public const MAX_ACTIVE_PER_CUSTOMER = 3;

    /**
     * 受け付けられない理由を返す。受け付けられるときは空の配列。
     *
     * @return list<string>
     */
    public function errors(Reservation $reservation, DateTimeImmutable $now, int $activeCount): array
    {
        $errors = [];

        if ($reservation->minutes() % self::SLOT_LENGTH_MINUTES !== 0) {
            $errors[] = self::SLOT_LENGTH_MINUTES.' 分単位で予約してください。';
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
