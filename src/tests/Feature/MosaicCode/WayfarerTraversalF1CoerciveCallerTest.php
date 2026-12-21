<?php

// Deliberately WITHOUT declare(strict_types=1) to verify G1-P03-F1 coercive caller boundaries.

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\Traversal\RelationScopeCoverageStatus;
use App\MosaicCode\Graph\Traversal\TraversalAssurance;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalLimits;
use App\MosaicCode\Graph\Traversal\TraversalLimitsReport;
use App\MosaicCode\Graph\Traversal\TraversalPath;
use App\MosaicCode\Graph\Traversal\TraversalResult;
use App\MosaicCode\Graph\Traversal\TraversalStep;
use App\MosaicCode\Graph\Traversal\TraversalSubgraph;
use App\MosaicCode\Graph\Traversal\TraversalSubjectBinding;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Non-strict_types coercive caller regression test suite for G1-P03-F1 (CE-P03-R1-01b).
 */
final class WayfarerTraversalF1CoerciveCallerTest extends TestCase
{
    private function assertRejected(callable $fn, string $label): void
    {
        try {
            $fn();
            self::fail("Expected InvalidArgumentException for: {$label}");
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_all_public_traversal_dtos_reject_coercive_and_contradictory_inputs(): void
    {
        $snap = new SnapshotId('p', 'i', 'r', 'rev', '.');
        $otherSnap = new SnapshotId('p2', 'i', 'r', 'rev', '.');
        $a = new StructureRef($snap, 'A');
        $b = new StructureRef($snap, 'B');
        $x = new StructureRef($snap, 'X');

        // 1. TraversalAssurance: rejects coercive bools, Failed + complete=true, invalid notes, queryRelationScopeCovered mismatch
        $this->assertRejected(
            static fn () => new TraversalAssurance(1, CoverageVerdict::Partial, false, true, false, []),
            'TraversalAssurance coercive int bool',
        );
        $this->assertRejected(
            static fn () => new TraversalAssurance(true, CoverageVerdict::Failed, true, true, false, []),
            'TraversalAssurance Failed with sourceComplete=true',
        );
        $this->assertRejected(
            static fn () => new TraversalAssurance(false, CoverageVerdict::Partial, false, true, false, []),
            'TraversalAssurance Level A false with completed=true',
        );
        $this->assertRejected(
            // @phpstan-ignore argument.type (deliberately testing runtime rejection of associative array)
            static fn () => new TraversalAssurance(true, CoverageVerdict::Partial, false, true, false, ['k' => 'v']),
            'TraversalAssurance associative guaranteesAndLimitations',
        );
        $this->assertRejected(
            static fn () => new TraversalAssurance(
                true,
                CoverageVerdict::DeclaredScopeCovered,
                true,
                true,
                false,
                ['note'],
                CoverageVerdict::DeclaredScopeCovered,
                true,
                ['Calls' => RelationScopeCoverageStatus::OutOfDeclaredScope],
            ),
            'TraversalAssurance queryRelationScopeCovered=true with OutOfDeclaredScope relation',
        );

        // 2. TraversalLimitsReport: rejects negative counts, string ints, returned > lowerBound, exact/null mismatch
        $limits = new TraversalLimits;
        $this->assertRejected(
            static fn () => new TraversalLimitsReport($limits, '-1', 0, 0, 0, 0, false, false, false, false),
            'TraversalLimitsReport string negative depth',
        );
        $this->assertRejected(
            static fn () => new TraversalLimitsReport($limits, 0, 0, 0, 1, 999, false, false, false, false),
            'TraversalLimitsReport returned > total',
        );
        $this->assertRejected(
            static fn () => new TraversalLimitsReport($limits, 0, 0, 0, 0, 0, 0, false, false, false),
            'TraversalLimitsReport int bool truncatedByDepth',
        );
        $this->assertRejected(
            static fn () => new TraversalLimitsReport($limits, 0, 0, 0, null, 2, false, false, false, false, false, 3, false),
            'TraversalLimitsReport totalCountExact=false with resultsTruncated=false',
        );
        $this->assertRejected(
            static fn () => new TraversalLimitsReport($limits, 0, 0, 0, 5, 2, false, false, false, false, false, 5, true),
            'TraversalLimitsReport exact total > returned with resultsTruncated=false',
        );

        // 3. TraversalStep: rejects directional endpoint mismatch & snapshot mismatch
        $this->assertRejected(
            static fn () => new TraversalStep('e1', RelationType::Calls, TraversalDirection::Forward, $a, $b, $x, $b),
            'TraversalStep Forward from !== edgeSource',
        );
        $this->assertRejected(
            static fn () => new TraversalStep('e1', RelationType::Calls, TraversalDirection::Backward, $a, $b, $a, $b),
            'TraversalStep Backward from !== edgeTarget',
        );
        $this->assertRejected(
            static fn () => new TraversalStep('e1', RelationType::Calls, TraversalDirection::Forward, $a, new StructureRef($otherSnap, 'B'), $a, new StructureRef($otherSnap, 'B')),
            'TraversalStep cross-snapshot endpoints',
        );

        // 4. TraversalPath: rejects coercive int criterion, unsupported criterion, associative nodes list
        $this->assertRejected(
            static fn () => new TraversalPath([$a], [], 123),
            'TraversalPath coercive int evaluationCriterion',
        );
        $this->assertRejected(
            static fn () => new TraversalPath([$a], [], 'arbitrary_criterion'),
            'TraversalPath unsupported evaluationCriterion',
        );
        $this->assertRejected(
            // @phpstan-ignore argument.type (deliberately testing runtime rejection of non-list nodes array)
            static fn () => new TraversalPath([1 => $a], []),
            'TraversalPath associative nodes array',
        );

        // 5. TraversalSubgraph: rejects arbitrary strings, missing nodeDepths, unknown traversedEdgeIds
        $this->assertRejected(
            // @phpstan-ignore argument.type (deliberately testing runtime rejection of non-StructureNode entry)
            static fn () => new TraversalSubgraph($snap, ['not-a-node'], [], []),
            'TraversalSubgraph non-StructureNode entry',
        );
        $this->assertRejected(
            // @phpstan-ignore argument.type (deliberately testing runtime rejection of non-TypedEdge entry)
            static fn () => new TraversalSubgraph($snap, [], ['not-an-edge'], []),
            'TraversalSubgraph non-TypedEdge entry',
        );
        $this->assertRejected(
            static fn () => new TraversalSubgraph($snap, [], [], [], ['ghost_edge']),
            'TraversalSubgraph traversedEdgeIds not in edges',
        );

        // 6. TraversalSubjectBinding::create and TraversalResult::execute reject wrong types
        $this->assertRejected(
            static fn () => TraversalSubjectBinding::create('not-input', 'not-query'),
            'TraversalSubjectBinding::create wrong types',
        );
        $this->assertRejected(
            static fn () => TraversalResult::execute('not-input', 'not-query'),
            'TraversalResult::execute wrong types',
        );
    }
}
