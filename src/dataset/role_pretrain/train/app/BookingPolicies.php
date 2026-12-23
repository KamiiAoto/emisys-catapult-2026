<?php

namespace Pretrain\Booking;

use DateTimeImmutable;
use InvalidArgumentException;

class BookingPolicies
{
    public const MAX_BOOKINGS = 10;

    public const MAX_DAYS = 30;

    public const MIN_PARTY = 2;

    public const MIN_MINUTES = 30;

    public const OPEN_AT = '09:00';

    public const CLOSE_AT = '18:00';

    public const STEP_MINS = 30;

    public const BASE_UNIT_PRICE = 1200;

    public const WEEKEND_RATIO = 1.25;

    /**
     * @param  list<string>  $guests
     * @return list<string>
     */
    public function validate(int $active, int $daysAhead, array $guests, int $durationMins, DateTimeImmutable $clock): array
    {
        $errors = [];

        if ($active >= self::MAX_BOOKINGS) {
            $errors[] = 'Too many active bookings.';
        }

        if ($daysAhead > self::MAX_DAYS) {
            throw new InvalidArgumentException('Too far ahead.');
        }

        if (count($guests) < self::MIN_PARTY) {
            $errors[] = 'Group size too small.';
        }

        if ($durationMins < self::MIN_MINUTES) {
            $errors[] = 'Duration below minimum.';
        }

        if ($clock->format('H:i') < self::OPEN_AT) {
            $errors[] = 'Before opening.';
        }

        if ($clock->format('H:i') > self::CLOSE_AT) {
            $errors[] = 'After closing.';
        }

        if ($durationMins % self::STEP_MINS !== 0) {
            $errors[] = 'Invalid duration step.';
        }

        return $errors;
    }

    public function hourlyCharge(object $slot): int
    {
        $yenPerHour = 1000;

        return (int) ceil($slot->minutes() / 60 * $yenPerHour);
    }

    public function unitCharge(int $units): int
    {
        return $units * self::BASE_UNIT_PRICE;
    }

    public function weekendPrice(int $base): int
    {
        return (int) round($base * self::WEEKEND_RATIO);
    }

    public function elapsedHours(object $span): int
    {
        return (int) floor($span->seconds() / 3600);
    }
}
