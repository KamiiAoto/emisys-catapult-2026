<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;

/**
 * Structure Atlas -> SDA safe connection assembler facade (G3-P02-F1 / INV-ATLAS-01..09).
 *
 * Delegates directly to sealed `AtlasDiagnosisBundle::assembleAndDiagnose()` (mirroring
 * `StructuralDeficiencyDiagnoser::diagnose()` -> `DiagnosisResult::execute()`) so no public
 * raw-result construction bypass exists.
 */
final class AtlasDiagnosisAssembler
{
    private readonly AtlasApplicabilityEvaluator $evaluator;

    private readonly AtlasAdoptionGate $adoptionGate;

    public function __construct(
        ?AtlasApplicabilityEvaluator $evaluator = null,
        ?AtlasAdoptionGate $adoptionGate = null,
    ) {
        $this->evaluator = $evaluator ?? new AtlasApplicabilityEvaluator;
        $this->adoptionGate = $adoptionGate ?? new AtlasAdoptionGate;
    }

    public function assembleAndDiagnose(
        mixed $request,
        ?StructuralDeficiencyDiagnoser $diagnoser = null,
    ): AtlasDiagnosisBundle {
        return AtlasDiagnosisBundle::assembleAndDiagnose(
            request: $request,
            diagnoser: $diagnoser,
            evaluator: $this->evaluator,
            adoptionGate: $this->adoptionGate,
        );
    }
}
