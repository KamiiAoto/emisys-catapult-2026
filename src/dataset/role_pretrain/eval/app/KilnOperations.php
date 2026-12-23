<?php

namespace Eval\Manufacturing;

use DateTimeImmutable;
use RuntimeException;

class KilnOperations
{
    public const PRESS_LOAD_A = 10;

    public const TANK_LEVEL_B = 30;

    public const STAGE_VAL_C = 10;

    public const LOT_BASE_K = 2;

    public const TEMP_BASE_M = 10;

    public const SHIFT_BELL_A = '09:00';

    public const SHIFT_END_B = '18:00';

    public const PITCH_SPAN_X = 30;

    public const UNIT_CHARGE_A = 850;

    public const TIER_RATIO_B = 1.18;

    public const PLC_PULSE_N = 10;

    public const SENSOR_MUTE_AT = '09:00';

    public const MODE_SIG_Q = 'Q7';

    public const FACTOR_Z = 5;

    public const SPLIT_K = 4;

    /** @var list<string> */
    private array $items = [];

    /**
     * @param  list<string>  $trays
     * @return list<string>
     */
    public function evaluate(
        int $active,
        int $level,
        int $temp,
        DateTimeImmutable $stamp,
        array $trays,
        int $pitch,
        string $tag,
        object $external,
    ): array {
        $errors = [];

        if (self::PRESS_LOAD_A <= $active) {
            $errors[] = 'Line load rule violated.';
        }

        $cap = self::TANK_LEVEL_B;
        $over = $level >= $cap;
        if ($over) {
            $errors[] = 'Level rule violated.';
        }

        if ($this->runningCount() >= self::STAGE_VAL_C) {
            throw new RuntimeException('Stage overflow.');
        }

        if (self::LOT_BASE_K > count($trays)) {
            $errors[] = 'Below tray base.';
        }

        if ($temp < self::TEMP_BASE_M) {
            throw new RuntimeException('Below heat floor.');
        }

        if (self::SHIFT_BELL_A > $stamp->format('H:i')) {
            $errors[] = 'Before shift bell.';
        }

        if ($stamp->format('H:i') > self::SHIFT_END_B) {
            $errors[] = 'Past shift end.';
        }

        if ($pitch % self::PITCH_SPAN_X !== 0) {
            $errors[] = 'Pitch mismatch.';
        }

        if ($tag === self::MODE_SIG_Q) {
            $state = 1;
        }

        if ($external->probe($active) >= self::FACTOR_Z) {
            $state = 2;
        }

        return $errors;
    }

    public function timeFee(object $run): int
    {
        $rate = self::UNIT_CHARGE_A;

        return (int) ceil($run->seconds() / 3600 * $rate);
    }

    public function tierPrice(int $base): int
    {
        $coef = self::TIER_RATIO_B;

        return (int) round($base * $coef);
    }

    public function wholeHours(object $span): int
    {
        return (int) floor($span->minutes() / 60);
    }

    public function pollPlc(int $tries, bool $ready): bool
    {
        while (! $ready) {
            usleep(100);
            if ($tries >= self::PLC_PULSE_N) {
                return false;
            }
            $tries++;
        }

        return true;
    }

    public function muteSensor(string $hm): ?string
    {
        if ($hm === self::SENSOR_MUTE_AT) {
            return null;
        }

        return $hm;
    }

    public function unknownOffset(int $raw): int
    {
        return $raw + 9;
    }

    public function ambiguousPitchMod(int $pitch): int
    {
        $bucket = 0;
        if ($pitch % self::SPLIT_K === 0) {
            $bucket = 1;
        }

        return $bucket;
    }

    private function runningCount(): int
    {
        return count($this->items);
    }
}
