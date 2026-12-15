<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\Extractor\UnresolvedReference;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\FileCoverageRecord;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphValidator;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\RelationCoverageRecord;
use App\MosaicCode\Graph\RelationCoverageStatus;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\Traversal\GraphExplorer;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalInput;
use App\MosaicCode\Graph\Traversal\TraversalLimits;
use App\MosaicCode\Graph\Traversal\TraversalMode;
use App\MosaicCode\Graph\Traversal\TraversalOutcome;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use App\MosaicCode\Graph\Traversal\TraversalResult;
use App\MosaicCode\Graph\TypedEdge;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Synthetic control test suite covering all 15 required Section 10 topologies/edge cases,
 * 4-level assurance separation, 3-way truncation separation, DVB anti-stale binding checks,
 * and coercive input rejection.
 */
final class WayfarerTraversalSyntheticControlTest extends TestCase
{
    private function snapshot(string $suffix = 's1'): SnapshotId
    {
        return new SnapshotId('repo-synth', "imp-{$suffix}", "run-{$suffix}", "rev-{$suffix}", 'root');
    }

    private function node(SnapshotId $snap, string $id, StructureType $type = StructureType::Method, ?string $path = null): StructureNode
    {
        $span = $path !== null ? new SourceRange($snap, $path, 1, 10, str_repeat('a', 64)) : null;

        return new StructureNode(new StructureRef($snap, $id), $type, $span);
    }

    private function edge(
        SnapshotId $snap,
        string $id,
        string $from,
        string $to,
        RelationType $type = RelationType::Calls,
        ?int $line = null,
    ): TypedEdge {
        $site = $line !== null ? new SourceRange($snap, 'src/App.php', $line, $line, str_repeat('a', 64)) : null;

        return new TypedEdge($id, new StructureRef($snap, $from), new StructureRef($snap, $to), $type, $site);
    }

