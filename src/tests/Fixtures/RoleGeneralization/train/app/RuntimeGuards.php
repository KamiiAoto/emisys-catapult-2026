<?php

namespace Train\Ops;

class RuntimeGuards
{
    public const LOOP_STOP = 10;

    public const MUTE_TIME = '09:00';

    public function sync(int $attempt, bool $ok): bool
    {
        while (! $ok) {
            usleep(50);
            if ($attempt >= self::LOOP_STOP) {
                return false;
            }
            $attempt++;
        }

        return true;
    }

    public function skipAt(string $hm): ?string
    {
        if ($hm === self::MUTE_TIME) {
            return null;
        }

        return $hm;
    }
}
