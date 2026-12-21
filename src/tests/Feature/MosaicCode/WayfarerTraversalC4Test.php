<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\Traversal\GraphExplorer;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalLimits;
use App\MosaicCode\Graph\Traversal\TraversalOutcome;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Real C4 (samples/reservation-app) 4-version traversal verification for G1-P03.
 *
 * Uses the audited G1-E01-F2 PhpProjectGraphExtractor untouched and verifies
 * forward/backward CALLS, CONTAINS separation, refactored 2-hop chain,
 * cross-version SnapshotId separation, Partial coverage propagation, and determinism.
 */
final class WayfarerTraversalC4Test extends TestCase
{
    private const BASE_REVISION = '53eb9cc83a57a3f02e2576c1f8accf26cf192f2b';

    private const NS = 'Sample\\ReservationApp';

    private function extractC4(string $variant): PhpGraphExtractionResult
    {
        $extractor = new PhpProjectGraphExtractor;
        $baseRoot = dirname(__DIR__, 3);
        $relDir = "samples/reservation-app/{$variant}";
        $snapshot = new SnapshotId(
            'sample-reservation-app',
            "imp-{$variant}",
            "run-{$variant}",
            self::BASE_REVISION.":{$variant}",
            $relDir,
        );

        return $extractor->extractFromDirectory($baseRoot, $relDir, $snapshot);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: int, 3: int}>
     */
    public static function c4VariantsProvider(): array
    {
        // [variant, errors->minutes line, price->minutes line, expected total unresolved refs]
        return [
            'marked' => ['marked', 35, 15, 11],
            'unmarked' => ['unmarked', 31, 14, 11],
            'fixed' => ['fixed', 31, 14, 9],
            'refactored' => ['refactored', 38, 17, 11],
        ];
    }