    /**
     * Build a DVB-verified DeclaredScopeCovered TraversalInput for a synthetic graph.
     */
    private function verifiedCompleteInput(GraphResult $graph): TraversalInput
    {
        $snap = $graph->snapshot;
        $hash = str_repeat('a', 64);
        $manifest = new AnalysisTargetManifest(
            snapshot: $snap,
            files: [
                new ManifestFileEntry($snap, 'src/App.php', $hash, 100),
            ],
            declaredStructureTypes: [StructureType::Method],
            declaredRelationTypes: [RelationType::Calls],
        );
        $coverage = new CoverageReport(
            snapshot: $snap,
            claimedStatus: CoverageClaim::CompleteForDeclaredScope,
            fileRecords: [
                new FileCoverageRecord($snap, 'src/App.php', $hash, FileAnalysisStatus::Parsed),
            ],
            relationRecords: [
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope),
            ],
            unresolvedReferenceCount: 0,
            truncated: false,
        );
        $report = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $report->coverageVerdict);

        return new TraversalInput(
            graph: $graph,
            verificationReport: $report,
            coverageReport: $coverage,
            manifest: $manifest,
        );
    }

    // Case 1: Linear graph (A -> B -> C -> D)
    public function test_case_01_linear_graph(): void
    {
        $snap = $this->snapshot('c1');
        $graph = new GraphResult(
            $snap,
            [
                $this->node($snap, 'A', StructureType::Method, 'src/App.php'),
                $this->node($snap, 'B', StructureType::Method, 'src/App.php'),
                $this->node($snap, 'C', StructureType::Method, 'src/App.php'),
                $this->node($snap, 'D', StructureType::Method, 'src/App.php'),
            ],
            [
                $this->edge($snap, 'e1', 'A', 'B', RelationType::Calls, 2),
                $this->edge($snap, 'e2', 'B', 'C', RelationType::Calls, 4),
                $this->edge($snap, 'e3', 'C', 'D', RelationType::Calls, 6),
            ],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;
        $input = $this->verifiedCompleteInput($graph);

        $sp = $explorer->explore(
            $input,
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'A'),
                target: new StructureRef($snap, 'D'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );

        self::assertSame(TraversalOutcome::Found, $sp->outcome);
        self::assertCount(1, $sp->paths);
        self::assertSame(3, $sp->paths[0]->hopCount);
        self::assertSame(['A', 'B', 'C', 'D'], $sp->paths[0]->nodeIds());
        self::assertSame(['e1', 'e2', 'e3'], $sp->paths[0]->edgeIds());
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $sp->assurance->sourceAnalysisVerdict);
        self::assertTrue($sp->assurance->sourceAnalysisCompleteForDeclaredScope);
        self::assertTrue($sp->assurance->traversalCompletedWithinDeclaredContract);
        self::assertFalse($sp->assurance->realCodeRelationCompletenessProven);
    }

    // Case 2: Branching and diamond merge (A -> B -> D, A -> C -> D)
    public function test_case_02_branching_and_diamond_merge(): void
    {
        $snap = $this->snapshot('c2');
        $graph = new GraphResult(
            $snap,
            [$this->node($snap, 'A'), $this->node($snap, 'B'), $this->node($snap, 'C'), $this->node($snap, 'D')],
            [
                $this->edge($snap, 'e_ab', 'A', 'B'),
                $this->edge($snap, 'e_ac', 'A', 'C'),
                $this->edge($snap, 'e_bd', 'B', 'D'),
                $this->edge($snap, 'e_cd', 'C', 'D'),
            ],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;

        $sp = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'A'),
                target: new StructureRef($snap, 'D'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );

        self::assertSame(TraversalOutcome::Found, $sp->outcome);
        self::assertCount(2, $sp->paths);
        self::assertSame(['A', 'B', 'D'], $sp->paths[0]->nodeIds());
        self::assertSame(['A', 'C', 'D'], $sp->paths[1]->nodeIds());
    }

    // Case 3: Cycle (A -> B -> C -> A) terminates and preserves cycle edge without DAG-ifying
    public function test_case_03_cycle_terminates_and_preserves_cycle_edge(): void
    {
        $snap = $this->snapshot('c3');
        $graph = new GraphResult(
            $snap,
            [$this->node($snap, 'A'), $this->node($snap, 'B'), $this->node($snap, 'C')],
            [
                $this->edge($snap, 'e1', 'A', 'B'),
                $this->edge($snap, 'e2', 'B', 'C'),
                $this->edge($snap, 'e3', 'C', 'A'),
            ],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;

        $res = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::forwardReachability(new StructureRef($snap, 'A'), [RelationType::Calls]),
        );

        self::assertSame(TraversalOutcome::Found, $res->outcome);
        self::assertSame(['A', 'B', 'C'], $res->reachableNodeIds());
        self::assertSame(['e1', 'e2', 'e3'], $res->subgraph->edgeIds());
        self::assertFalse($res->limitsReport->explorationTruncated);
    }

    // Case 4: Self-edge (A -> A) preserved without infinite loop
    public function test_case_04_self_edge_preserved_and_zero_hop_shortest_path(): void
    {
        $snap = $this->snapshot('c4');
        $graph = new GraphResult(
            $snap,
            [$this->node($snap, 'A')],
            [$this->edge($snap, 'e_self', 'A', 'A')],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;

        $direct = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::directNeighbors(
                start: new StructureRef($snap, 'A'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );
        self::assertSame(TraversalOutcome::Found, $direct->outcome);
        self::assertSame(['A'], $direct->reachableNodeIds());
        self::assertSame(['e_self'], $direct->subgraph->edgeIds());

        $sp = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'A'),
                target: new StructureRef($snap, 'A'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );
        self::assertSame(TraversalOutcome::Found, $sp->outcome);
        self::assertCount(1, $sp->paths);
        self::assertSame(0, $sp->paths[0]->hopCount);
        self::assertSame(['A'], $sp->paths[0]->nodeIds());
        self::assertSame([], $sp->paths[0]->steps);
    }

    // Case 5: Parallel edges (e1: A -> B, e2: A -> B) preserved distinctly
    public function test_case_05_parallel_edges_preserved_distinctly(): void
    {
        $snap = $this->snapshot('c5');
        $graph = new GraphResult(
            $snap,
            [$this->node($snap, 'A'), $this->node($snap, 'B')],
            [
                $this->edge($snap, 'e_call_line_20', 'A', 'B', RelationType::Calls, 20),
                $this->edge($snap, 'e_call_line_10', 'A', 'B', RelationType::Calls, 10),
            ],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;

        $sp = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'A'),
                target: new StructureRef($snap, 'B'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );

        self::assertSame(TraversalOutcome::Found, $sp->outcome);
        self::assertCount(2, $sp->paths);
        self::assertSame(['e_call_line_10'], $sp->paths[0]->edgeIds());
        self::assertSame(['e_call_line_20'], $sp->paths[1]->edgeIds());
        self::assertSame(['e_call_line_10', 'e_call_line_20'], $sp->subgraph->edgeIds());
    }

    // Case 6: Disconnected graph -> NotFoundInObservedGraph (Level D still false)
    public function test_case_06_disconnected_graph_not_found_in_observed_graph(): void
    {
        $snap = $this->snapshot('c6');
        $graph = new GraphResult(
            $snap,
            [
                $this->node($snap, 'A', StructureType::Method, 'src/App.php'),
                $this->node($snap, 'B', StructureType::Method, 'src/App.php'),
                $this->node($snap, 'C', StructureType::Method, 'src/App.php'),
                $this->node($snap, 'D', StructureType::Method, 'src/App.php'),
            ],
            [
                $this->edge($snap, 'e1', 'A', 'B', RelationType::Calls, 2),
                $this->edge($snap, 'e2', 'C', 'D', RelationType::Calls, 6),
            ],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;
        $input = $this->verifiedCompleteInput($graph);

        $sp = $explorer->explore(
            $input,
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'A'),
                target: new StructureRef($snap, 'D'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );

        self::assertSame(TraversalOutcome::NotFoundInObservedGraph, $sp->outcome);
        self::assertSame([], $sp->paths);
        self::assertTrue($sp->assurance->sourceAnalysisCompleteForDeclaredScope);
        self::assertTrue($sp->assurance->traversalCompletedWithinDeclaredContract);
        self::assertFalse($sp->assurance->realCodeRelationCompletenessProven);
    }

    // Case 7: Isolated node (0 edges) -> NotFoundInObservedGraph even at maxDepth=0
    public function test_case_07_isolated_node_has_no_truncation_even_at_max_depth_zero(): void
    {
        $snap = $this->snapshot('c7');
        $graph = new GraphResult($snap, [$this->node($snap, 'Z')], [], AnalysisCoverage::Unestablished);
        $explorer = new GraphExplorer;

        $direct = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::directNeighbors(
                start: new StructureRef($snap, 'Z'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
                limits: new TraversalLimits(maxDepth: 0),
            ),
        );

        self::assertSame(TraversalOutcome::NotFoundInObservedGraph, $direct->outcome);
        self::assertSame([], $direct->reachableNodeIds());
        self::assertFalse($direct->limitsReport->truncatedByDepth);
        self::assertFalse($direct->limitsReport->explorationTruncated);
    }

    // Case 8: Multiple relation types (CONTAINS vs CALLS strictly separated)
    public function test_case_08_multiple_relation_types_strictly_separated(): void
    {
        $snap = $this->snapshot('c8');
        $graph = new GraphResult(
            $snap,
            [
                $this->node($snap, 'file:A', StructureType::File),
                $this->node($snap, 'class:A', StructureType::ClassDefinition),
                $this->node($snap, 'method:A::m', StructureType::Method),
                $this->node($snap, 'method:B::n', StructureType::Method),
            ],
            [
                $this->edge($snap, 'c1', 'file:A', 'class:A', RelationType::Contains),
                $this->edge($snap, 'c2', 'class:A', 'method:A::m', RelationType::Contains),
                $this->edge($snap, 'k1', 'method:A::m', 'method:B::n', RelationType::Calls),
            ],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;

        // CONTAINS-only cannot reach method:B::n from file:A
        $containsOnly = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'file:A'),
                target: new StructureRef($snap, 'method:B::n'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Contains],
            ),
        );
        self::assertSame(TraversalOutcome::NotFoundInObservedGraph, $containsOnly->outcome);

        // CALLS-only cannot leave file:A
        $callsOnly = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::forwardReachability(new StructureRef($snap, 'file:A'), [RelationType::Calls]),
        );
        self::assertSame(['file:A'], $callsOnly->reachableNodeIds());

        // CONTAINS + CALLS reaches method:B::n in 3 hops
        $both = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'file:A'),
                target: new StructureRef($snap, 'method:B::n'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls, RelationType::Contains],
            ),
        );
        self::assertSame(TraversalOutcome::Found, $both->outcome);
        self::assertSame(3, $both->paths[0]->hopCount);
    }

    // Case 9: Multiple equal-length shortest paths + resultsTruncated separation from explorationTruncated
    public function test_case_09_multiple_equal_length_shortest_paths_and_results_truncation(): void
    {
        $snap = $this->snapshot('c9');
        // 3 equal-length 2-hop paths: A -> B -> D (via e_bd1, e_bd2) and A -> C -> D
        $graph = new GraphResult(
            $snap,
            [$this->node($snap, 'A'), $this->node($snap, 'B'), $this->node($snap, 'C'), $this->node($snap, 'D')],
            [
                $this->edge($snap, 'e_ab', 'A', 'B'),
                $this->edge($snap, 'e_ac', 'A', 'C'),
                $this->edge($snap, 'e_bd1', 'B', 'D'),
                $this->edge($snap, 'e_bd2', 'B', 'D'),
                $this->edge($snap, 'e_cd', 'C', 'D'),
            ],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;

        $capped = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'A'),
                target: new StructureRef($snap, 'D'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
                limits: new TraversalLimits(maxResults: 2),
            ),
        );

        self::assertSame(TraversalOutcome::Found, $capped->outcome);
        self::assertCount(2, $capped->paths);
        self::assertTrue($capped->limitsReport->resultsTruncated);
        self::assertFalse($capped->limitsReport->explorationTruncated);
        self::assertFalse($capped->limitsReport->sourceAnalysisTruncated);
        self::assertTrue($capped->assurance->traversalCompletedWithinDeclaredContract);
        self::assertSame(['e_ab', 'e_bd1'], $capped->paths[0]->edgeIds());
        self::assertSame(['e_ab', 'e_bd2'], $capped->paths[1]->edgeIds());
    }

    // Case 10: Invalid start / invalid target
    public function test_case_10_invalid_start_and_invalid_target(): void
    {
        $snap = $this->snapshot('c10');
        $graph = new GraphResult($snap, [$this->node($snap, 'A')], [], AnalysisCoverage::Unestablished);
        $explorer = new GraphExplorer;

        $missingStart = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::forwardReachability(new StructureRef($snap, 'NOPE'), [RelationType::Calls]),
        );
        self::assertSame(TraversalOutcome::InvalidInput, $missingStart->outcome);
        self::assertSame('missing_start_node', $missingStart->diagnostics[0]->code);

        $missingTarget = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'A'),
                target: new StructureRef($snap, 'NOPE'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );
        self::assertSame(TraversalOutcome::InvalidInput, $missingTarget->outcome);
        self::assertSame('missing_target_node', $missingTarget->diagnostics[0]->code);
    }

    // Case 11: Different SnapshotId on start or target
    public function test_case_11_different_snapshot_id_rejected(): void
    {
        $snap1 = $this->snapshot('c11a');
        $snap2 = $this->snapshot('c11b');
        $graph = new GraphResult($snap1, [$this->node($snap1, 'A'), $this->node($snap1, 'B')], [], AnalysisCoverage::Unestablished);
        $explorer = new GraphExplorer;

        $badStart = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::forwardReachability(new StructureRef($snap2, 'A'), [RelationType::Calls]),
        );
        self::assertSame(TraversalOutcome::InvalidInput, $badStart->outcome);
        self::assertSame('start_snapshot_mismatch', $badStart->diagnostics[0]->code);

        $badTarget = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                start: new StructureRef($snap1, 'A'),
                target: new StructureRef($snap2, 'B'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );
        self::assertSame(TraversalOutcome::InvalidInput, $badTarget->outcome);
        self::assertSame('target_snapshot_mismatch', $badTarget->diagnostics[0]->code);
    }

    // Case 12: Partial input graph & sourceAnalysisTruncated separated from explorationTruncated
    public function test_case_12_partial_source_and_source_truncation_separation(): void
    {
        $snap = $this->snapshot('c12');
        $graph = new GraphResult(
            $snap,
            [$this->node($snap, 'A', StructureType::Method, 'src/A.php'), $this->node($snap, 'B', StructureType::Method, 'src/B.php')],
            [],
            AnalysisCoverage::Unestablished,
        );
        $unresolved = [
            new UnresolvedReference('src/A.php', 12, 'dynamic_call', '$fn()'),
            new UnresolvedReference('src/Other.php', 5, 'external_function', 'strlen()'),
        ];
        $input = new TraversalInput($graph, unresolvedReferences: $unresolved, sourceAnalysisTruncated: true);
        $explorer = new GraphExplorer;

        $res = $explorer->explore(
            $input,
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'A'),
                target: new StructureRef($snap, 'B'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
            ),
        );

        self::assertSame(TraversalOutcome::UndeterminedDueToPartialSource, $res->outcome);
        self::assertSame(CoverageVerdict::Partial, $res->assurance->sourceAnalysisVerdict);
        self::assertFalse($res->assurance->sourceAnalysisCompleteForDeclaredScope);
        self::assertTrue($res->assurance->traversalCompletedWithinDeclaredContract);
        self::assertFalse($res->assurance->realCodeRelationCompletenessProven);
        self::assertTrue($res->limitsReport->sourceAnalysisTruncated);
        self::assertFalse($res->limitsReport->explorationTruncated);
        self::assertFalse($res->limitsReport->resultsTruncated);
        self::assertSame(2, $res->totalUnresolvedReferenceCount);
        self::assertCount(1, $res->relevantUnresolvedReferences);
        self::assertSame('src/A.php', $res->relevantUnresolvedReferences[0]->path);
    }

    // Case 13: Empty graph -> InvalidInput (no exception)
    public function test_case_13_empty_graph(): void
    {
        $snap = $this->snapshot('c13');
        $graph = new GraphResult($snap, [], [], AnalysisCoverage::Unestablished);
        $explorer = new GraphExplorer;

        $res = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::forwardReachability(new StructureRef($snap, 'A'), [RelationType::Calls]),
        );

        self::assertSame(TraversalOutcome::InvalidInput, $res->outcome);
        self::assertSame('missing_start_node', $res->diagnostics[0]->code);
    }

    // Case 14: Limit 0 and exact boundaries (no dangling edges in subgraph when truncated!)
    public function test_case_14_limit_zero_and_exact_boundaries_preserve_subgraph_integrity(): void
    {
        $snap = $this->snapshot('c14');
        $graph = new GraphResult(
            $snap,
            [$this->node($snap, 'A'), $this->node($snap, 'B'), $this->node($snap, 'C')],
            [
                $this->edge($snap, 'e1', 'A', 'B'),
                $this->edge($snap, 'e2', 'A', 'C'),
            ],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;
        $validator = new GraphValidator;

        // maxVisitedNodes = 0
        $zeroNodes = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::forwardReachability(new StructureRef($snap, 'A'), [RelationType::Calls], new TraversalLimits(maxVisitedNodes: 0)),
        );
        self::assertSame(TraversalOutcome::TruncatedByLimits, $zeroNodes->outcome);
        self::assertTrue($zeroNodes->limitsReport->truncatedByVisitedNodes);
        self::assertSame([], $zeroNodes->subgraph->nodes);
        self::assertSame([], $zeroNodes->subgraph->edges);

        // maxVisitedNodes = 2 on A -> B, A -> C -> must stop before C AND must NOT leave dangling edge A -> C in subgraph!
        $twoNodes = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::forwardReachability(new StructureRef($snap, 'A'), [RelationType::Calls], new TraversalLimits(maxVisitedNodes: 2)),
        );
        self::assertSame(TraversalOutcome::TruncatedByLimits, $twoNodes->outcome);
        self::assertTrue($twoNodes->limitsReport->truncatedByVisitedNodes);
        self::assertSame(['A', 'B'], $twoNodes->subgraph->nodeIds());
        self::assertSame(['e1'], $twoNodes->subgraph->edgeIds());
        $subAsGraph = new GraphResult($snap, $twoNodes->subgraph->nodes, $twoNodes->subgraph->edges, AnalysisCoverage::Unestablished);
        self::assertSame([], $validator->validate($subAsGraph));

        // maxProcessedEdges = 0
        $zeroEdges = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::forwardReachability(new StructureRef($snap, 'A'), [RelationType::Calls], new TraversalLimits(maxProcessedEdges: 0)),
        );
        self::assertSame(TraversalOutcome::TruncatedByLimits, $zeroEdges->outcome);
        self::assertTrue($zeroEdges->limitsReport->truncatedByProcessedEdges);
        self::assertSame(['A'], $zeroEdges->subgraph->nodeIds());

        // maxDepth = 0 on node with outgoing edges -> truncatedByDepth
        $zeroDepth = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::directNeighbors(
                start: new StructureRef($snap, 'A'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
                limits: new TraversalLimits(maxDepth: 0),
            ),
        );
        self::assertSame(TraversalOutcome::TruncatedByLimits, $zeroDepth->outcome);
        self::assertTrue($zeroDepth->limitsReport->truncatedByDepth);

        // maxResults = 0 -> Found with resultsTruncated=true, explorationTruncated=false
        $zeroResults = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                start: new StructureRef($snap, 'A'),
                target: new StructureRef($snap, 'B'),
                direction: TraversalDirection::Forward,
                allowedRelationTypes: [RelationType::Calls],
                limits: new TraversalLimits(maxResults: 0),
            ),
        );
        self::assertSame(TraversalOutcome::Found, $zeroResults->outcome);
        self::assertSame([], $zeroResults->paths);
        self::assertTrue($zeroResults->limitsReport->resultsTruncated);
        self::assertFalse($zeroResults->limitsReport->explorationTruncated);
    }

    // Case 15: Input enumeration order invariance
    public function test_case_15_input_enumeration_order_invariance(): void
    {
        $snap = $this->snapshot('c15');
        $nodesA = [$this->node($snap, 'A'), $this->node($snap, 'B'), $this->node($snap, 'C'), $this->node($snap, 'D')];
        $edgesA = [
            $this->edge($snap, 'e1', 'A', 'B'),
            $this->edge($snap, 'e2', 'A', 'C'),
            $this->edge($snap, 'e3', 'B', 'D'),
            $this->edge($snap, 'e4', 'C', 'D'),
            $this->edge($snap, 'e5', 'B', 'D'),
        ];

        $nodesB = array_reverse($nodesA);
        $edgesB = array_reverse($edgesA);

        $g1 = new GraphResult($snap, $nodesA, $edgesA, AnalysisCoverage::Unestablished);
        $g2 = new GraphResult($snap, $nodesB, $edgesB, AnalysisCoverage::Unestablished);
        $explorer = new GraphExplorer;

        $query = TraversalQuery::shortestPath(
            start: new StructureRef($snap, 'A'),
            target: new StructureRef($snap, 'D'),
            direction: TraversalDirection::Forward,
            allowedRelationTypes: [RelationType::Calls],
        );
        $r1 = $explorer->explore(new TraversalInput($g1), $query);
        $r2 = $explorer->explore(new TraversalInput($g2), $query);

        self::assertSame($r1->binding->canonicalGraphDigest, $r2->binding->canonicalGraphDigest);
        self::assertSame($r1->toArray(), $r2->toArray());
    }

    // DVB & security boundary: malformed graph, stale GraphVerificationReport, inconsistent CoverageReport
    public function test_dvb_boundaries_reject_malformed_graph_and_stale_verification_report(): void
    {
        $snap = $this->snapshot('dvb');
        $explorer = new GraphExplorer;

        // 1. Dangling edge endpoint -> Level A fails -> InvalidInput
        $badGraph = new GraphResult(
            $snap,
            [$this->node($snap, 'A')],
            [$this->edge($snap, 'e_bad', 'A', 'GHOST')],
            AnalysisCoverage::Unestablished,
        );
        $badRes = $explorer->explore(
            new TraversalInput($badGraph),
            TraversalQuery::forwardReachability(new StructureRef($snap, 'A'), [RelationType::Calls]),
        );
        self::assertSame(TraversalOutcome::InvalidInput, $badRes->outcome);
        self::assertFalse($badRes->assurance->inputGraphIntegrityPassed);

        // 2. Stale GraphVerificationReport attached to a modified graph with the SAME SnapshotId -> rejected!
        $origGraph = new GraphResult(
            $snap,
            [
                $this->node($snap, 'A', StructureType::Method, 'src/App.php'),
                $this->node($snap, 'B', StructureType::Method, 'src/App.php'),
            ],
            [$this->edge($snap, 'e1', 'A', 'B', RelationType::Calls, 3)],
            AnalysisCoverage::Unestablished,
        );
        $verified = $this->verifiedCompleteInput($origGraph);

        $modifiedGraph = new GraphResult(
            $snap,
            [
                $this->node($snap, 'A', StructureType::Method, 'src/App.php'),
                $this->node($snap, 'B', StructureType::Method, 'src/App.php'),
            ],
            [], // edge silently removed after verification!
            AnalysisCoverage::Unestablished,
        );
        $staleInput = new TraversalInput(
            graph: $modifiedGraph,
            verificationReport: $verified->verificationReport,
            coverageReport: $verified->coverageReport,
            manifest: $verified->manifest,
        );
        $staleRes = $explorer->explore(
            $staleInput,
            TraversalQuery::forwardReachability(new StructureRef($snap, 'A'), [RelationType::Calls]),
        );
        self::assertSame(TraversalOutcome::InvalidInput, $staleRes->outcome);
        self::assertSame('stale_verification_report', $staleRes->diagnostics[0]->code);

        // 3. Contradictory CoverageReport (different snapshot than GraphResult) -> rejected!
        $otherSnap = $this->snapshot('dvb-other');
        $mismatchedCoverage = new CoverageReport(
            snapshot: $otherSnap,
            claimedStatus: CoverageClaim::Partial,
            fileRecords: [],
            relationRecords: [],
        );
        $inconsistentInput = new TraversalInput(
            graph: $origGraph,
            coverageReport: $mismatchedCoverage,
        );
        $inconsistentRes = $explorer->explore(
            $inconsistentInput,
            TraversalQuery::forwardReachability(new StructureRef($snap, 'A'), [RelationType::Calls]),
        );
        self::assertSame(TraversalOutcome::InvalidInput, $inconsistentRes->outcome);
        self::assertNotEmpty($inconsistentRes->diagnostics);
    }

    // Coercive caller input & constructor sealing checks
    public function test_coercive_caller_inputs_and_sealed_result_constructor(): void
    {
        // TraversalResult constructor must be private
        $ref = new ReflectionClass(TraversalResult::class);
        self::assertTrue($ref->getConstructor()?->isPrivate());

        // Negative limits rejected
        $this->expectException(InvalidArgumentException::class);
        new TraversalLimits(maxDepth: -1);
    }

    public function test_traversal_query_rejects_contradictory_mode_parameters(): void
    {
        $snap = $this->snapshot('qcheck');
        $a = new StructureRef($snap, 'A');
        $b = new StructureRef($snap, 'B');

        // Empty allowedRelationTypes
        try {
            new TraversalQuery(TraversalMode::ForwardReachability, $a, TraversalDirection::Forward, []);
            self::fail('Expected InvalidArgumentException for empty allowedRelationTypes');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // ShortestPath without target
        try {
            new TraversalQuery(TraversalMode::ShortestPath, $a, TraversalDirection::Forward, [RelationType::Calls], null);
            self::fail('Expected InvalidArgumentException for ShortestPath without target');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // ForwardReachability with Backward direction
        try {
            new TraversalQuery(TraversalMode::ForwardReachability, $a, TraversalDirection::Backward, [RelationType::Calls]);
            self::fail('Expected InvalidArgumentException for ForwardReachability with Backward direction');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // ForwardReachability with unexpected target
        try {
            new TraversalQuery(TraversalMode::ForwardReachability, $a, TraversalDirection::Forward, [RelationType::Calls], $b);
            self::fail('Expected InvalidArgumentException for ForwardReachability with target');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Coercive string passed to TraversalLimits
        try {
            new TraversalLimits(maxDepth: '3');
            self::fail('Expected InvalidArgumentException for string maxDepth');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}
