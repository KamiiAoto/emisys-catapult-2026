<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Declared scope classification for a file in an AnalysisTargetManifest.
 */
enum TargetScopeStatus: string
{
    case InScope = 'in_scope';
    case ExcludedOutOfScope = 'excluded_out_of_scope';
}
