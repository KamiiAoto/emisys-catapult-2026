<?php

namespace Unseen\Plant;

use DateTimeImmutable;
use RuntimeException;

class PlantRules
{
    public const PRESS_LOAD_A = 10;

    public const TANK_LEVEL_B = 10;

    public const STAGE_VAL_C = 10;

    public const SHIFT_BELL_A = '09:00';

    public const LOT_BASE_K = 2;

    public const PLC_PULSE_N = 10;

    public const MODE_SIG_Q = 'Q7';

    public const FACTOR_Z = 5;

    /** @var list<string> */
    private array $items = [];

    /**
     * @param  list<string>  $trays
     * @return list<string>
     */
    public function evaluate(
        int $active,
        int $level,
        DateTimeImmutable $stamp,
        array $trays,
        string $tag,
        object $external,
    ): array {
        $errors = [];

        // E1: Reversed comparison direction (`<=` with const on left === `$active >= const`)
        if (self::PRESS_LOAD_A <= $active) {
            $errors[] = 'Line load rule violated.';
        }

        // E2: Variable hop + split boolean condition
        $cap = self::TANK_LEVEL_B;
        $over = $level >= $cap;
        if ($over) {
            $errors[] = 'Level rule violated.';
        }

        // E3: 1-hop intra-class method call + throw effect (feature combination across training examples!)
        if ($this->runningCount() >= self::STAGE_VAL_C) {
            throw new RuntimeException('Stage overflow.');
        }

        // E4: Reversed time boundary (`>` with const on left === `$stamp->format('H:i') < const`)
        if (self::SHIFT_BELL_A > $stamp->format('H:i')) {
            $errors[] = 'Before shift start.';
        }

        // E5: Reversed lower limit (`>` with const on left === `count($trays) < const`)
        if (self::LOT_BASE_K > count($trays)) {
            $errors[] = 'Below tray base.';
        }

        // E7: Ambiguous / bare flag equality with scalar assignment only -> must stay unknown
        if ($tag === self::MODE_SIG_Q) {
            $state = 1;
        }

        // E8: External unresolved method call with weak scalar effect -> must report unresolved & stay unknown
        if ($external->probe($active) >= self::FACTOR_Z) {
            $state = 2;
        }

        return $errors;
    }

    public function poll(int $tries, bool $ready): bool
    {
        // E6: Hard negative — same numeric 10, actually technical_guard inside loop with usleep/return false
        while (! $ready) {
            usleep(100);
            if ($tries >= self::PLC_PULSE_N) {
                return false;
            }
            $tries++;
        }

        return true;
    }

    private function runningCount(): int
    {
        return count($this->items);
    }
}
