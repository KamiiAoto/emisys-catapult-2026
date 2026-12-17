<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphValidator;

/**
 * Structural Deficiency Analysis (SDA) diagnoser facade (G3-P01 / Issue G3 #38).
 *
 * Delegates directly to `DiagnosisResult::execute()` (mirroring `GraphExplorer` ->
 * `TraversalResult::execute()` and `GraphScopeValidator` -> `GraphVerificationReport::verify()`)
 * so no public raw-result construction bypass exists.
 */
final class StructuralDeficiencyDiagnoser
{
    private readonly GraphValidator $graphValidator;

    public function __construct(?GraphValidator $graphValidator = null)
    {
        $this->graphValidator = $graphValidator ?? new GraphValidator;
    }

    public function diagnose(mixed $input): DiagnosisResult
    {
        return DiagnosisResult::execute($input, $this->graphValidator);
    }
}
