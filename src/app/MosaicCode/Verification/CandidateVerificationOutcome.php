<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

/**
 * Outcome of mechanical structural & referential verification for a G3 candidate payload.
 *
 * Neither `candidate` nor `review_existing_overlap` proves business correctness,
 * semantic validity, or developer approval.
 */
enum CandidateVerificationOutcome: string
{
    case Candidate = 'candidate';
    case ReviewExistingOverlap = 'review_existing_overlap';
    case Rejected = 'rejected';
}
