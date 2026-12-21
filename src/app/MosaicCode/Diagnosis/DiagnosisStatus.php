<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

/**
 * Diagnostic outcome status taxonomy (G3-P01 / Section 8).
 *
 * Provisional status set aligned with EC-series concepts (OPEN, HOLD_COVERAGE, HOLD_CONDITION,
 * CONFLICT, SINGLE_CANDIDATE_OPEN_WORLD, RESOLVED) without claiming full compatibility with
 * unacquired upstream EC documents.
 */
enum DiagnosisStatus: string
{
    case TargetNotFound = 'target_not_found';
    case InvalidInput = 'invalid_input';
    case DeficiencyConfirmed = 'deficiency_confirmed';
    case DeficiencySuspectedUnconfirmed = 'deficiency_suspected_unconfirmed';
    case HoldCoverage = 'hold_coverage';
    case HoldExplorationLimits = 'hold_exploration_limits';
    case Conflict = 'conflict';
    case MultipleHypothesesOpen = 'multiple_hypotheses_open';
    case SingleCandidateOpenWorld = 'single_candidate_open_world';
    case Resolved = 'resolved';
}
