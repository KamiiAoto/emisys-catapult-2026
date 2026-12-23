<?php

namespace Train\Booking;

use DateTimeImmutable;

class BookingRules
{
    public const RESERVATION_CAP = 10;

    public const OPEN_AT = '09:00';

    public const MIN_GUESTS = 2;

    /**
     * @param  list<string>  $guests
     * @return list<string>
     */
    public function validate(int $active, DateTimeImmutable $clock, array $guests): array
    {
        $errors = [];

        if ($active >= self::RESERVATION_CAP) {
            $errors[] = 'Simultaneous booking threshold reached.';
        }

        if ($clock->format('H:i') < self::OPEN_AT) {
            $errors[] = 'Outside opening schedule.';
        }

        if (count($guests) < self::MIN_GUESTS) {
            $errors[] = 'Insufficient group size.';
        }

        return $errors;
    }
}