    #[DataProvider('c4VariantsProvider')]
    public function test_c4_forward_and_backward_calls_and_contains_separation(
        string $variant,
        int $expectedErrorsCallLine,
        int $expectedPriceCallLine,
        int $expectedTotalUnresolved,
    ): void {
        $extracted = $this->extractC4($variant);
        $snapshot = $extracted->graph->snapshot;
        $explorer = new GraphExplorer;

        $errorsRef = new StructureRef($snapshot, 'method:'.self::NS.'\\ReservationRules::errors');
        $minutesRef = new StructureRef($snapshot, 'method:'.self::NS.'\\Reservation::minutes');
        $priceRef = new StructureRef($snapshot, 'method:'.self::NS.'\\PriceCalculator::price');
        $feeRef = new StructureRef($snapshot, 'method:'.self::NS.'\\CancellationPolicy::fee');

        // 1. Forward CALLS shortest path: ReservationRules::errors -> Reservation::minutes
        $forwardPathResult = $explorer->exploreExtractionResult(
            $extracted,
            TraversalQuery::shortestPath(
                start: $errorsRef,
                target: $minutesRef,
                allowedRelationTypes: [RelationType::Calls],
                direction: TraversalDirection::Forward,
            ),
        );

        self::assertSame(TraversalOutcome::Found, $forwardPathResult->outcome);
        self::assertTrue($forwardPathResult->assurance->inputGraphIntegrityPassed);
        self::assertSame(CoverageVerdict::Partial, $forwardPathResult->assurance->sourceAnalysisVerdict);
        self::assertFalse($forwardPathResult->assurance->sourceAnalysisCompleteForDeclaredScope);
        self::assertTrue($forwardPathResult->assurance->traversalCompletedWithinDeclaredContract);
        self::assertFalse($forwardPathResult->assurance->realCodeRelationCompletenessProven);
        self::assertFalse($forwardPathResult->assurance->backwardCallsIncluded);
        self::assertSame($expectedTotalUnresolved, $forwardPathResult->totalUnresolvedReferenceCount);
        self::assertNotEmpty($forwardPathResult->relevantUnresolvedReferences);
        self::assertCount(1, $forwardPathResult->paths);
        self::assertSame(1, $forwardPathResult->paths[0]->hopCount);
        self::assertSame('minimum_edge_count', $forwardPathResult->paths[0]->evaluationCriterion);
        self::assertSame($expectedErrorsCallLine, $forwardPathResult->paths[0]->steps[0]->site?->startLine);
        self::assertSame('app/ReservationRules.php', $forwardPathResult->paths[0]->steps[0]->site->path);
        self::assertSame($extracted->verificationReport->subject->graphDigest, $forwardPathResult->binding->verificationGraphDigest);
        self::assertSame($extracted->verificationReport->subject->manifestDigest, $forwardPathResult->binding->manifestDigest);

        // 2. Backward CALLS reachability from Reservation::minutes -> finds PriceCalculator::price and ReservationRules::errors
        $backwardCalls = $explorer->exploreExtractionResult(
            $extracted,
            TraversalQuery::backwardReachability(
                start: $minutesRef,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );

        self::assertSame(TraversalOutcome::Found, $backwardCalls->outcome);
        self::assertTrue($backwardCalls->assurance->backwardCallsIncluded);
        self::assertFalse($backwardCalls->assurance->realCodeRelationCompletenessProven);
        self::assertSame(
            [
                'method:'.self::NS.'\\Reservation::minutes',
                'method:'.self::NS.'\\PriceCalculator::price',
                'method:'.self::NS.'\\ReservationRules::errors',
            ],
            $backwardCalls->reachableNodeIds(),
        );
        self::assertTrue(
            array_any(
                $backwardCalls->assurance->guaranteesAndLimitations,
                static fn (string $note): bool => str_contains($note, 'Backward CALLS') && str_contains($note, 'causality'),
            ),
        );

        // Verify call-site line numbers preserved in subgraph edges
        $callSiteLinesBySource = [];
        foreach ($backwardCalls->subgraph->edges as $edge) {
            $callSiteLinesBySource[$edge->source->nodeId] = $edge->site?->startLine;
        }
        self::assertSame($expectedErrorsCallLine, $callSiteLinesBySource[$errorsRef->nodeId] ?? null);
        self::assertSame($expectedPriceCallLine, $callSiteLinesBySource[$priceRef->nodeId] ?? null);

        // 3. CONTAINS hierarchy traversal: file -> class -> method (strictly separate from CALLS)
        $fileRef = new StructureRef($snapshot, 'file:app/Reservation.php');
        $containsForward = $explorer->exploreExtractionResult(
            $extracted,
            TraversalQuery::forwardReachability(
                start: $fileRef,
                allowedRelationTypes: [RelationType::Contains],
            ),
        );

        self::assertSame(TraversalOutcome::Found, $containsForward->outcome);
        self::assertFalse($containsForward->assurance->backwardCallsIncluded);
        self::assertSame(
            [
                'file:app/Reservation.php',
                'class:'.self::NS.'\\Reservation',
                'method:'.self::NS.'\\Reservation::__construct',
                'method:'.self::NS.'\\Reservation::minutes',
            ],
            $containsForward->reachableNodeIds(),
        );

        // Backward CONTAINS from Reservation::minutes finds only its owning class and file (never CALLS callers)
        $containsBackward = $explorer->exploreExtractionResult(
            $extracted,
            TraversalQuery::backwardReachability(
                start: $minutesRef,
                allowedRelationTypes: [RelationType::Contains],
            ),
        );
        self::assertSame(
            [
                'method:'.self::NS.'\\Reservation::minutes',
                'class:'.self::NS.'\\Reservation',
                'file:app/Reservation.php',
            ],
            $containsBackward->reachableNodeIds(),
        );

        // 4. Unreachable CALLS pair on Partial C4 graph -> MUST be UndeterminedDueToPartialSource (never NotFoundInObservedGraph)
        $unreachable = $explorer->exploreExtractionResult(
            $extracted,
            TraversalQuery::shortestPath(
                start: $priceRef,
                target: $feeRef,
                allowedRelationTypes: [RelationType::Calls],
                direction: TraversalDirection::Forward,
            ),
        );
        self::assertSame(TraversalOutcome::UndeterminedDueToPartialSource, $unreachable->outcome);
        self::assertSame([], $unreachable->paths);
        self::assertTrue($unreachable->assurance->traversalCompletedWithinDeclaredContract);
        self::assertFalse($unreachable->assurance->sourceAnalysisCompleteForDeclaredScope);
        self::assertFalse($unreachable->assurance->realCodeRelationCompletenessProven);

        // 5. Determinism check: re-running same query produces byte-identical serialization
        $repeat = $explorer->exploreExtractionResult(
            $extracted,
            TraversalQuery::backwardReachability(
                start: $minutesRef,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );
        self::assertSame($backwardCalls->toArray(), $repeat->toArray());
        self::assertSame($backwardCalls->binding->toArray(), $repeat->binding->toArray());
    }

    public function test_c4_refactored_two_hop_cancellation_chain_and_depth_limit_contrast(): void
    {
        $refactored = $this->extractC4('refactored');
        $marked = $this->extractC4('marked');
        $explorer = new GraphExplorer;

        $refSnap = $refactored->graph->snapshot;
        $feeRef = new StructureRef($refSnap, 'method:'.self::NS.'\\CancellationPolicy::fee');
        $canCancelRef = new StructureRef($refSnap, 'method:'.self::NS.'\\CancellationPolicy::canCancel');
        $deadlineRef = new StructureRef($refSnap, 'method:'.self::NS.'\\CancellationPolicy::deadline');

        // Full 2-hop shortest path in refactored: fee -> canCancel -> deadline
        $twoHop = $explorer->exploreExtractionResult(
            $refactored,
            TraversalQuery::shortestPath(
                start: $feeRef,
                target: $deadlineRef,
                allowedRelationTypes: [RelationType::Calls],
                direction: TraversalDirection::Forward,
            ),
        );

        self::assertSame(TraversalOutcome::Found, $twoHop->outcome);
        self::assertCount(1, $twoHop->paths);
        self::assertSame(2, $twoHop->paths[0]->hopCount);
        self::assertSame(
            [$feeRef->nodeId, $canCancelRef->nodeId, $deadlineRef->nodeId],
            $twoHop->paths[0]->nodeIds(),
        );
        self::assertSame(19, $twoHop->paths[0]->steps[0]->site?->startLine);
        self::assertSame(14, $twoHop->paths[0]->steps[1]->site?->startLine);

        // With maxDepth = 1, shortest path fee -> deadline MUST report TruncatedByLimits (not NotFound / not Undetermined)
        $depthOne = $explorer->exploreExtractionResult(
            $refactored,
            TraversalQuery::shortestPath(
                start: $feeRef,
                target: $deadlineRef,
                allowedRelationTypes: [RelationType::Calls],
                direction: TraversalDirection::Forward,
                limits: new TraversalLimits(maxDepth: 1),
            ),
        );

        self::assertSame(TraversalOutcome::TruncatedByLimits, $depthOne->outcome);
        self::assertTrue($depthOne->limitsReport->truncatedByDepth);
        self::assertTrue($depthOne->limitsReport->explorationTruncated);
        self::assertFalse($depthOne->limitsReport->sourceAnalysisTruncated);
        self::assertFalse($depthOne->limitsReport->resultsTruncated);
        self::assertFalse($depthOne->assurance->traversalCompletedWithinDeclaredContract);

        // Depth-bounded subgraph with maxDepth = 1 vs maxDepth = 2
        $sub1 = $explorer->exploreExtractionResult(
            $refactored,
            TraversalQuery::depthBoundedSubgraph(
                start: $feeRef,
                allowedRelationTypes: [RelationType::Calls],
                direction: TraversalDirection::Forward,
                limits: new TraversalLimits(maxDepth: 1),
            ),
        );
        self::assertSame(TraversalOutcome::Found, $sub1->outcome);
        self::assertFalse($sub1->limitsReport->truncatedByDepth);
        self::assertTrue($sub1->assurance->traversalCompletedWithinDeclaredContract);
        self::assertSame([$feeRef->nodeId, $canCancelRef->nodeId], $sub1->reachableNodeIds());

        $sub2 = $explorer->exploreExtractionResult(
            $refactored,
            TraversalQuery::depthBoundedSubgraph(
                start: $feeRef,
                allowedRelationTypes: [RelationType::Calls],
                direction: TraversalDirection::Forward,
                limits: new TraversalLimits(maxDepth: 2),
            ),
        );
        self::assertSame(TraversalOutcome::Found, $sub2->outcome);
        self::assertSame([$feeRef->nodeId, $canCancelRef->nodeId, $deadlineRef->nodeId], $sub2->reachableNodeIds());

        // Marked does NOT contain CancellationPolicy::deadline -> InvalidInput (missing_target_node)
        $markedSnap = $marked->graph->snapshot;
        $markedMissingDeadline = $explorer->exploreExtractionResult(
            $marked,
            TraversalQuery::shortestPath(
                start: new StructureRef($markedSnap, 'method:'.self::NS.'\\CancellationPolicy::fee'),
                target: new StructureRef($markedSnap, 'method:'.self::NS.'\\CancellationPolicy::deadline'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );
        self::assertSame(TraversalOutcome::InvalidInput, $markedMissingDeadline->outcome);
        self::assertSame('missing_target_node', $markedMissingDeadline->diagnostics[0]->code);
    }

    public function test_c4_cross_version_snapshot_mismatch_is_rejected_as_invalid_input(): void
    {
        $marked = $this->extractC4('marked');
        $unmarked = $this->extractC4('unmarked');
        $explorer = new GraphExplorer;

        $unmarkedStart = new StructureRef(
            $unmarked->graph->snapshot,
            'method:'.self::NS.'\\ReservationRules::errors',
        );

        $result = $explorer->exploreExtractionResult(
            $marked,
            TraversalQuery::forwardReachability(
                start: $unmarkedStart,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );

        self::assertSame(TraversalOutcome::InvalidInput, $result->outcome);
        self::assertSame('start_snapshot_mismatch', $result->diagnostics[0]->code);
        self::assertSame([], $result->reachableNodes);
        self::assertSame([], $result->subgraph->nodes);
    }

    public function test_c4_direction_and_relation_combination_differences(): void
    {
        $marked = $this->extractC4('marked');
        $snap = $marked->graph->snapshot;
        $explorer = new GraphExplorer;

        $minutesRef = new StructureRef($snap, 'method:'.self::NS.'\\Reservation::minutes');

        // Forward CALLS from Reservation::minutes -> no outgoing in-project CALLS on Partial graph -> UndeterminedDueToPartialSource
        $forwardDirect = $explorer->exploreExtractionResult(
            $marked,
            TraversalQuery::directNeighbors(
                start: $minutesRef,
                allowedRelationTypes: [RelationType::Calls],
                direction: TraversalDirection::Forward,
            ),
        );
        self::assertSame(TraversalOutcome::UndeterminedDueToPartialSource, $forwardDirect->outcome);
        self::assertSame([], $forwardDirect->reachableNodeIds());

        // Both directions with CALLS + CONTAINS reaches class + file + callers
        $bothAll = $explorer->exploreExtractionResult(
            $marked,
            TraversalQuery::directNeighbors(
                start: $minutesRef,
                allowedRelationTypes: [RelationType::Calls, RelationType::Contains],
                direction: TraversalDirection::Both,
            ),
        );
        self::assertSame(TraversalOutcome::Found, $bothAll->outcome);
        self::assertTrue($bothAll->assurance->backwardCallsIncluded);
        self::assertSame(
            [
                'class:'.self::NS.'\\Reservation',
                'method:'.self::NS.'\\PriceCalculator::price',
                'method:'.self::NS.'\\ReservationRules::errors',
            ],
            $bothAll->reachableNodeIds(),
        );
    }
}
