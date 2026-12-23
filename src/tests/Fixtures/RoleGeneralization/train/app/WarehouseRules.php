<?php

namespace Train\Warehouse;

use DateTimeImmutable;
use InvalidArgumentException;

class WarehouseRules
{
    public const BAY_LIMIT = 10;

    public const GATE_OPEN = '09:00';

    public const CRATE_FLOOR = 2;

    /**
     * @param  list<string>  $bays
     * @param  list<string>  $crates
     * @return list<string>
     */
    public function check(array $bays, DateTimeImmutable $stamp, array $crates): array
    {
        $errors = [];

        if (count($bays) >= self::BAY_LIMIT) {
            throw new InvalidArgumentException('Bay occupancy exceeded.');
        }

        if ($stamp->format('H:i') < self::GATE_OPEN) {
            $errors[] = 'Before dock opening.';
        }

        if (count($crates) < self::CRATE_FLOOR) {
            $errors[] = 'Minimum crates required.';
        }

        return $errors;
    }
}
