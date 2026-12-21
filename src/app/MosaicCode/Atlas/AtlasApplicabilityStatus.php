<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

/**
 * Pre-evaluation applicability & coverage gate for real-code Structure Atlas evaluation.
 *
 * Keeps out-of-scope targets, unmodeled granularities, insufficient analysis coverage,
 * and malformed inputs strictly separated from SA-01's NO_MATCH / ELIGIBLE_FOR_REVIEW states.
 */
enum AtlasApplicabilityStatus: string
{
    case Applicable = 'applicable';
    case NotApplicableOutOfScope = 'not_applicable_out_of_scope';
    case NotApplicableGranularityUnmodeled = 'not_applicable_granularity_unmodeled';
    case HoldInsufficientCoverage = 'hold_insufficient_coverage';
    case InvalidInput = 'invalid_input';
}
