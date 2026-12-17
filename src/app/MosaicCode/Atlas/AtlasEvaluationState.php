<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

/**
 * Exact 6 evaluation states inherited from SA-01 (EP-H01/experiments/sa_01.py).
 *
 * Evaluation priority order (when applicability gate passes):
 * 1. NO_MATCH            (pattern feature not observed)
 * 2. CONFLICT            (guard or exception has both true and false eligible facts)
 * 3. EXCLUDED            (guard == {false} or exception == {true})
 * 4. NEEDS_EVIDENCE      (guard != {true} or exception != {false})
 * 5. CANDIDATE_ONLY      (rule.accepted === false or mapping === false)
 * 6. ELIGIBLE_FOR_REVIEW (pattern, guard={true}, exception={false}, rule.accepted, mapping all hold; STILL adopted=false)
 */
enum AtlasEvaluationState: string
{
    case NoMatch = 'NO_MATCH';
    case NeedsEvidence = 'NEEDS_EVIDENCE';
    case Excluded = 'EXCLUDED';
    case Conflict = 'CONFLICT';
    case CandidateOnly = 'CANDIDATE_ONLY';
    case EligibleForReview = 'ELIGIBLE_FOR_REVIEW';
}
