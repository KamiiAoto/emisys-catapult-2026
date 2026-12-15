<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

/**
 * G1-P02-B validator reconciling GraphResult against an independent AnalysisTargetManifest,
 * CoverageReport, and optional synthetic ExpectedGraphFixture.
 *
 * Keeps internal reference integrity (Level A), declared-scope coverage (Level B),
 * and real-code extraction completeness (Level C, never claimed here) strictly separated.
 */
final class GraphScopeValidator
{
    public function validate(
        mixed $graph,
        mixed $manifest,
        mixed $coverageReport,
        mixed $expectedFixture = null,
    ): GraphVerificationReport {
        return GraphVerificationReport::verify(
            graph: $graph,
            manifest: $manifest,
            coverageReport: $coverageReport,
            expectedFixture: $expectedFixture,
        );
    }
}
