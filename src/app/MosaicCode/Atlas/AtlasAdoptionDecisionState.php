<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

/**
 * Explicit independent adoption decision state separating eligibility, awaiting review,
 * formal adoption, explicit rejection, and approval/rejection conflict (G3-P02-F1 / CE-05 / INV-ATLAS-06).
 */
enum AtlasAdoptionDecisionState: string
{
    case NotEligible = 'NOT_ELIGIBLE';
    case EligibleAwaitingAdoption = 'ELIGIBLE_AWAITING_ADOPTION';
    case InapplicableRecord = 'INAPPLICABLE_RECORD';
    case Adopted = 'ADOPTED';
    case Rejected = 'REJECTED';
    case Conflict = 'ADOPTION_CONFLICT';
}
