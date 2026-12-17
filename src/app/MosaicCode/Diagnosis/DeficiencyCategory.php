<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

/**
 * Structural Deficiency Analysis (SDA) deficiency taxonomy (G3-P01).
 *
 * Provisional contract aligned with Section 5 (Eidora SDA / W0 original documents were not
 * locally present; exact equivalence with unacquired upstream specifications is not claimed).
 * Multiple categories may hold simultaneously for a single target.
 */
enum DeficiencyCategory: string
{
    /** Information or state deficiency (missing formal value, missing input, unverified decision). */
    case InformationState = 'U_I';

    /** Structure or relation deficiency (unconnected processing, missing dependency/trace link). */
    case StructureRelation = 'U_S';

    /** Criteria or constraint deficiency (missing calculation rule, selection criterion, tolerance). */
    case CriteriaConstraint = 'U_C';
}
