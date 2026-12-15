<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\Extractor\UnresolvedReference;
use App\MosaicCode\Graph\GraphCoverageConsistencyChecker;
use App\MosaicCode\Graph\GraphDiagnostic;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphValidator;
use App\MosaicCode\Graph\RelationCoverageRecord;
use App\MosaicCode\Graph\RelationCoverageStatus;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\TypedEdge;
use InvalidArgumentException;
use LogicException;
use SplQueue;

/**
 * Immutable, sealed traversal result produced exclusively by executing verified exploration
 * through `TraversalResult::execute()` (invoked by `GraphExplorer::explore()`).
 *
 * Construction is strictly private and no raw-data `build()` factory exists, preventing any
 * standard public caller from fabricating verified/completed results without running Level A
 * validation, DVB evidence binding, relation-scope coverage checks, bounded exploration, and
 * post-condition invariant verification. (Reflection under arbitrary code execution privilege
 * is outside the standard public API threat boundary.)
 */
final readonly class TraversalResult
{
    /**
     * @param  list<StructureRef>  $reachableNodes
     * @param  list<TraversalPath>  $paths
     * @param  list<UnresolvedReference>  $relevantUnresolvedReferences
     * @param  list<GraphDiagnostic>  $diagnostics
     */
    private function __construct(
        public TraversalQuery $query,
        public TraversalOutcome $outcome,
        public TraversalSubjectBinding $binding,
        public TraversalAssurance $assurance,
        public TraversalLimitsReport $limitsReport,
        public TraversalSubgraph $subgraph,
        public array $reachableNodes,
        public array $paths,
        public ?int $observedShortestDistance,
        public array $relevantUnresolvedReferences,
        public int $totalUnresolvedReferenceCount,
        public array $diagnostics,
    ) {}

    public static function executeOnExtractionResult(
        PhpGraphExtractionResult $extractionResult,
        TraversalQuery $query,
        ?GraphValidator $graphValidator = null,
    ): self {
        return self::execute(TraversalInput::fromExtractionResult($extractionResult), $query, $graphValidator);
    }

    /**
     * Sole public factory: executes full Level A integrity checks, DVB evidence binding &
     * contradiction checks, per-relation coverage classification, bounded exploration, and
     * post-condition invariant verification before constructing a TraversalResult.
     */
    public static function execute(
        mixed $input,
        mixed $query,
        ?GraphValidator $graphValidator = null,
    ): self {
        if (! $input instanceof TraversalInput) {
            throw new InvalidArgumentException('input must be an instance of TraversalInput.');
        }

        if (! $query instanceof TraversalQuery) {
            throw new InvalidArgumentException('query must be an instance of TraversalQuery.');
        }

        $validator = $graphValidator ?? new GraphValidator;
        $graph = $input->graph;

        /** @var list<GraphDiagnostic> $diagnostics */
        $diagnostics = [];

        // 1. Level A: Fresh internal graph reference & schema validation via GraphValidator.
        $rawRefViolations = $validator->validate($graph);
        foreach ($rawRefViolations as $v) {
            $diagnostics[] = new GraphDiagnostic(
                $v['code'],
                $v['path'],
                "Input graph integrity violation '{$v['code']}' at '{$v['path']}'.",
            );
        }
        $inputGraphIntegrityPassed = $rawRefViolations === [];

        // Create subject binding carrying graphSubjectValid and full non-graph evidence digest.
        $binding = TraversalSubjectBinding::create($input, $query, $inputGraphIntegrityPassed);

        // 2. DVB subject-binding, contradiction, and standalone CoverageReport/Manifest checks.
        if ($input->verificationReport !== null) {
            $vReport = $input->verificationReport;
            $vSubject = $vReport->subject;

            if (! $vSubject->matchesGraph($graph)) {
                $diagnostics[] = new GraphDiagnostic(
                    'stale_verification_report',
                    'input.verificationReport',
                    'GraphVerificationReport subject binding does not match the provided GraphResult or SnapshotId.',
                );
            }
            if ($input->coverageReport !== null && ! $vSubject->matchesCoverage($input->coverageReport)) {
                $diagnostics[] = new GraphDiagnostic(
                    'stale_verification_coverage_binding',
                    'input.coverageReport',
                    'GraphVerificationReport subject binding does not match the provided CoverageReport.',
                );
            }
            if ($input->manifest !== null && ! $vSubject->matchesManifest($input->manifest)) {
                $diagnostics[] = new GraphDiagnostic(
                    'stale_verification_manifest_binding',
                    'input.manifest',
                    'GraphVerificationReport subject binding does not match the provided AnalysisTargetManifest.',
                );
            }
            if (! $vReport->referenceIntegrityPassed) {
                $diagnostics[] = new GraphDiagnostic(
                    'verification_report_integrity_failed',
                    'input.verificationReport.referenceIntegrityPassed',
                    'GraphVerificationReport reports failed Level A reference integrity.',
                );
            }
            if ($vReport->declaredScopeCoveragePassed && ($input->unresolvedReferences !== [] || $input->sourceAnalysisTruncated)) {
                $diagnostics[] = new GraphDiagnostic(
                    'contradictory_verified_evidence',
                    'input.verificationReport',
                    'Verified DeclaredScopeCovered report contradicts supplied unresolvedReferences or sourceAnalysisTruncated=true.',
                );
            }
        }

        if ($input->coverageReport !== null) {
            $covCheck = GraphCoverageConsistencyChecker::check(
                graph: $graph,
                coverageReport: $input->coverageReport,
                recordExpectedSnapshot: $graph->snapshot,
                recordSnapshotOwnerLabel: 'graph',
                checkSourceRangeHashAgainstCoverage: true,
            );
            foreach ($covCheck['coverageViolations'] as $diag) {
                $diagnostics[] = $diag;
            }

            if ($input->unresolvedReferences !== [] && $input->coverageReport->unresolvedReferenceCount === 0) {
                $diagnostics[] = new GraphDiagnostic(
                    'contradictory_unresolved_count',
                    'input.unresolvedReferences',
                    'Supplied unresolvedReferences is non-empty while CoverageReport claims unresolvedReferenceCount === 0.',
                );
            }

            if (
                $input->explicitSourceAnalysisTruncated
                && ! $input->coverageReport->truncated
                && $input->coverageReport->claimedStatus === CoverageClaim::CompleteForDeclaredScope
            ) {
                $diagnostics[] = new GraphDiagnostic(
                    'contradictory_truncation_claim',
                    'input.sourceAnalysisTruncated',
                    'sourceAnalysisTruncated=true contradicts CoverageReport CompleteForDeclaredScope claim with truncated=false.',
                );
            }
        }

        if ($input->manifest !== null) {
            if (! $input->manifest->snapshot->equals($graph->snapshot)) {
                $diagnostics[] = new GraphDiagnostic(
                    'manifest_snapshot_mismatch',
                    'input.manifest.snapshot',
                    'AnalysisTargetManifest snapshot does not match GraphResult snapshot.',
                );
            } elseif ($input->verificationReport === null && $inputGraphIntegrityPassed) {
                // Reuse audited GraphScopeValidator to enforce manifest file hashes, line bounds, and declared types.
                $probeCoverage = $input->coverageReport ?? new CoverageReport(
                    snapshot: $graph->snapshot,
                    claimedStatus: CoverageClaim::Unestablished,
                    fileRecords: [],
                    relationRecords: [],
                );
                $scopeCheck = (new GraphScopeValidator)->validate($graph, $input->manifest, $probeCoverage);
                foreach ($scopeCheck->scopeAndRangeViolations as $diag) {
                    $diagnostics[] = $diag;
                }
                if ($input->coverageReport !== null) {
                    foreach ($scopeCheck->coverageViolations as $diag) {
                        $diagnostics[] = $diag;
                    }
                }
            }
        }

        // 3. Query snapshot & node existence checks.
        if (! $query->start->snapshot->equals($graph->snapshot)) {
            $diagnostics[] = new GraphDiagnostic(
                'start_snapshot_mismatch',
                'query.start.snapshot',
                "Start StructureRef '{$query->start->nodeId}' belongs to a different SnapshotId than the input GraphResult.",
            );
        }

        if ($query->target !== null && ! $query->target->snapshot->equals($graph->snapshot)) {
            $diagnostics[] = new GraphDiagnostic(
                'target_snapshot_mismatch',
                'query.target.snapshot',
                "Target StructureRef '{$query->target->nodeId}' belongs to a different SnapshotId than the input GraphResult.",
            );
        }

        /** @var array<string, StructureNode> $nodesById */
        $nodesById = [];
        foreach ($graph->nodes as $node) {
            $nodesById[$node->reference->nodeId] = $node;
        }
        ksort($nodesById, SORT_STRING);

        if (! isset($nodesById[$query->start->nodeId])) {
            $diagnostics[] = new GraphDiagnostic(
                'missing_start_node',
                'query.start',
                "Start node '{$query->start->nodeId}' does not exist in GraphResult.",
            );
        }

        if ($query->target !== null && ! isset($nodesById[$query->target->nodeId])) {
            $diagnostics[] = new GraphDiagnostic(
                'missing_target_node',
                'query.target',
                "Target node '{$query->target->nodeId}' does not exist in GraphResult.",
            );
        }

        // 4. Resolve overall Level B AND per-query requested relation coverage without ever upgrading.
        $hasInputContradiction = $diagnostics !== [];
        $coverageEval = self::evaluateSourceAndRelationCoverage(
            input: $input,
            query: $query,
            inputGraphIntegrityPassed: $inputGraphIntegrityPassed,
            hasInputContradiction: $hasInputContradiction,
        );
        $totalUnresolvedCount = max(
            count($input->unresolvedReferences),
            $input->coverageReport !== null ? $input->coverageReport->unresolvedReferenceCount : 0,
        );

        if ($diagnostics !== []) {
            $assurance = new TraversalAssurance(
                inputGraphIntegrityPassed: $inputGraphIntegrityPassed,
                sourceAnalysisVerdict: $coverageEval['sourceVerdict'],
                sourceAnalysisCompleteForDeclaredScope: $coverageEval['sourceCompleteForScope'],
                traversalCompletedWithinDeclaredContract: false,
                backwardCallsIncluded: $query->includesBackwardCalls(),
                guaranteesAndLimitations: self::buildAssuranceNotes(
                    query: $query,
                    explorationTruncated: false,
                    inducedEdgeSetComplete: true,
                    coverageEval: $coverageEval,
                    sourceAnalysisTruncated: $input->sourceAnalysisTruncated,
                    totalUnresolvedCount: $totalUnresolvedCount,
                ),
                queryScopeCoverageVerdict: $coverageEval['queryScopeVerdict'],
                queryRelationScopeCovered: false,
                queryRelationCoverage: $coverageEval['queryRelationCoverage'],
            );

            return self::finalizeAndAssert(
                graph: $graph,
                query: $query,
                outcome: TraversalOutcome::InvalidInput,
                binding: $binding,
                assurance: $assurance,
                limitsReport: new TraversalLimitsReport(
                    configuredLimits: $query->limits,
                    maxDepthReached: 0,
                    visitedNodeCount: 0,
                    processedEdgeCount: 0,
                    totalMatchedResultCount: 0,
                    returnedResultCount: 0,
                    truncatedByDepth: false,
                    truncatedByVisitedNodes: false,
                    truncatedByProcessedEdges: false,
                    sourceAnalysisTruncated: $input->sourceAnalysisTruncated,
                    resultsTruncatedOverride: false,
                    matchedResultCountLowerBound: 0,
                    totalCountExact: true,
                ),
                subgraph: new TraversalSubgraph($graph->snapshot, [], [], [], [], true),
                reachableNodes: [],
                paths: [],
                observedShortestDistance: null,
                relevantUnresolvedReferences: [],
                totalUnresolvedReferenceCount: $totalUnresolvedCount,
                diagnostics: $diagnostics,
            );
        }

        // 5. Build canonical, order-invariant adjacency index preserving cycles, self-edges, parallel edges.
        $adjacency = self::buildCanonicalAdjacency($graph, $query);

        if ($query->mode === TraversalMode::ShortestPath) {
            return self::runShortestPath(
                input: $input,
                query: $query,
                binding: $binding,
                nodesById: $nodesById,
                adjacency: $adjacency,
                coverageEval: $coverageEval,
                totalUnresolvedCount: $totalUnresolvedCount,
            );
        }

        return self::runBoundedBfs(
            input: $input,
            query: $query,
            binding: $binding,
            nodesById: $nodesById,
            adjacency: $adjacency,
            coverageEval: $coverageEval,
            totalUnresolvedCount: $totalUnresolvedCount,
        );
    }

    /**
     * @return list<string>
     */
    public function reachableNodeIds(): array
    {
        return array_map(static fn (StructureRef $ref): string => $ref->nodeId, $this->reachableNodes);
    }

    /**
     * Serializable projection suitable for downstream G2 (#37) / G3 (#38) / G4 (#40) / G5 (#39) adapters.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'query' => $this->query->toArray(),
            'outcome' => $this->outcome->value,
            'observed_shortest_distance' => $this->observedShortestDistance,
            'binding' => $this->binding->toArray(),
            'assurance' => $this->assurance->toArray(),
            'limits' => $this->limitsReport->toArray(),
            'reachable_node_ids' => $this->reachableNodeIds(),
            'paths' => array_map(static fn (TraversalPath $p): array => $p->toArray(), $this->paths),
            'subgraph' => $this->subgraph->toArray(),
            'uncertainty' => [
                'total_unresolved_reference_count' => $this->totalUnresolvedReferenceCount,
                'relevant_unresolved_references' => array_map(
                    static fn (UnresolvedReference $u): array => $u->toArray(),
                    $this->relevantUnresolvedReferences,
                ),
            ],
            'diagnostics' => array_map(
                static fn (GraphDiagnostic $d): array => $d->toArray(),
                $this->diagnostics,
            ),
        ];
    }

    /**
     * @param  array<string, StructureNode>  $nodesById
     * @param  array<string, list<array{edge: TypedEdge, direction: TraversalDirection, neighborId: string}>>  $adjacency
     * @param  array{
     *     sourceVerdict: CoverageVerdict,
     *     sourceCompleteForScope: bool,
     *     queryScopeVerdict: CoverageVerdict,
     *     queryRelationScopeCovered: bool,
     *     queryRelationCoverage: array<string, RelationScopeCoverageStatus>,
     *     queryKnownIncomplete: bool,
     *     auxiliaryUnresolvedDetailsOmitted: bool,
     * }  $coverageEval
     */
    private static function runBoundedBfs(
        TraversalInput $input,
        TraversalQuery $query,
        TraversalSubjectBinding $binding,
        array $nodesById,
        array $adjacency,
        array $coverageEval,
        int $totalUnresolvedCount,
    ): self {
        $limits = $query->limits;
        $startId = $query->start->nodeId;
        $isDirectNeighbors = $query->mode === TraversalMode::DirectNeighbors;
        $isDepthBoundedSubgraph = $query->mode === TraversalMode::DepthBoundedSubgraph;
        $effectiveMaxDepth = $isDirectNeighbors ? min(1, $limits->maxDepth) : $limits->maxDepth;

        /** @var array<string, int> $visitedDepths */
        $visitedDepths = [];
        /** @var array<string, true> $directNeighborIds */
        $directNeighborIds = [];
        /** @var array<string, TypedEdge> $subgraphEdgesById */
        $subgraphEdgesById = [];
        /** @var array<string, true> $traversedEdgeIdSet */
        $traversedEdgeIdSet = [];
        $processedEdgeCount = 0;
        $maxDepthReached = 0;
        $truncatedByDepth = false;
        $truncatedByVisitedNodes = false;
        $truncatedByProcessedEdges = false;

        if ($limits->maxVisitedNodes === 0) {
            $truncatedByVisitedNodes = true;
        } else {
            $visitedDepths[$startId] = 0;
            /** @var SplQueue<string> $queue */
            $queue = new SplQueue;
            $queue->enqueue($startId);

            while (! $queue->isEmpty()) {
                $currentId = $queue->dequeue();
                $depth = $visitedDepths[$currentId];
                $incident = $adjacency[$currentId] ?? [];

                if ($incident === []) {
                    continue;
                }

                if ($depth >= $effectiveMaxDepth) {
                    // Depth semantics by mode:
                    // - DirectNeighbors (maxDepth >= 1): depth 1 defines the mode contract (not truncation).
                    // - DepthBoundedSubgraph: `maxDepth` defines the requested subgraph radius (not truncation).
                    // - ForwardReachability / BackwardReachability / DirectNeighbors(maxDepth=0):
                    //   reaching maxDepth with unvisited neighbors (or any incident edge at depth 0) IS truncation.
                    if ($isDepthBoundedSubgraph) {
                        continue;
                    }

                    if (! $isDirectNeighbors || $limits->maxDepth === 0) {
                        foreach ($incident as $step) {
                            if ($limits->maxDepth === 0 || ! isset($visitedDepths[$step['neighborId']])) {
                                $truncatedByDepth = true;
                                break;
                            }
                        }
                    }

                    continue;
                }

                foreach ($incident as $step) {
                    if ($processedEdgeCount >= $limits->maxProcessedEdges) {
                        $truncatedByProcessedEdges = true;
                        break 2;
                    }

                    $edge = $step['edge'];
                    $nextId = $step['neighborId'];
                    $isNewNode = ! isset($visitedDepths[$nextId]);

                    if ($isNewNode && count($visitedDepths) >= $limits->maxVisitedNodes) {
                        $truncatedByVisitedNodes = true;
                        break 2;
                    }

                    $processedEdgeCount++;
                    $subgraphEdgesById[$edge->id] = $edge;
                    $traversedEdgeIdSet[$edge->id] = true;

                    if ($isDirectNeighbors && $depth === 0) {
                        $directNeighborIds[$nextId] = true;
                    }

                    if ($isNewNode) {
                        $nextDepth = $depth + 1;
                        $visitedDepths[$nextId] = $nextDepth;
                        if ($nextDepth > $maxDepthReached) {
                            $maxDepthReached = $nextDepth;
                        }
                        $queue->enqueue($nextId);
                    }
                }
            }
        }

        // Induced-edge closure on visited nodes for allowed relation types (bounded by maxProcessedEdges).
        // Ensures edges between already-visited nodes (e.g., triangle B->C or cycle B->A at depth=maxDepth)
        // are never silently omitted; if maxProcessedEdges blocks closure, incompleteness is explicitly flagged.
        $inducedEdgeSetComplete = self::completeInducedSubgraphEdges(
            graph: $input->graph,
            query: $query,
            visitedDepths: $visitedDepths,
            subgraphEdgesById: $subgraphEdgesById,
            processedEdgeCount: $processedEdgeCount,
            maxProcessedEdges: $limits->maxProcessedEdges,
            truncatedByProcessedEdges: $truncatedByProcessedEdges,
        );

        $subgraph = self::buildSubgraph(
            snapshot: $input->graph->snapshot,
            nodesById: $nodesById,
            visitedDepths: $visitedDepths,
            subgraphEdgesById: $subgraphEdgesById,
            traversedEdgeIds: array_keys($traversedEdgeIdSet),
            inducedEdgeSetComplete: $inducedEdgeSetComplete,
        );

        /** @var list<StructureRef> $allMatchedRefs */
        $allMatchedRefs = [];
        if ($isDirectNeighbors) {
            $neighborIds = array_keys($directNeighborIds);
            sort($neighborIds, SORT_STRING);
            foreach ($neighborIds as $nid) {
                $allMatchedRefs[] = $nodesById[$nid]->reference;
            }
        } else {
            $orderedIds = array_keys($visitedDepths);
            usort($orderedIds, static function (string $a, string $b) use ($visitedDepths): int {
                $cmp = $visitedDepths[$a] <=> $visitedDepths[$b];

                return $cmp !== 0 ? $cmp : strcmp($a, $b);
            });
            foreach ($orderedIds as $nid) {
                $allMatchedRefs[] = $nodesById[$nid]->reference;
            }
        }

        $totalMatchedCount = count($allMatchedRefs);
        $returnedRefs = array_slice($allMatchedRefs, 0, $limits->maxResults);

        $limitsReport = new TraversalLimitsReport(
            configuredLimits: $limits,
            maxDepthReached: $maxDepthReached,
            visitedNodeCount: count($visitedDepths),
            processedEdgeCount: $processedEdgeCount,
            totalMatchedResultCount: $totalMatchedCount,
            returnedResultCount: count($returnedRefs),
            truncatedByDepth: $truncatedByDepth,
            truncatedByVisitedNodes: $truncatedByVisitedNodes,
            truncatedByProcessedEdges: $truncatedByProcessedEdges,
            sourceAnalysisTruncated: $input->sourceAnalysisTruncated,
            resultsTruncatedOverride: $totalMatchedCount > count($returnedRefs),
            matchedResultCountLowerBound: $totalMatchedCount,
            totalCountExact: true,
        );

        // Reachability includes the start for context. Only a radius-zero subgraph
        // explicitly requests the start alone. Evaluate before maxResults projection.
        $hasMatch = $isDirectNeighbors
            ? $totalMatchedCount > 0
            : $totalMatchedCount > 1 || ($isDepthBoundedSubgraph && $limits->maxDepth === 0);

        if ($limitsReport->explorationTruncated) {
            $outcome = TraversalOutcome::TruncatedByLimits;
        } elseif (! $hasMatch) {
            $outcome = $coverageEval['queryKnownIncomplete']
                ? TraversalOutcome::UndeterminedDueToPartialSource
                : TraversalOutcome::NotFoundInObservedGraph;
        } else {
            $outcome = TraversalOutcome::Found;
        }

        $relevantUnresolved = self::filterRelevantUnresolved($subgraph, $input->unresolvedReferences);

        $assurance = new TraversalAssurance(
            inputGraphIntegrityPassed: true,
            sourceAnalysisVerdict: $coverageEval['sourceVerdict'],
            sourceAnalysisCompleteForDeclaredScope: $coverageEval['sourceCompleteForScope'],
            traversalCompletedWithinDeclaredContract: ! $limitsReport->explorationTruncated,
            backwardCallsIncluded: $query->includesBackwardCalls(),
            guaranteesAndLimitations: self::buildAssuranceNotes(
                query: $query,
                explorationTruncated: $limitsReport->explorationTruncated,
                inducedEdgeSetComplete: $inducedEdgeSetComplete,
                coverageEval: $coverageEval,
                sourceAnalysisTruncated: $input->sourceAnalysisTruncated,
                totalUnresolvedCount: $totalUnresolvedCount,
            ),
            queryScopeCoverageVerdict: $coverageEval['queryScopeVerdict'],
            queryRelationScopeCovered: $coverageEval['queryRelationScopeCovered'],
            queryRelationCoverage: $coverageEval['queryRelationCoverage'],
        );

        return self::finalizeAndAssert(
            graph: $input->graph,
            query: $query,
            outcome: $outcome,
            binding: $binding,
            assurance: $assurance,
            limitsReport: $limitsReport,
            subgraph: $subgraph,
            reachableNodes: $returnedRefs,
            paths: [],
            observedShortestDistance: null,
            relevantUnresolvedReferences: $relevantUnresolved,
            totalUnresolvedReferenceCount: $totalUnresolvedCount,
            diagnostics: [],
        );
    }

    /**
     * Layered BFS minimum-edge-count shortest-path search with overflow-safe bounded path
     * reconstruction (never computes `maxResults + 1` as an integer limit; never enumerates
     * exponential path sets; strictly separates exact total count vs lower bound).
     *
     * @param  array<string, StructureNode>  $nodesById
     * @param  array<string, list<array{edge: TypedEdge, direction: TraversalDirection, neighborId: string}>>  $adjacency
     * @param  array{
     *     sourceVerdict: CoverageVerdict,
     *     sourceCompleteForScope: bool,
     *     queryScopeVerdict: CoverageVerdict,
     *     queryRelationScopeCovered: bool,
     *     queryRelationCoverage: array<string, RelationScopeCoverageStatus>,
     *     queryKnownIncomplete: bool,
     *     auxiliaryUnresolvedDetailsOmitted: bool,
     * }  $coverageEval
     */
    private static function runShortestPath(
        TraversalInput $input,
        TraversalQuery $query,
        TraversalSubjectBinding $binding,
        array $nodesById,
        array $adjacency,
        array $coverageEval,
        int $totalUnresolvedCount,
    ): self {
        $limits = $query->limits;
        $startId = $query->start->nodeId;
        /** @var StructureRef $targetRef */
        $targetRef = $query->target;
        $targetId = $targetRef->nodeId;

        /** @var array<string, int> $visitedDepths */
        $visitedDepths = [];
        /** @var array<string, list<TraversalStep>> $parentSteps */
        $parentSteps = [];
        /** @var array<string, TypedEdge> $subgraphEdgesById */
        $subgraphEdgesById = [];
        /** @var array<string, true> $traversedEdgeIdSet */
        $traversedEdgeIdSet = [];
        $processedEdgeCount = 0;
        $maxDepthReached = 0;
        $truncatedByDepth = false;
        $truncatedByVisitedNodes = false;
        $truncatedByProcessedEdges = false;
        $targetFoundDepth = null;

        if ($limits->maxVisitedNodes === 0) {
            $truncatedByVisitedNodes = true;
        } elseif ($startId === $targetId) {
            $visitedDepths[$startId] = 0;
            $targetFoundDepth = 0;
        } else {
            $visitedDepths[$startId] = 0;
            /** @var SplQueue<string> $queue */
            $queue = new SplQueue;
            $queue->enqueue($startId);

            while (! $queue->isEmpty()) {
                $currentId = $queue->dequeue();
                $depth = $visitedDepths[$currentId];

                if ($targetFoundDepth !== null && $depth >= $targetFoundDepth) {
                    continue;
                }

                $incident = $adjacency[$currentId] ?? [];
                if ($incident === []) {
                    continue;
                }

                if ($depth >= $limits->maxDepth) {
                    foreach ($incident as $step) {
                        if (! isset($visitedDepths[$step['neighborId']])) {
                            $truncatedByDepth = true;
                            break;
                        }
                    }

                    continue;
                }

                foreach ($incident as $step) {
                    if ($processedEdgeCount >= $limits->maxProcessedEdges) {
                        $truncatedByProcessedEdges = true;
                        break 2;
                    }

                    $edge = $step['edge'];
                    $nextId = $step['neighborId'];
                    $stepDir = $step['direction'];
                    $nextDepth = $depth + 1;
                    $isNewNode = ! isset($visitedDepths[$nextId]);

                    if ($isNewNode && count($visitedDepths) >= $limits->maxVisitedNodes) {
                        $truncatedByVisitedNodes = true;
                        break 2;
                    }

                    $processedEdgeCount++;
                    $subgraphEdgesById[$edge->id] = $edge;
                    $traversedEdgeIdSet[$edge->id] = true;

                    if ($isNewNode) {
                        $visitedDepths[$nextId] = $nextDepth;
                        if ($nextDepth > $maxDepthReached) {
                            $maxDepthReached = $nextDepth;
                        }

                        if ($nextId === $targetId) {
                            $targetFoundDepth = $nextDepth;
                        } else {
                            $queue->enqueue($nextId);
                        }
                    }

                    if ($visitedDepths[$nextId] === $nextDepth) {
                        $parentSteps[$nextId][] = new TraversalStep(
                            edgeId: $edge->id,
                            relationType: $edge->type,
                            traversedDirection: $stepDir,
                            from: $nodesById[$currentId]->reference,
                            to: $nodesById[$nextId]->reference,
                            edgeSource: $edge->source,
                            edgeTarget: $edge->target,
                            site: $edge->site,
                        );
                    }
                }
            }
        }

        // Reconstruct up to `maxResults` deterministic shortest paths without `maxResults + 1` overflow.
        /** @var list<TraversalPath> $paths */
        $paths = [];
        $hasMorePaths = false;
        /** @var ?int $totalMatchedCount */
        $totalMatchedCount = 0;
        $matchedLowerBound = 0;
        $totalCountExact = true;

        if ($targetFoundDepth !== null) {
            if ($startId === $targetId) {
                $totalMatchedCount = 1;
                $matchedLowerBound = 1;
                $totalCountExact = true;
                if ($limits->maxResults >= 1) {
                    $paths[] = new TraversalPath([$nodesById[$startId]->reference], []);
                } else {
                    $hasMorePaths = true;
                }
            } else {
                $paths = self::reconstructBoundedShortestPaths(
                    startId: $startId,
                    targetId: $targetId,
                    nodesById: $nodesById,
                    parentSteps: $parentSteps,
                    maxPathsToCollect: $limits->maxResults,
                    hasMorePaths: $hasMorePaths,
                );
                if ($hasMorePaths) {
                    $totalMatchedCount = null;
                    $totalCountExact = false;
                    $matchedLowerBound = count($paths) < PHP_INT_MAX ? count($paths) + 1 : PHP_INT_MAX;
                } else {
                    $totalMatchedCount = count($paths);
                    $matchedLowerBound = count($paths);
                    $totalCountExact = true;
                }
            }
        }

        // Induced-edge closure on visited nodes (bounded by maxProcessedEdges).
        $inducedEdgeSetComplete = self::completeInducedSubgraphEdges(
            graph: $input->graph,
            query: $query,
            visitedDepths: $visitedDepths,
            subgraphEdgesById: $subgraphEdgesById,
            processedEdgeCount: $processedEdgeCount,
            maxProcessedEdges: $limits->maxProcessedEdges,
            truncatedByProcessedEdges: $truncatedByProcessedEdges,
        );

        $subgraph = self::buildSubgraph(
            snapshot: $input->graph->snapshot,
            nodesById: $nodesById,
            visitedDepths: $visitedDepths,
            subgraphEdgesById: $subgraphEdgesById,
            traversedEdgeIds: array_keys($traversedEdgeIdSet),
            inducedEdgeSetComplete: $inducedEdgeSetComplete,
        );

        // Edge closure can also exhaust the budget. The paths already witnessed
        // remain a lower bound, even when no path has been observed yet.
        if ($truncatedByDepth || $truncatedByVisitedNodes || $truncatedByProcessedEdges) {
            $totalMatchedCount = null;
            $totalCountExact = false;
        }

        $orderedReachableIds = array_keys($visitedDepths);
        usort($orderedReachableIds, static function (string $a, string $b) use ($visitedDepths): int {
            $cmp = $visitedDepths[$a] <=> $visitedDepths[$b];

            return $cmp !== 0 ? $cmp : strcmp($a, $b);
        });
        $reachableRefs = array_map(
            static fn (string $nid): StructureRef => $nodesById[$nid]->reference,
            $orderedReachableIds,
        );

        $limitsReport = new TraversalLimitsReport(
            configuredLimits: $limits,
            maxDepthReached: $maxDepthReached,
            visitedNodeCount: count($visitedDepths),
            processedEdgeCount: $processedEdgeCount,
            totalMatchedResultCount: $totalMatchedCount,
            returnedResultCount: count($paths),
            truncatedByDepth: $truncatedByDepth,
            truncatedByVisitedNodes: $truncatedByVisitedNodes,
            truncatedByProcessedEdges: $truncatedByProcessedEdges,
            sourceAnalysisTruncated: $input->sourceAnalysisTruncated,
            resultsTruncatedOverride: $hasMorePaths,
            matchedResultCountLowerBound: $matchedLowerBound,
            totalCountExact: $totalCountExact,
        );

        if ($targetFoundDepth !== null) {
            $outcome = TraversalOutcome::Found;
        } elseif ($limitsReport->explorationTruncated) {
            $outcome = TraversalOutcome::TruncatedByLimits;
        } elseif ($coverageEval['queryKnownIncomplete']) {
            $outcome = TraversalOutcome::UndeterminedDueToPartialSource;
        } else {
            $outcome = TraversalOutcome::NotFoundInObservedGraph;
        }

        $relevantUnresolved = self::filterRelevantUnresolved($subgraph, $input->unresolvedReferences);

        $assurance = new TraversalAssurance(
            inputGraphIntegrityPassed: true,
            sourceAnalysisVerdict: $coverageEval['sourceVerdict'],
            sourceAnalysisCompleteForDeclaredScope: $coverageEval['sourceCompleteForScope'],
            traversalCompletedWithinDeclaredContract: ! $limitsReport->explorationTruncated,
            backwardCallsIncluded: $query->includesBackwardCalls(),
            guaranteesAndLimitations: self::buildAssuranceNotes(
                query: $query,
                explorationTruncated: $limitsReport->explorationTruncated,
                inducedEdgeSetComplete: $inducedEdgeSetComplete,
                coverageEval: $coverageEval,
                sourceAnalysisTruncated: $input->sourceAnalysisTruncated,
                totalUnresolvedCount: $totalUnresolvedCount,
            ),
            queryScopeCoverageVerdict: $coverageEval['queryScopeVerdict'],
            queryRelationScopeCovered: $coverageEval['queryRelationScopeCovered'],
            queryRelationCoverage: $coverageEval['queryRelationCoverage'],
        );

        return self::finalizeAndAssert(
            graph: $input->graph,
            query: $query,
            outcome: $outcome,
            binding: $binding,
            assurance: $assurance,
            limitsReport: $limitsReport,
            subgraph: $subgraph,
            reachableNodes: $reachableRefs,
            paths: $paths,
            observedShortestDistance: $targetFoundDepth,
            relevantUnresolvedReferences: $relevantUnresolved,
            totalUnresolvedReferenceCount: $totalUnresolvedCount,
            diagnostics: [],
        );
    }

    /**
     * Collect remaining allowed-relation edges whose endpoints are both in `$visitedDepths`
     * without exceeding `$maxProcessedEdges`.
     *
     * @param  array<string, int>  $visitedDepths
     * @param  array<string, TypedEdge>  $subgraphEdgesById
     */
    private static function completeInducedSubgraphEdges(
        GraphResult $graph,
        TraversalQuery $query,
        array $visitedDepths,
        array &$subgraphEdgesById,
        int &$processedEdgeCount,
        int $maxProcessedEdges,
        bool &$truncatedByProcessedEdges,
    ): bool {
        if ($visitedDepths === []) {
            return true;
        }

        /** @var array<string, true> $allowedSet */
        $allowedSet = [];
        foreach ($query->allowedRelationTypes as $rel) {
            $allowedSet[$rel->name] = true;
        }

        /** @var list<TypedEdge> $candidates */
        $candidates = [];
        foreach ($graph->edges as $edge) {
            if (! isset($allowedSet[$edge->type->name])) {
                continue;
            }
            if (isset($subgraphEdgesById[$edge->id])) {
                continue;
            }
            if (isset($visitedDepths[$edge->source->nodeId]) && isset($visitedDepths[$edge->target->nodeId])) {
                $candidates[] = $edge;
            }
        }

        if ($candidates === []) {
            return true;
        }

        usort($candidates, static fn (TypedEdge $a, TypedEdge $b): int => strcmp($a->id, $b->id));

        foreach ($candidates as $edge) {
            if ($processedEdgeCount >= $maxProcessedEdges) {
                $truncatedByProcessedEdges = true;

                return false;
            }
            $processedEdgeCount++;
            $subgraphEdgesById[$edge->id] = $edge;
        }

        return true;
    }

    /**
     * Build a canonical, input-order-independent adjacency index for allowed relation types & direction.
     *
     * @return array<string, list<array{edge: TypedEdge, direction: TraversalDirection, neighborId: string}>>
     */
    private static function buildCanonicalAdjacency(GraphResult $graph, TraversalQuery $query): array
    {
        /** @var array<string, true> $allowedSet */
        $allowedSet = [];
        foreach ($query->allowedRelationTypes as $rel) {
            $allowedSet[$rel->name] = true;
        }

        $allowForward = $query->direction === TraversalDirection::Forward || $query->direction === TraversalDirection::Both;
        $allowBackward = $query->direction === TraversalDirection::Backward || $query->direction === TraversalDirection::Both;

        /** @var array<string, list<array{edge: TypedEdge, direction: TraversalDirection, neighborId: string}>> $adj */
        $adj = [];

        foreach ($graph->edges as $edge) {
            if (! isset($allowedSet[$edge->type->name])) {
                continue;
            }

            $srcId = $edge->source->nodeId;
            $dstId = $edge->target->nodeId;

            if ($allowForward) {
                $adj[$srcId][] = [
                    'edge' => $edge,
                    'direction' => TraversalDirection::Forward,
                    'neighborId' => $dstId,
                ];
            }

            if ($allowBackward) {
                $adj[$dstId][] = [
                    'edge' => $edge,
                    'direction' => TraversalDirection::Backward,
                    'neighborId' => $srcId,
                ];
            }
        }

        foreach ($adj as $nodeId => $entries) {
            usort($entries, static function (array $a, array $b): int {
                $c = strcmp($a['neighborId'], $b['neighborId']);
                if ($c !== 0) {
                    return $c;
                }
                $c = strcmp($a['direction']->value, $b['direction']->value);
                if ($c !== 0) {
                    return $c;
                }
                $c = strcmp($a['edge']->type->name, $b['edge']->type->name);
                if ($c !== 0) {
                    return $c;
                }

                return strcmp($a['edge']->id, $b['edge']->id);
            });
            $adj[$nodeId] = $entries;
        }
        ksort($adj, SORT_STRING);

        return $adj;
    }

    /**
     * Overflow-safe bounded shortest-path reconstruction.
     * Collects at most `$maxPathsToCollect` paths; if another path exists, sets `$hasMorePaths = true`
     * and halts immediately without ever computing `$maxPathsToCollect + 1`.
     *
     * @param  array<string, StructureNode>  $nodesById
     * @param  array<string, list<TraversalStep>>  $parentSteps
     * @return list<TraversalPath>
     */
    private static function reconstructBoundedShortestPaths(
        string $startId,
        string $targetId,
        array $nodesById,
        array $parentSteps,
        int $maxPathsToCollect,
        bool &$hasMorePaths,
    ): array {
        /** @var array<string, list<TraversalStep>> $forwardShortestEdges */
        $forwardShortestEdges = [];
        /** @var array<string, true> $canReachTarget */
        $canReachTarget = [$targetId => true];
        /** @var SplQueue<string> $revQueue */
        $revQueue = new SplQueue;
        $revQueue->enqueue($targetId);

        while (! $revQueue->isEmpty()) {
            $cur = $revQueue->dequeue();
            foreach ($parentSteps[$cur] ?? [] as $step) {
                $prev = $step->from->nodeId;
                $forwardShortestEdges[$prev][] = $step;
                if (! isset($canReachTarget[$prev])) {
                    $canReachTarget[$prev] = true;
                    $revQueue->enqueue($prev);
                }
            }
        }

        foreach ($forwardShortestEdges as $nodeId => $steps) {
            usort($steps, static function (TraversalStep $a, TraversalStep $b): int {
                $c = strcmp($a->to->nodeId, $b->to->nodeId);
                if ($c !== 0) {
                    return $c;
                }
                $c = strcmp($a->traversedDirection->value, $b->traversedDirection->value);
                if ($c !== 0) {
                    return $c;
                }

                return strcmp($a->edgeId, $b->edgeId);
            });
            $forwardShortestEdges[$nodeId] = $steps;
        }

        /** @var list<TraversalPath> $collected */
        $collected = [];
        /** @var non-empty-list<StructureRef> $nodeStack */
        $nodeStack = [$nodesById[$startId]->reference];
        /** @var list<TraversalStep> $stepStack */
        $stepStack = [];

        self::dfsReconstructPaths(
            currentId: $startId,
            targetId: $targetId,
            forwardShortestEdges: $forwardShortestEdges,
            nodeStack: $nodeStack,
            stepStack: $stepStack,
            collected: $collected,
            maxPathsToCollect: $maxPathsToCollect,
            hasMorePaths: $hasMorePaths,
        );

        return $collected;
    }

    /**
     * @param  array<string, list<TraversalStep>>  $forwardShortestEdges
     * @param  non-empty-list<StructureRef>  $nodeStack
     * @param  list<TraversalStep>  $stepStack
     * @param  list<TraversalPath>  $collected
     */
    private static function dfsReconstructPaths(
        string $currentId,
        string $targetId,
        array $forwardShortestEdges,
        array $nodeStack,
        array $stepStack,
        array &$collected,
        int $maxPathsToCollect,
        bool &$hasMorePaths,
    ): void {
        if ($hasMorePaths) {
            return;
        }

        if ($currentId === $targetId) {
            if (count($collected) < $maxPathsToCollect) {
                $collected[] = new TraversalPath($nodeStack, $stepStack);
            } else {
                $hasMorePaths = true;
            }

            return;
        }

        foreach ($forwardShortestEdges[$currentId] ?? [] as $step) {
            /** @var non-empty-list<StructureRef> $nextNodes */
            $nextNodes = [...$nodeStack, $step->to];
            $nextSteps = [...$stepStack, $step];
            self::dfsReconstructPaths(
                currentId: $step->to->nodeId,
                targetId: $targetId,
                forwardShortestEdges: $forwardShortestEdges,
                nodeStack: $nextNodes,
                stepStack: $nextSteps,
                collected: $collected,
                maxPathsToCollect: $maxPathsToCollect,
                hasMorePaths: $hasMorePaths,
            );

            if ($hasMorePaths) {
                return;
            }
        }
    }

    /**
     * @param  array<string, StructureNode>  $nodesById
     * @param  array<string, int>  $visitedDepths
     * @param  array<string, TypedEdge>  $subgraphEdgesById
     * @param  list<string>  $traversedEdgeIds
     */
    private static function buildSubgraph(
        SnapshotId $snapshot,
        array $nodesById,
        array $visitedDepths,
        array $subgraphEdgesById,
        array $traversedEdgeIds,
        bool $inducedEdgeSetComplete,
    ): TraversalSubgraph {
        $nodeIds = array_keys($visitedDepths);
        sort($nodeIds, SORT_STRING);
        $nodes = array_map(static fn (string $id): StructureNode => $nodesById[$id], $nodeIds);

        ksort($subgraphEdgesById, SORT_STRING);
        $edges = array_values($subgraphEdgesById);

        ksort($visitedDepths, SORT_STRING);

        return new TraversalSubgraph(
            snapshot: $snapshot,
            nodes: $nodes,
            edges: $edges,
            nodeDepths: $visitedDepths,
            traversedEdgeIds: $traversedEdgeIds,
            inducedEdgeSetComplete: $inducedEdgeSetComplete,
        );
    }

    /**
     * Filter source-level unresolved references to files touched by visited subgraph nodes.
     *
     * @param  list<UnresolvedReference>  $unresolvedReferences
     * @return list<UnresolvedReference>
     */
    private static function filterRelevantUnresolved(TraversalSubgraph $subgraph, array $unresolvedReferences): array
    {
        if ($unresolvedReferences === [] || $subgraph->nodes === []) {
            return [];
        }

        /** @var array<string, true> $visitedPaths */
        $visitedPaths = [];
        foreach ($subgraph->nodes as $node) {
            if ($node->source !== null) {
                $visitedPaths[$node->source->path] = true;
            }
        }

        if ($visitedPaths === []) {
            return [];
        }

        $relevant = array_values(array_filter(
            $unresolvedReferences,
            static fn (UnresolvedReference $u): bool => isset($visitedPaths[$u->path]),
        ));

        usort($relevant, static function (UnresolvedReference $a, UnresolvedReference $b): int {
            return strcmp($a->path, $b->path)
                ?: ($a->line <=> $b->line)
                ?: strcmp($a->reason, $b->reason)
                ?: strcmp($a->expression, $b->expression);
        });

        return $relevant;
    }

    /**
     * Evaluate overall Level B source coverage AND per-relation coverage for `$query->allowedRelationTypes`.
     *
     * Preserves the original DVB overall verdict while independently certifying each requested
     * relation type (eliminating relation-type scope blindness and unverified-claim asymmetry).
     *
     * @return array{
     *     sourceVerdict: CoverageVerdict,
     *     sourceCompleteForScope: bool,
     *     queryScopeVerdict: CoverageVerdict,
     *     queryRelationScopeCovered: bool,
     *     queryRelationCoverage: array<string, RelationScopeCoverageStatus>,
     *     queryKnownIncomplete: bool,
     *     auxiliaryUnresolvedDetailsOmitted: bool,
     * }
     */
    private static function evaluateSourceAndRelationCoverage(
        TraversalInput $input,
        TraversalQuery $query,
        bool $inputGraphIntegrityPassed,
        bool $hasInputContradiction,
    ): array {
        // 1. Overall source analysis verdict (never overwritten when DVB verificationReport exists).
        $auxiliaryUnresolvedDetailsOmitted = false;
        if ($input->verificationReport !== null) {
            $sourceVerdict = $input->verificationReport->coverageVerdict;
            $sourceComplete = $input->verificationReport->declaredScopeCoveragePassed
                && $sourceVerdict === CoverageVerdict::DeclaredScopeCovered
                && ! $input->sourceAnalysisTruncated
                && $input->unresolvedReferences === []
                && ! $hasInputContradiction;

            if ($sourceVerdict === CoverageVerdict::Partial && $input->coverageReport === null && $input->unresolvedReferences === []) {
                $auxiliaryUnresolvedDetailsOmitted = true;
            }
        } elseif ($input->coverageReport !== null) {
            $cov = $input->coverageReport;
            if ($cov->claimedStatus === CoverageClaim::Failed) {
                $sourceVerdict = CoverageVerdict::Failed;
            } elseif (
                $cov->claimedStatus === CoverageClaim::Partial
                || $cov->unresolvedReferenceCount > 0
                || $cov->truncated
                || $input->sourceAnalysisTruncated
                || $input->unresolvedReferences !== []
            ) {
                $sourceVerdict = CoverageVerdict::Partial;
            } else {
                // Both CoverageClaim::Unestablished and unverified CoverageClaim::CompleteForDeclaredScope
                // remain strictly Unestablished without a DVB GraphVerificationReport!
                $sourceVerdict = CoverageVerdict::Unestablished;
            }
            $sourceComplete = false;
        } elseif ($input->sourceAnalysisTruncated || $input->unresolvedReferences !== []) {
            $sourceVerdict = CoverageVerdict::Partial;
            $sourceComplete = false;
        } else {
            $sourceVerdict = CoverageVerdict::Unestablished;
            $sourceComplete = false;
        }

        // 2. Per-relation coverage classification for each requested RelationType.
        /** @var array<string, true>|null $declaredRelations */
        $declaredRelations = null;
        if ($input->manifest !== null) {
            $declaredRelations = [];
            foreach ($input->manifest->declaredRelationTypes as $rel) {
                $declaredRelations[$rel->name] = true;
            }
        }

        /** @var array<string, RelationCoverageRecord> $relationRecordsByName */
        $relationRecordsByName = [];
        if ($input->coverageReport !== null) {
            foreach ($input->coverageReport->relationRecords as $rec) {
                $relationRecordsByName[$rec->relationType->name] = $rec;
            }
        }

        /** @var array<string, RelationScopeCoverageStatus> $queryRelationCoverage */
        $queryRelationCoverage = [];
        $hasKnownIncompleteRelation = false;
        $hasFailedRelation = false;
        $hasInsufficientRelation = false;

        foreach ($query->allowedRelationTypes as $rel) {
            $relName = $rel->name;

            if ($hasInputContradiction) {
                $status = RelationScopeCoverageStatus::Contradictory;
                $hasKnownIncompleteRelation = true;
            } elseif ($declaredRelations !== null && ! isset($declaredRelations[$relName])) {
                $status = RelationScopeCoverageStatus::OutOfDeclaredScope;
                $hasKnownIncompleteRelation = true;
            } elseif (isset($relationRecordsByName[$relName])) {
                $rec = $relationRecordsByName[$relName];
                if ($rec->status === RelationCoverageStatus::Failed) {
                    $status = RelationScopeCoverageStatus::Unanalyzed;
                    $hasKnownIncompleteRelation = true;
                    $hasFailedRelation = true;
                } elseif ($rec->status === RelationCoverageStatus::Unanalyzed) {
                    $status = RelationScopeCoverageStatus::Unanalyzed;
                    $hasKnownIncompleteRelation = true;
                } elseif ($rec->status === RelationCoverageStatus::Partial || $rec->unresolvedReferenceCount > 0 || $rec->truncated) {
                    $status = RelationScopeCoverageStatus::PartiallyAnalyzed;
                    $hasKnownIncompleteRelation = true;
                } elseif ($sourceComplete && $declaredRelations !== null) {
                    $status = RelationScopeCoverageStatus::CoveredForDeclaredScope;
                } elseif ($sourceVerdict === CoverageVerdict::Partial || $input->sourceAnalysisTruncated || $input->unresolvedReferences !== []) {
                    $status = RelationScopeCoverageStatus::PartiallyAnalyzed;
                    $hasKnownIncompleteRelation = true;
                } else {
                    // Unverified producer claim (no DVB verificationReport or no manifest confirming scope).
                    $status = RelationScopeCoverageStatus::InsufficientEvidence;
                    $hasInsufficientRelation = true;
                }
            } elseif ($sourceVerdict === CoverageVerdict::Failed) {
                $status = RelationScopeCoverageStatus::Unanalyzed;
                $hasKnownIncompleteRelation = true;
                $hasFailedRelation = true;
            } elseif ($sourceVerdict === CoverageVerdict::Partial || $input->sourceAnalysisTruncated || $input->unresolvedReferences !== []) {
                $status = RelationScopeCoverageStatus::PartiallyAnalyzed;
                $hasKnownIncompleteRelation = true;
            } else {
                $status = RelationScopeCoverageStatus::InsufficientEvidence;
                $hasInsufficientRelation = true;
            }

            $queryRelationCoverage[$relName] = $status;
        }
        ksort($queryRelationCoverage, SORT_STRING);

        if ($hasInputContradiction || $sourceVerdict === CoverageVerdict::Failed || $hasFailedRelation) {
            $queryScopeVerdict = $sourceVerdict === CoverageVerdict::Failed || $hasFailedRelation
                ? CoverageVerdict::Failed
                : CoverageVerdict::Unestablished;
            $queryRelationScopeCovered = false;
        } elseif ($hasKnownIncompleteRelation || $sourceVerdict === CoverageVerdict::Partial) {
            $queryScopeVerdict = CoverageVerdict::Partial;
            $queryRelationScopeCovered = false;
        } elseif ($hasInsufficientRelation || ! $sourceComplete) {
            $queryScopeVerdict = CoverageVerdict::Unestablished;
            $queryRelationScopeCovered = false;
        } else {
            $queryScopeVerdict = CoverageVerdict::DeclaredScopeCovered;
            $queryRelationScopeCovered = $inputGraphIntegrityPassed;
        }

        // Symmetric rule:
        // - Known incomplete (Partial/Failed/OutOfDeclaredScope/Unanalyzed/PartiallyAnalyzed/truncated/unresolved) => UndeterminedDueToPartialSource
        // - Verified DeclaredScopeCovered OR Unestablished/InsufficientEvidence (omitted, Unestablished, or unverified Complete) => NotFoundInObservedGraph (with Level B Unestablished & Level D false!)
        $queryKnownIncomplete = $hasKnownIncompleteRelation
            || $sourceVerdict === CoverageVerdict::Partial
            || $sourceVerdict === CoverageVerdict::Failed;

        return [
            'sourceVerdict' => $sourceVerdict,
            'sourceCompleteForScope' => $sourceComplete,
            'queryScopeVerdict' => $queryScopeVerdict,
            'queryRelationScopeCovered' => $queryRelationScopeCovered,
            'queryRelationCoverage' => $queryRelationCoverage,
            'queryKnownIncomplete' => $queryKnownIncomplete,
            'auxiliaryUnresolvedDetailsOmitted' => $auxiliaryUnresolvedDetailsOmitted,
        ];
    }

    /**
     * @param  array{
     *     sourceVerdict: CoverageVerdict,
     *     sourceCompleteForScope: bool,
     *     queryScopeVerdict: CoverageVerdict,
     *     queryRelationScopeCovered: bool,
     *     queryRelationCoverage: array<string, RelationScopeCoverageStatus>,
     *     queryKnownIncomplete: bool,
     *     auxiliaryUnresolvedDetailsOmitted: bool,
     * }  $coverageEval
     * @return list<string>
     */
    private static function buildAssuranceNotes(
        TraversalQuery $query,
        bool $explorationTruncated,
        bool $inducedEdgeSetComplete,
        array $coverageEval,
        bool $sourceAnalysisTruncated,
        int $totalUnresolvedCount,
    ): array {
        $notes = [
            'Level D (real-code relation completeness) is NEVER proven by static graph exploration.',
        ];

        if ($query->includesBackwardCalls()) {
            $notes[] = 'Backward CALLS traversal reflects statically observed caller sites only and does NOT prove strict runtime causality or exhaustive change impact.';
        }

        if (! $coverageEval['sourceCompleteForScope']) {
            $notes[] = "Overall source analysis coverage is '{$coverageEval['sourceVerdict']->value}'; absence of an edge or path in the observed graph does NOT prove absence in real code.";
        }

        if (! $coverageEval['queryRelationScopeCovered']) {
            $uncovered = [];
            foreach ($coverageEval['queryRelationCoverage'] as $relName => $status) {
                if ($status !== RelationScopeCoverageStatus::CoveredForDeclaredScope) {
                    $uncovered[] = "{$relName}={$status->value}";
                }
            }
            $summary = $uncovered !== [] ? implode(', ', $uncovered) : $coverageEval['queryScopeVerdict']->value;
            $notes[] = "Requested query relation scope is not verified covered ({$summary}); unobserved paths for those relations cannot be ruled out.";
        }

        if ($coverageEval['auxiliaryUnresolvedDetailsOmitted']) {
            $notes[] = 'GraphVerificationReport indicates partial source coverage, but CoverageReport and unresolvedReferences were omitted; unresolved reference details are unavailable.';
        }

        if ($sourceAnalysisTruncated) {
            $notes[] = 'Source extraction was truncated before completion; observed graph may omit files, nodes, or edges.';
        }

        if ($totalUnresolvedCount > 0) {
            $notes[] = "Source snapshot contains {$totalUnresolvedCount} unresolved reference(s) that could introduce unobserved call paths at runtime.";
        }

        if ($explorationTruncated) {
            $notes[] = 'Exploration reached configured depth/node/edge limits before completing determination within the observed graph.';
        }

        if (! $inducedEdgeSetComplete) {
            $notes[] = 'Returned subgraph induced edge set is incomplete because maxProcessedEdges was reached before collecting all allowed-relation edges among visited nodes.';
        }

        return $notes;
    }

    /**
     * Assert core post-condition invariants before constructing the sealed TraversalResult.
     *
     * @param  list<StructureRef>  $reachableNodes
     * @param  list<TraversalPath>  $paths
     * @param  list<UnresolvedReference>  $relevantUnresolvedReferences
     * @param  list<GraphDiagnostic>  $diagnostics
     */
    private static function finalizeAndAssert(
        GraphResult $graph,
        TraversalQuery $query,
        TraversalOutcome $outcome,
        TraversalSubjectBinding $binding,
        TraversalAssurance $assurance,
        TraversalLimitsReport $limitsReport,
        TraversalSubgraph $subgraph,
        array $reachableNodes,
        array $paths,
        ?int $observedShortestDistance,
        array $relevantUnresolvedReferences,
        int $totalUnresolvedReferenceCount,
        array $diagnostics,
    ): self {
        if (! $binding->snapshot->equals($graph->snapshot) || ! $subgraph->snapshot->equals($graph->snapshot)) {
            throw new LogicException('TraversalResult snapshot mismatch between graph, binding, and subgraph.');
        }

        if ($outcome === TraversalOutcome::InvalidInput) {
            if ($assurance->traversalCompletedWithinDeclaredContract) {
                throw new LogicException('InvalidInput result cannot mark traversalCompletedWithinDeclaredContract as true.');
            }
            if ($diagnostics === []) {
                throw new LogicException('InvalidInput result must include at least one diagnostic.');
            }
            if ($paths !== [] || $reachableNodes !== [] || $subgraph->nodes !== [] || $subgraph->edges !== []) {
                throw new LogicException('InvalidInput result must not return explored nodes, edges, or paths.');
            }
        }

        if ($outcome !== TraversalOutcome::InvalidInput && ! $assurance->inputGraphIntegrityPassed) {
            throw new LogicException('Non-InvalidInput result requires inputGraphIntegrityPassed=true.');
        }

        if ($query->mode !== TraversalMode::ShortestPath && ($paths !== [] || $observedShortestDistance !== null)) {
            throw new LogicException('Only ShortestPath queries may populate paths or observedShortestDistance.');
        }

        if ($query->mode === TraversalMode::ShortestPath && $paths !== []) {
            /** @var StructureRef $targetRef */
            $targetRef = $query->target;
            $allowedNames = [];
            foreach ($query->allowedRelationTypes as $rel) {
                $allowedNames[$rel->name] = true;
            }
            $edgeById = [];
            foreach ($graph->edges as $e) {
                $edgeById[$e->id] = $e;
            }

            foreach ($paths as $path) {
                if ($path->start->nodeId !== $query->start->nodeId || $path->end->nodeId !== $targetRef->nodeId) {
                    throw new LogicException('TraversalPath endpoints do not match query start and target.');
                }
                if ($observedShortestDistance !== null && $path->hopCount !== $observedShortestDistance) {
                    throw new LogicException('TraversalPath hopCount does not match observedShortestDistance.');
                }
                foreach ($path->steps as $step) {
                    if (! isset($allowedNames[$step->relationType->name])) {
                        throw new LogicException('TraversalStep relationType is not allowed by query.');
                    }
                    if ($query->direction === TraversalDirection::Forward && $step->traversedDirection !== TraversalDirection::Forward) {
                        throw new LogicException('Backward step found in Forward query.');
                    }
                    if ($query->direction === TraversalDirection::Backward && $step->traversedDirection !== TraversalDirection::Backward) {
                        throw new LogicException('Forward step found in Backward query.');
                    }
                    if (! isset($edgeById[$step->edgeId])) {
                        throw new LogicException("TraversalStep references unknown edge '{$step->edgeId}'.");
                    }
                }
            }
        }

        if ($outcome === TraversalOutcome::TruncatedByLimits && $assurance->traversalCompletedWithinDeclaredContract) {
            throw new LogicException('TruncatedByLimits result cannot claim traversalCompletedWithinDeclaredContract=true.');
        }

        if ($limitsReport->explorationTruncated && $assurance->traversalCompletedWithinDeclaredContract) {
            throw new LogicException('explorationTruncated=true contradicts traversalCompletedWithinDeclaredContract=true.');
        }

        return new self(
            query: $query,
            outcome: $outcome,
            binding: $binding,
            assurance: $assurance,
            limitsReport: $limitsReport,
            subgraph: $subgraph,
            reachableNodes: $reachableNodes,
            paths: $paths,
            observedShortestDistance: $observedShortestDistance,
            relevantUnresolvedReferences: $relevantUnresolvedReferences,
            totalUnresolvedReferenceCount: $totalUnresolvedReferenceCount,
            diagnostics: $diagnostics,
        );
    }
}
