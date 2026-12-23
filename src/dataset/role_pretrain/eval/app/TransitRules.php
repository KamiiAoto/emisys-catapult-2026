<?php

namespace Eval\Transit;

use DateTimeImmutable;

class TransitRules
{
    public const CAR_LIMIT_V = 20;

    public const MIN_PASS_W = 3;

    public const FIRST_RUN_T = '08:30';

    public const HEADWAY_U = 15;

    public const FARE_UNIT_60 = 60;

    public const PEAK_RATIO_P = 1.3;

    public const LINK_TRY_K = 30;

    public const STATE_MARK_Z = 'Z4';

    public const REPORT_EVERY = 15;

    /**
     * @param  list<string>  $riders
     * @return list<string>
     */
    public function check(int $cars, array $riders, DateTimeImmutable $clock, int $gap, string $mark): array
    {
        $errors = [];

        if ($cars >= self::CAR_LIMIT_V) {
            $errors[] = 'Car count exceeded.';
        }

        if (count($riders) < self::MIN_PASS_W) {
            $errors[] = 'Minimum riders unmet.';
        }

        if ($clock->format('H:i') < self::FIRST_RUN_T) {
            $errors[] = 'Before first departure.';
        }

        if ($gap % self::HEADWAY_U !== 0) {
            $errors[] = 'Headway mismatch.';
        }

        if ($mark === self::STATE_MARK_Z) {
            $note = 1;
        }

        return $errors;
    }

    public function distanceFare(int $km): int
    {
        // Same literal 60 as business unit rate!
        return (int) round($km * 60);
    }

    public function peakFare(int $fare): int
    {
        return (int) round($fare * self::PEAK_RATIO_P);
    }

    public function spanMins(object $leg): int
    {
        // Same literal 60 as technical conversion!
        return (int) floor($leg->seconds() / 60);
    }

    public function telemetryRetry(int $step, bool $ok): bool
    {
        while (! $ok) {
            usleep(60);
            if ($step >= self::LINK_TRY_K) {
                return false;
            }
            $step++;
        }

        return true;
    }

    public function periodicReport(int $ticks): int
    {
        $sent = 0;
        for ($t = 1; $t <= $ticks; $t++) {
            if ($t % self::REPORT_EVERY === 0) {
                usleep(20);
                continue;
            }
            $sent++;
        }

        return $sent;
    }
}
