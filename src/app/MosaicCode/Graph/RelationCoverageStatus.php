<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * Observed per-relation-type coverage status recorded in a CoverageReport.
 */
enum RelationCoverageStatus: string
{
    case CoveredForDeclaredScope = 'covered_for_declared_scope';
    case Partial = 'partial';
    case Unanalyzed = 'unanalyzed';
    case Failed = 'failed';
}
