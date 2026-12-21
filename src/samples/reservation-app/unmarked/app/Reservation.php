<?php

namespace Sample\ReservationApp;

use DateTimeImmutable;

/**
 * 会議室の予約 1 件。
 * このファイルには目印（KARI）がない。読み取りで何も拾わないことを確かめるためのファイル。
 */
class Reservation
{
    public function __construct(
        public readonly int $id,
        public readonly int $roomId,
        public readonly string $customerName,
        public readonly ?string $phone,
        public readonly DateTimeImmutable $startsAt,
        public readonly DateTimeImmutable $endsAt,
    ) {}

    /** 予約の長さ（分） */
    public function minutes(): int
    {
        return intdiv($this->endsAt->getTimestamp() - $this->startsAt->getTimestamp(), 60);
    }
}
