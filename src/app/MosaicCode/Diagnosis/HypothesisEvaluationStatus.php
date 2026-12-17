<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

/**
 * Evidence evaluation status of an individual diagnostic hypothesis (G3-P01 / Section 7).
 */
enum HypothesisEvaluationStatus: string
{
    case Supported = 'supported';
    case Refuted = 'refuted';
    case Undetermined = 'undetermined';
    case Conflicted = 'conflicted';
}
