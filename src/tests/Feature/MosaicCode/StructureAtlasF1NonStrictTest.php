<?php

// Intentionally WITHOUT declare(strict_types=1) to verify runtime rejection of PHP implicit type coercion (CE-04 / Section 6).

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Atlas\AtlasAdoptionEvaluation;
use App\MosaicCode\Atlas\AtlasAdoptionGate;
use App\MosaicCode\Atlas\AtlasAdoptionRecord;
use App\MosaicCode\Atlas\AtlasApplicabilityEvaluator;
use App\MosaicCode\Atlas\AtlasDiagnosisAssembler;
use App\MosaicCode\Atlas\AtlasDiagnosisBundle;
use App\MosaicCode\Atlas\AtlasDiagnosisRequest;
use App\MosaicCode\Atlas\AtlasFactRecord;
use App\MosaicCode\Atlas\AtlasFeatureObservation;
use App\MosaicCode\Atlas\AtlasPatternEvaluation;
use App\MosaicCode\Atlas\AtlasPatternRegistry;
use App\MosaicCode\Atlas\AtlasPolicyDeclaration;
use App\MosaicCode\Atlas\FeatureOrigin;
use App\MosaicCode\Graph\SnapshotId;
use Error;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class StructureAtlasF1NonStrictTest extends TestCase
{
    public function test_ce04_sealed_result_constructors_cannot_be_invoked_directly(): void
    {
        $sealedCount = 0;

        /** @var list<class-string> $sealedClasses */
        $sealedClasses = [
            AtlasPatternEvaluation::class,
            AtlasAdoptionEvaluation::class,
            AtlasPolicyDeclaration::class,
            AtlasDiagnosisBundle::class,
        ];

        foreach ($sealedClasses as $cls) {
            try {
                new $cls;
            } catch (Error) {
                $sealedCount++;
            }
        }

        self::assertSame(4, $sealedCount);
    }

    public function test_ce04_non_strict_types_callers_cannot_coerce_booleans_or_bypass_x_minus_x_plus_y_guard(): void
    {
        $snap = new SnapshotId('f1-nonstrict', 'imp-1', 'run-1', 'rev-1', '.');
        $r1 = AtlasPatternRegistry::sa01Catalog()->get('R1', 'sa-01.v1');
        self::assertNotNull($r1);

        $evaluator = new AtlasApplicabilityEvaluator;
        $gate = new AtlasAdoptionGate;

        $validEval = $evaluator->evaluateRule(
            $r1,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::SyntheticTestFeature, $snap)],
            [
                new AtlasFactRecord('g', 'quantity_sensitive', true, 'billing', $snap, 'calc', true),
                new AtlasFactRecord('e', 'flat_rate', false, 'billing', $snap, 'calc', true),
            ],
            true,
            'billing',
            $snap,
            'calc',
        );
        $validAdopt = AtlasAdoptionRecord::forRule($r1, 'billing', $snap, 'calc', true, 'fixture_owner');

        $rejected = 0;
        $badCalls = [
            // Non-strict string '0' attempting to disable requiresBehavioralObservation (x-x+y guard!)
            static fn () => $gate->evaluate($validEval, $validAdopt, ['fixture_owner'], [true], [], [], '0', true),
            // Non-strict string 'false' on observationsAreSyntacticOnly
            static fn () => $gate->evaluate($validEval, $validAdopt, ['fixture_owner'], [true], [], [], true, 'false'),
            // Non-strict int 1 on behavioralObservations element
            static fn () => $gate->evaluate($validEval, $validAdopt, ['fixture_owner'], [1]),
            // Non-strict string 'false' on sourceAnalysisTruncated in AtlasApplicabilityEvaluator
            static fn () => $evaluator->evaluateRule($r1, [], [], true, 'billing', $snap, 'calc', null, null, null, 'false'),
            // Non-strict int on targetId in evaluateAll
            static fn () => $evaluator->evaluateAll(new AtlasPatternRegistry([$r1]), [], [], true, 'billing', $snap, 123),
            // Non-strict string 'false' on AtlasAdoptionRecord approved
            static fn () => new AtlasAdoptionRecord('R1', 'output_depends_on_x', 'billing', $snap, 'calc', 'false', 'fixture_owner', $r1->version, $r1->contentDigest()),
            // Non-strict float 1.0 on AtlasFactRecord value
            static fn () => new AtlasFactRecord('f', 'quantity_sensitive', 1.0, 'billing', $snap, 'calc', true),
            // Non-strict int on AtlasPatternRegistry::get
            static fn () => AtlasPatternRegistry::sa01Catalog()->get(123, 'sa-01.v1'),
            // Non-strict invalid request to AtlasDiagnosisAssembler
            static fn () => (new AtlasDiagnosisAssembler)->assembleAndDiagnose('not_a_request'),
            // Non-strict string 'false' on AtlasPolicyDeclaration::evaluate
            static fn () => AtlasPolicyDeclaration::evaluate('not_target', $snap, [], [], [], [], [], [], 'false', false, null, null, false),
            // Non-strict null on AtlasAdoptionRecord approved
            static fn () => AtlasAdoptionRecord::forRule($r1, 'billing', $snap, 'calc', null, 'fixture_owner'),
            // Non-strict string '1' on AtlasDiagnosisRequest mappingEstablished
            static fn () => new AtlasDiagnosisRequest('not_target', 'not_graph', new AtlasPatternRegistry, 'billing', 'calc', '1'),
        ];

        foreach ($badCalls as $fn) {
            try {
                $fn();
            } catch (InvalidArgumentException) {
                $rejected++;
            }
        }

        self::assertSame(count($badCalls), $rejected);
    }
}
