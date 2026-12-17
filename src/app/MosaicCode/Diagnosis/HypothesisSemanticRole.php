<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

/** The asserted meaning, independent of whether the hypothesis has evidence. */
enum HypothesisSemanticRole: string
{
    case DefectDeniedByFixedValue = 'defect_denied_by_fixed_value';
    case VerifiedFormula = 'verified_formula';
    case Other = 'other';
    case Unspecified = 'unspecified';
}
