<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Observed per-file analysis status recorded in a CoverageReport.
 */
enum FileAnalysisStatus: string
{
    case Parsed = 'parsed';
    case Excluded = 'excluded';
    case Unanalyzed = 'unanalyzed';
    case Failed = 'failed';
    case Unsupported = 'unsupported';
}
