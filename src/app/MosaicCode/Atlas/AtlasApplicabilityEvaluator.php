<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use InvalidArgumentException;

/**
 * Deterministic SA-01 pattern applicability evaluator facade (G3-P02-F1 / INV-ATLAS-01, 02, 07).
 *
 * Delegates directly to sealed `AtlasPatternEvaluation::evaluate()` so all public paths enforce
 * identical strict runtime typing, target/location/scope/graph grounding, and `adopted = false`.
 */
final class AtlasApplicabilityEvaluator
{
    /**
     * Evaluate a single rule against observed features, independent boolean facts, and optional graph/coverage context.
     *
     * @param  mixed  $features  list<AtlasFeatureObservation>
     * @param  mixed  $facts  list<AtlasFactRecord>
     */
    public function evaluateRule(
        mixed $rule,
        mixed $features,
        mixed $facts,
        mixed $mappingEstablished,
        mixed $scope,
        mixed $snapshot,
        mixed $targetId,
        mixed $target = null,
        mixed $graph = null,
        mixed $coverageReport = null,
        mixed $sourceAnalysisTruncated = false,
    ): AtlasPatternEvaluation {
        return AtlasPatternEvaluation::evaluate(
            rule: $rule,
            features: $features,
            facts: $facts,
            mappingEstablished: $mappingEstablished,
            scope: $scope,
            snapshot: $snapshot,
            targetId: $targetId,
            target: $target,
            graph: $graph,
            coverageReport: $coverageReport,
            sourceAnalysisTruncated: $sourceAnalysisTruncated,
        );
    }

    /**
     * Evaluate all rules in a registry independently in canonical `(id, version)` order.
     *
     * @param  mixed  $features  list<AtlasFeatureObservation>
     * @param  mixed  $facts  list<AtlasFactRecord>
     * @return list<AtlasPatternEvaluation>
     */
    public function evaluateAll(
        mixed $registry,
        mixed $features,
        mixed $facts,
        mixed $mappingEstablished,
        mixed $scope,
        mixed $snapshot,
        mixed $targetId,
        mixed $target = null,
        mixed $graph = null,
        mixed $coverageReport = null,
        mixed $sourceAnalysisTruncated = false,
    ): array {
        if (! $registry instanceof AtlasPatternRegistry) {
            throw new InvalidArgumentException('registry must be an instance of AtlasPatternRegistry.');
        }

        $evaluations = [];
        foreach ($registry->all() as $rule) {
            $evaluations[] = $this->evaluateRule(
                rule: $rule,
                features: $features,
                facts: $facts,
                mappingEstablished: $mappingEstablished,
                scope: $scope,
                snapshot: $snapshot,
                targetId: $targetId,
                target: $target,
                graph: $graph,
                coverageReport: $coverageReport,
                sourceAnalysisTruncated: $sourceAnalysisTruncated,
            );
        }

        return $evaluations;
    }
}
