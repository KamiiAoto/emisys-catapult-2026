<?php

namespace Pretrain\Warehouse;

use DateTimeImmutable;
use RuntimeException;

class WarehousePolicies
{
    public const BAY_CAP = 10;

    public const STACK_HEIGHT = 5;

    public const CRATE_FLOOR = 3;

    public const WEIGHT_BASE = 20;

    public const GATE_OPEN = '08:30';

    public const GATE_CUTOFF = '17:00';

    public const PACK_STEP = 15;

    public const STORAGE_RATE = 800;

    public const HAZARD_MARKUP = 1.15;

    public const DISCOUNT_RATE = 0.9;

    public const POLL_LIMIT = 10;

    public const MUTE_AT = '09:00';

    public const FLUSH_EVERY = 10;

    /**
     * @param  list<string>  $bays
     * @param  list<string>  $crates
     * @return list<string>
     */
    public function verify(array $bays, int $height, array $crates, int $weight, DateTimeImmutable $stamp, int $qty): array
    {
        $errors = [];

        if (count($bays) >= self::BAY_CAP) {
            throw new RuntimeException('Bay cap exceeded.');
        }

        if ($height > self::STACK_HEIGHT) {
            $errors[] = 'Stack too high.';
        }

        if (count($crates) < self::CRATE_FLOOR) {
            $errors[] = 'Crate floor not met.';
        }

        if ($weight < self::WEIGHT_BASE) {
            throw new RuntimeException('Weight too low.');
        }

        if ($stamp->format('H:i') < self::GATE_OPEN) {
            $errors[] = 'Gate closed.';
        }

        if ($stamp->format('H:i') > self::GATE_CUTOFF) {
            $errors[] = 'Past gate cutoff.';
        }

        if ($qty % self::PACK_STEP !== 0) {
            $errors[] = 'Pack step mismatch.';
        }

        return $errors;
    }

    public function fee(int $pallets): int
    {
        return $pallets * self::STORAGE_RATE;
    }

    public function hazardFee(int $base): int
    {
        return (int) round($base * self::HAZARD_MARKUP);
    }

    public function contractPrice(int $base): int
    {
        return (int) round($base * self::DISCOUNT_RATE);
    }

    public function durationHours(object $log): int
    {
        return (int) floor($log->minutes() / 60);
    }

    public function pollScanner(int $tries, bool $ok): bool
    {
        while (! $ok) {
            usleep(50);
            if ($tries >= self::POLL_LIMIT) {
                return false;
            }
            $tries++;
        }

        return true;
    }

    public function silenceAt(string $hm): ?string
    {
        if ($hm === self::MUTE_AT) {
            return null;
        }

        return $hm;
    }

    public function flushPeriodic(int $total): int
    {
        $done = 0;
        for ($i = 1; $i <= $total; $i++) {
            if ($i % self::FLUSH_EVERY === 0) {
                usleep(10);
                continue;
            }
            $done++;
        }

        return $done;
    }
}
