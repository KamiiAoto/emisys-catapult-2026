<?php

declare(strict_types=1);

namespace Synthetic\App\Formatting;

final class CsvExporter
{
    public const BOM_MODE = 1;

    public function needsBom(int $mode): bool
    {
        return $mode === self::BOM_MODE;
    }
}
