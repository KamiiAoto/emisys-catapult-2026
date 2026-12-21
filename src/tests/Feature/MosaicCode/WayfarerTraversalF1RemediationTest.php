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
use App\MosaicCode\Graph\Traversal\RelationScopeCoverageStatus;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalInput;
use App\MosaicCode\Graph\Traversal\TraversalLimits;
use App\MosaicCode\Graph\Traversal\TraversalOutcome;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use App\MosaicCode\Graph\Traversal\TraversalResult;
use App\MosaicCode\Graph\Traversal\TraversalSubgraph;
use App\MosaicCode\Graph\TypedEdge;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * G1-P03-F1 remediation test suite covering CE-P03-R1-01 through CE-P03-R1-06
 * and OBS-R1-02 / OBS-R1-03.
 */
final class WayfarerTraversalF1RemediationTest extends TestCase
{
    private function snap(string $tag = 'f1'): SnapshotId
    {
        return new SnapshotId('f1-remediation', "imp-{$tag}", "run-{$tag}", "rev-{$tag}", 'root');
    }

    private function node(SnapshotId $s, string $id, StructureType $t = StructureType::Method, ?string $path = 'src/A.php', ?string $hash = null): StructureNode
    {
        $h = $hash ?? str_repeat('a', 64);
        $range = $path !== null ? new SourceRange($s, $path, 1, 20, $h) : null;

        return new StructureNode(new StructureRef($s, $id), $t, $range);
    }

    private function edge(
        SnapshotId $s,
        string $id,
        string $from,
        string $to,
        RelationType $rel = RelationType::Calls,
        ?string $path = 'src/A.php',
        ?int $line = 5,
        ?string $hash = null,
    ): TypedEdge {
        $h = $hash ?? str_repeat('a', 64);
        $site = ($path !== null && $line !== null) ? new SourceRange($s, $path, $line, $line, $h) : null;

        return new TypedEdge($id, new StructureRef($s, $from), new StructureRef($s, $to), $rel, $site);
    }

    // CE-P03-R1-01: TraversalResult::build() removed; sole public factory executes full validation.
    public function test_ce_01_traversal_result_is_sealed_without_public_build_bypass(): void
    {
        $ref = new ReflectionClass(TraversalResult::class);
        self::assertTrue($ref->getConstructor()?->isPrivate());
        self::assertFalse($ref->hasMethod('build'));
        self::assertTrue($ref->hasMethod('execute'));

        $s = $this->snap('ce01');
        $badGraph = new GraphResult(
            $s,
            [$this->node($s, 'A')],
            [$this->edge($s, 'e_bad', 'A', 'GHOST')],
            AnalysisCoverage::Unestablished,
        );
        $query = TraversalQuery::shortestPath(
            new StructureRef($s, 'A'),
            new StructureRef($s, 'GHOST'),
            TraversalDirection::Forward,
            [RelationType::Calls],
        );

        $res = TraversalResult::execute(new TraversalInput($badGraph), $query);
        self::assertSame(TraversalOutcome::InvalidInput, $res->outcome);
        self::assertFalse($res->assurance->inputGraphIntegrityPassed);
        self::assertFalse($res->assurance->traversalCompletedWithinDeclaredContract);
        self::assertFalse($res->binding->graphSubjectValid);
        self::assertFalse($res->binding->matchesGraph($badGraph));
        self::assertSame([], $res->paths);
        self::assertSame([], $res->reachableNodes);
        self::assertSame([], $res->subgraph->nodes);
    }

    // CE-P03-R1-02: PHP_INT_MAX and near-boundary maxResults never overflow or throw TypeError.
    public function test_ce_02_integer_boundaries_including_php_int_max_never_overflow(): void
    {
        $s = $this->snap('ce02');
        $graph = new GraphResult(
            $s,
            [$this->node($s, 'A'), $this->node($s, 'B'), $this->node($s, 'C'), $this->node($s, 'D')],
            [
                $this->edge($s, 'e1', 'A', 'B'),
                $this->edge($s, 'e2', 'A', 'C'),
                $this->edge($s, 'e3', 'B', 'D'),
                $this->edge($s, 'e4', 'C', 'D'),
            ],
            AnalysisCoverage::Unestablished,
        );
        $explorer = new GraphExplorer;

        foreach ([0, 1, 2, PHP_INT_MAX - 1, PHP_INT_MAX] as $cap) {
            $res = $explorer->explore(
                new TraversalInput($graph),
                TraversalQuery::shortestPath(
                    new StructureRef($s, 'A'),
                    new StructureRef($s, 'D'),
                    TraversalDirection::Forward,
                    [RelationType::Calls],
                    new TraversalLimits(
                        maxDepth: PHP_INT_MAX,
                        maxVisitedNodes: PHP_INT_MAX,
                        maxProcessedEdges: PHP_INT_MAX,
                        maxResults: $cap,
                    ),
                ),
            );

            self::assertSame(TraversalOutcome::Found, $res->outcome);
            self::assertSame(2, $res->observedShortestDistance);
            self::assertSame(min(2, $cap), $res->limitsReport->returnedResultCount);
            if ($cap >= 2) {
                self::assertTrue($res->limitsReport->totalCountExact);
                self::assertSame(2, $res->limitsReport->totalMatchedResultCount);
                self::assertSame(2, $res->limitsReport->matchedResultCountLowerBound);
                self::assertFalse($res->limitsReport->resultsTruncated);
            } else {
                self::assertFalse($res->limitsReport->totalCountExact);
                self::assertNull($res->limitsReport->totalMatchedResultCount);
                self::assertSame($cap + 1, $res->limitsReport->matchedResultCountLowerBound);
                self::assertTrue($res->limitsReport->resultsTruncated);
            }
        }
    }

    // CE-P03-R1-03: Full evidence binding, contradiction rejection, and standalone CoverageReport/Manifest checks.
    public function test_ce_03_evidence_binding_distinguishes_all_evidence_and_rejects_contradictions(): void
    {
        $s = $this->snap('ce03');
        $hashA = str_repeat('a', 64);
        $hashB = str_repeat('b', 64);
        $graph = new GraphResult(
            $s,
            [
                $this->node($s, 'A', StructureType::Method, 'src/A.php', $hashA),
                $this->node($s, 'B', StructureType::Method, 'src/A.php', $hashA),
            ],
            [],
            AnalysisCoverage::Unestablished,
        );
        $manifest = new AnalysisTargetManifest(
            snapshot: $s,
            files: [new ManifestFileEntry($s, 'src/A.php', $hashA, 30)],
            declaredStructureTypes: [StructureType::Method],
            declaredRelationTypes: [RelationType::Calls],
        );
        $coverage = new CoverageReport(
            snapshot: $s,
            claimedStatus: CoverageClaim::CompleteForDeclaredScope,
            fileRecords: [new FileCoverageRecord($s, 'src/A.php', $hashA, FileAnalysisStatus::Parsed)],
            relationRecords: [new RelationCoverageRecord($s, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope)],
            unresolvedReferenceCount: 0,
            truncated: false,
        );
        $verified = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $verified->coverageVerdict);

        $query = TraversalQuery::shortestPath(
            new StructureRef($s, 'A'),
            new StructureRef($s, 'B'),
            TraversalDirection::Forward,
            [RelationType::Calls],
        );
        $explorer = new GraphExplorer;

        // 1. Clean verified run vs omitted evidence vs partial evidence produce STRICTLY DISTINCT bindings!
        $inVerified = new TraversalInput($graph, $verified, $coverage, $manifest);
        $inRaw = new TraversalInput($graph);
        $inUnresolved = new TraversalInput($graph, unresolvedReferences: [new UnresolvedReference('src/A.php', 10, 'dynamic_call', '$fn()')]);
        $inTruncated = new TraversalInput($graph, sourceAnalysisTruncated: true);

        $rVerified = $explorer->explore($inVerified, $query);
        $rRaw = $explorer->explore($inRaw, $query);
        $rUnresolved = $explorer->explore($inUnresolved, $query);
        $rTruncated = $explorer->explore($inTruncated, $query);

        self::assertFalse($rVerified->binding->equals($rRaw->binding));
        self::assertFalse($rRaw->binding->equals($rUnresolved->binding));
        self::assertFalse($rRaw->binding->equals($rTruncated->binding));
        self::assertFalse($rUnresolved->binding->equals($rTruncated->binding));
        self::assertTrue($rVerified->binding->matchesInput($inVerified));
        self::assertFalse($rVerified->binding->matchesInput($inRaw));
        self::assertFalse($rRaw->binding->matchesInput($inUnresolved));

        // Unresolved reference order invariance in evidenceDigest
        $u1 = new UnresolvedReference('src/A.php', 10, 'dynamic_call', '$a()');
        $u2 = new UnresolvedReference('src/A.php', 20, 'dynamic_call', '$b()');
        $rOrder1 = $explorer->explore(new TraversalInput($graph, unresolvedReferences: [$u1, $u2]), $query);
        $rOrder2 = $explorer->explore(new TraversalInput($graph, unresolvedReferences: [$u2, $u1]), $query);
        self::assertTrue($rOrder1->binding->equals($rOrder2->binding));

        // 2. Contradictory verified DeclaredScopeCovered report + unresolvedReferences / truncated -> InvalidInput!
        $rContra = $explorer->explore(
            new TraversalInput(
                graph: $graph,
                verificationReport: $verified,
                coverageReport: $coverage,
                manifest: $manifest,
                unresolvedReferences: [$u1],
                sourceAnalysisTruncated: true,
            ),
            $query,
        );
        self::assertSame(TraversalOutcome::InvalidInput, $rContra->outcome);
        self::assertFalse($rContra->assurance->traversalCompletedWithinDeclaredContract);
        self::assertFalse($rContra->assurance->queryRelationScopeCovered);
        $codes = array_map(static fn ($d): string => $d->code, $rContra->diagnostics);
        self::assertContains('contradictory_verified_evidence', $codes);
        self::assertContains('contradictory_unresolved_count', $codes);

        // 3. Standalone CoverageReport with mismatched file hash -> InvalidInput!
        $staleCoverage = new CoverageReport(
            snapshot: $s,
            claimedStatus: CoverageClaim::CompleteForDeclaredScope,
            fileRecords: [new FileCoverageRecord($s, 'src/A.php', $hashB, FileAnalysisStatus::Parsed)],
            relationRecords: [new RelationCoverageRecord($s, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope)],
        );
        $rStaleCov = $explorer->explore(new TraversalInput($graph, null, $staleCoverage), $query);
        self::assertSame(TraversalOutcome::InvalidInput, $rStaleCov->outcome);
        self::assertContains('content_hash_mismatch', array_map(static fn ($d): string => $d->code, $rStaleCov->diagnostics));

        // 4. Standalone AnalysisTargetManifest with undeclared type & out-of-range line count -> InvalidInput!
        $badManifest = new AnalysisTargetManifest(
            snapshot: $s,
            files: [new ManifestFileEntry($s, 'src/A.php', $hashB, 5)],
            declaredStructureTypes: [StructureType::File],
            declaredRelationTypes: [RelationType::Contains],
        );
        $rBadManifest = $explorer->explore(new TraversalInput($graph, null, null, $badManifest), $query);
        self::assertSame(TraversalOutcome::InvalidInput, $rBadManifest->outcome);
        self::assertNotEmpty($rBadManifest->diagnostics);

        // 5. Duplicate-ID invalid graph sets graphSubjectValid=false and matchesGraph=false (OBS-R1-03).
        $dupGraph = new GraphResult(
            $s,
            [$this->node($s, 'A'), $this->node($s, 'A')],
            [],
            AnalysisCoverage::Unestablished,
        );
        $rDup = $explorer->explore(new TraversalInput($dupGraph), $query);
        self::assertSame(TraversalOutcome::InvalidInput, $rDup->outcome);
        self::assertFalse($rDup->binding->graphSubjectValid);
        self::assertFalse($rDup->binding->matchesGraph($dupGraph));
    }

    // CE-P03-R1-04 & OBS-R1-02: Per-relation coverage separation & unverified claim symmetry.
    public function test_ce_04_and_obs_02_per_relation_coverage_and_unverified_claim_symmetry(): void
    {
        $s = $this->snap('ce04');
        $hash = str_repeat('a', 64);
        $graph = new GraphResult(
            $s,
            [
                $this->node($s, 'class:C', StructureType::ClassDefinition, 'src/A.php', $hash),
                $this->node($s, 'method:C::m1', StructureType::Method, 'src/A.php', $hash),
                $this->node($s, 'method:C::m2', StructureType::Method, 'src/A.php', $hash),
            ],
            [
                $this->edge($s, 'c1', 'class:C', 'method:C::m1', RelationType::Contains, null, null),
                $this->edge($s, 'c2', 'class:C', 'method:C::m2', RelationType::Contains, null, null),
            ],
            AnalysisCoverage::Unestablished,
        );

        // Manifest + CoverageReport cover ONLY Contains (DeclaredScopeCovered for [Contains]); Calls is OutOfDeclaredScope!
        $manifest = new AnalysisTargetManifest(
            snapshot: $s,
            files: [new ManifestFileEntry($s, 'src/A.php', $hash, 30)],
            declaredStructureTypes: [StructureType::ClassDefinition, StructureType::Method],
            declaredRelationTypes: [RelationType::Contains],
        );
        $coverage = new CoverageReport(
            snapshot: $s,
            claimedStatus: CoverageClaim::CompleteForDeclaredScope,
            fileRecords: [new FileCoverageRecord($s, 'src/A.php', $hash, FileAnalysisStatus::Parsed)],
            relationRecords: [new RelationCoverageRecord($s, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope)],
        );
        $verified = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $verified->coverageVerdict);

        $explorer = new GraphExplorer;
        $verifiedInput = new TraversalInput($graph, $verified, $coverage, $manifest);

        // 1. Querying CALLS (OutOfDeclaredScope): overall DVB verdict preserved, query scope NOT covered, outcome Undetermined!
        $callsRes = $explorer->explore(
            $verifiedInput,
            TraversalQuery::shortestPath(
                new StructureRef($s, 'method:C::m1'),
                new StructureRef($s, 'method:C::m2'),
                TraversalDirection::Forward,
                [RelationType::Calls],
            ),
        );
        self::assertSame(TraversalOutcome::UndeterminedDueToPartialSource, $callsRes->outcome);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $callsRes->assurance->sourceAnalysisVerdict);
        self::assertSame(CoverageVerdict::Partial, $callsRes->assurance->queryScopeCoverageVerdict);
        self::assertFalse($callsRes->assurance->queryRelationScopeCovered);
        self::assertSame(
            ['Calls' => RelationScopeCoverageStatus::OutOfDeclaredScope],
            $callsRes->assurance->queryRelationCoverage,
        );
        self::assertFalse($callsRes->assurance->realCodeRelationCompletenessProven);

        // 2. Querying CONTAINS (declared & verified covered): queryRelationScopeCovered = true, NotFoundInObservedGraph!
        $containsRes = $explorer->explore(
            $verifiedInput,
            TraversalQuery::shortestPath(
                new StructureRef($s, 'method:C::m1'),
                new StructureRef($s, 'method:C::m2'),
                TraversalDirection::Forward,
                [RelationType::Contains],
            ),
        );
        self::assertSame(TraversalOutcome::NotFoundInObservedGraph, $containsRes->outcome);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $containsRes->assurance->queryScopeCoverageVerdict);
        self::assertTrue($containsRes->assurance->queryRelationScopeCovered);
        self::assertSame(
            ['Contains' => RelationScopeCoverageStatus::CoveredForDeclaredScope],
            $containsRes->assurance->queryRelationCoverage,
        );
        self::assertFalse($containsRes->assurance->realCodeRelationCompletenessProven);

        // 3. OBS-R1-02 symmetry: omitted CoverageReport, Unestablished CoverageReport, and unverified CompleteForDeclaredScope
        //    ALL yield identical outcome (NotFoundInObservedGraph) and identical Unestablished/InsufficientEvidence assurance!
        $qCalls = TraversalQuery::shortestPath(
            new StructureRef($s, 'method:C::m1'),
            new StructureRef($s, 'method:C::m2'),
            TraversalDirection::Forward,
            [RelationType::Calls],
        );
        $rOmitted = $explorer->explore(new TraversalInput($graph), $qCalls);
        $rUnest = $explorer->explore(new TraversalInput($graph, null, new CoverageReport($s, CoverageClaim::Unestablished, [], [])), $qCalls);
        $rUnverifiedComplete = $explorer->explore(new TraversalInput($graph, null, new CoverageReport($s, CoverageClaim::CompleteForDeclaredScope, [], [])), $qCalls);

        foreach ([$rOmitted, $rUnest, $rUnverifiedComplete] as $r) {
            self::assertSame(TraversalOutcome::NotFoundInObservedGraph, $r->outcome);
            self::assertSame(CoverageVerdict::Unestablished, $r->assurance->sourceAnalysisVerdict);
            self::assertFalse($r->assurance->sourceAnalysisCompleteForDeclaredScope);
            self::assertSame(CoverageVerdict::Unestablished, $r->assurance->queryScopeCoverageVerdict);
            self::assertFalse($r->assurance->queryRelationScopeCovered);
            self::assertSame(['Calls' => RelationScopeCoverageStatus::InsufficientEvidence], $r->assurance->queryRelationCoverage);
        }
    }

    // CE-P03-R1-05: DepthBoundedSubgraph radius vs limit truncation, and induced vs traversed edge separation.
    public function test_ce_05_depth_bounded_subgraph_contract_and_induced_edge_closure(): void
    {
        $s = $this->snap('ce05');
        $explorer = new GraphExplorer;

        // 1. DepthBoundedSubgraph(maxDepth: 0 and 1) on A -> B -> C is Found + completed=true (not truncatedByDepth!)
        $line = new GraphResult(
            $s,
            [$this->node($s, 'A'), $this->node($s, 'B'), $this->node($s, 'C')],
            [$this->edge($s, 'e1', 'A', 'B'), $this->edge($s, 'e2', 'B', 'C')],
            AnalysisCoverage::Unestablished,
        );

        $dbs0 = $explorer->explore(
            new TraversalInput($line),
            TraversalQuery::depthBoundedSubgraph(new StructureRef($s, 'A'), TraversalDirection::Forward, [RelationType::Calls], new TraversalLimits(maxDepth: 0)),
        );
        self::assertSame(TraversalOutcome::Found, $dbs0->outcome);
        self::assertFalse($dbs0->limitsReport->truncatedByDepth);
        self::assertTrue($dbs0->assurance->traversalCompletedWithinDeclaredContract);
        self::assertSame(['A'], $dbs0->reachableNodeIds());

        $dbs1 = $explorer->explore(
            new TraversalInput($line),
            TraversalQuery::depthBoundedSubgraph(new StructureRef($s, 'A'), TraversalDirection::Forward, [RelationType::Calls], new TraversalLimits(maxDepth: 1)),
        );
        self::assertSame(TraversalOutcome::Found, $dbs1->outcome);
        self::assertFalse($dbs1->limitsReport->truncatedByDepth);
        self::assertTrue($dbs1->assurance->traversalCompletedWithinDeclaredContract);
        self::assertSame(['A', 'B'], $dbs1->reachableNodeIds());
        self::assertSame(['e1'], $dbs1->subgraph->edgeIds());
        self::assertSame(['e1'], $dbs1->subgraph->traversedEdgeIds);

        // Hitting maxVisitedNodes inside DepthBoundedSubgraph radius IS TruncatedByLimits!
        $dbsNodeCut = $explorer->explore(
            new TraversalInput($line),
            TraversalQuery::depthBoundedSubgraph(new StructureRef($s, 'A'), TraversalDirection::Forward, [RelationType::Calls], new TraversalLimits(maxDepth: 2, maxVisitedNodes: 2)),
        );
        self::assertSame(TraversalOutcome::TruncatedByLimits, $dbsNodeCut->outcome);
        self::assertTrue($dbsNodeCut->limitsReport->truncatedByVisitedNodes);
        self::assertFalse($dbsNodeCut->assurance->traversalCompletedWithinDeclaredContract);

        // 2. Triangle A->B, A->C, B->C at maxDepth=1:
        //    induced edge B->C is preserved in subgraph->edges while traversedEdgeIds records ONLY [e_ab, e_ac]!
        $tri = new GraphResult(
            $s,
            [$this->node($s, 'A'), $this->node($s, 'B'), $this->node($s, 'C')],
            [
                $this->edge($s, 'e_ab', 'A', 'B'),
                $this->edge($s, 'e_ac', 'A', 'C'),
                $this->edge($s, 'e_bc', 'B', 'C'),
            ],
            AnalysisCoverage::Unestablished,
        );
        $triFull = $explorer->explore(
            new TraversalInput($tri),
            TraversalQuery::forwardReachability(new StructureRef($s, 'A'), [RelationType::Calls], new TraversalLimits(maxDepth: 1)),
        );
        self::assertSame(TraversalOutcome::Found, $triFull->outcome);
        self::assertTrue($triFull->assurance->traversalCompletedWithinDeclaredContract);
        self::assertTrue($triFull->subgraph->inducedEdgeSetComplete);
        self::assertSame(TraversalSubgraph::SEMANTICS_INDUCED_COMPLETE, $triFull->subgraph->edgeSetSemantics);
        self::assertSame(['e_ab', 'e_ac', 'e_bc'], $triFull->subgraph->edgeIds());
        self::assertSame(['e_ab', 'e_ac'], $triFull->subgraph->traversedEdgeIds);

        // When maxProcessedEdges=2 blocks induced closure of e_bc, incompleteness is explicitly flagged!
        $triEdgeCapped = $explorer->explore(
            new TraversalInput($tri),
            TraversalQuery::forwardReachability(new StructureRef($s, 'A'), [RelationType::Calls], new TraversalLimits(maxDepth: 1, maxProcessedEdges: 2)),
        );
        self::assertSame(TraversalOutcome::TruncatedByLimits, $triEdgeCapped->outcome);
        self::assertTrue($triEdgeCapped->limitsReport->truncatedByProcessedEdges);
        self::assertFalse($triEdgeCapped->subgraph->inducedEdgeSetComplete);
        self::assertSame(TraversalSubgraph::SEMANTICS_INDUCED_PARTIAL_BY_EDGE_LIMIT, $triEdgeCapped->subgraph->edgeSetSemantics);
        self::assertSame(['e_ab', 'e_ac'], $triEdgeCapped->subgraph->edgeIds());
        self::assertFalse($triEdgeCapped->assurance->traversalCompletedWithinDeclaredContract);
    }

    // CE-P03-R1-06: Exact total vs lower bound vs unknown totalMatchedResultCount on 16-path diamond chain,
    // plus separation of path discovery vs exploration completion.
    public function test_ce_06_result_count_exactness_lower_bound_and_path_vs_completion_separation(): void
    {
        $s = $this->snap('ce06');
        $nodes = [$this->node($s, 'L0')];
        $edges = [];
        for ($i = 1; $i <= 4; $i++) {
            $prev = 'L'.($i - 1);
            $a = "A{$i}";
            $b = "B{$i}";
            $next = "L{$i}";
            $nodes[] = $this->node($s, $a);
            $nodes[] = $this->node($s, $b);
            $nodes[] = $this->node($s, $next);
            $edges[] = $this->edge($s, "e_{$prev}_{$a}", $prev, $a);
            $edges[] = $this->edge($s, "e_{$prev}_{$b}", $prev, $b);
            $edges[] = $this->edge($s, "e_{$a}_{$next}", $a, $next);
            $edges[] = $this->edge($s, "e_{$b}_{$next}", $b, $next);
        }
        $graph = new GraphResult($s, $nodes, $edges, AnalysisCoverage::Unestablished);
        $explorer = new GraphExplorer;

        // Capped at 2 -> totalMatchedResultCount is null (unknown), lowerBound is 3, totalCountExact is false!
        $capped = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                new StructureRef($s, 'L0'),
                new StructureRef($s, 'L4'),
                TraversalDirection::Forward,
                [RelationType::Calls],
                new TraversalLimits(maxResults: 2),
            ),
        );
        self::assertSame(TraversalOutcome::Found, $capped->outcome);
        self::assertSame(8, $capped->observedShortestDistance);
        self::assertSame(2, $capped->limitsReport->returnedResultCount);
        self::assertNull($capped->limitsReport->totalMatchedResultCount);
        self::assertSame(3, $capped->limitsReport->matchedResultCountLowerBound);
        self::assertFalse($capped->limitsReport->totalCountExact);
        self::assertTrue($capped->limitsReport->resultsTruncated);
        self::assertFalse($capped->limitsReport->explorationTruncated);
        self::assertTrue($capped->assurance->traversalCompletedWithinDeclaredContract);

        // Capped at 0 -> distance still confirmed (8), paths=[], total=null, lowerBound=1, exact=false!
        $zeroCap = $explorer->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                new StructureRef($s, 'L0'),
                new StructureRef($s, 'L4'),
                TraversalDirection::Forward,
                [RelationType::Calls],
                new TraversalLimits(maxResults: 0),
            ),
        );
        self::assertSame(TraversalOutcome::Found, $zeroCap->outcome);
        self::assertSame(8, $zeroCap->observedShortestDistance);
        self::assertSame([], $zeroCap->paths);
        self::assertNull($zeroCap->limitsReport->totalMatchedResultCount);
        self::assertSame(1, $zeroCap->limitsReport->matchedResultCountLowerBound);
        self::assertFalse($zeroCap->limitsReport->totalCountExact);
        self::assertTrue($zeroCap->limitsReport->resultsTruncated);

        // Path discovery vs exploration completion separation:
        // On A->B->D, A->C->D with maxProcessedEdges=3, target D is found (Found, dist=2)
        // while C->D is truncated (explorationTruncated=true, traversalCompletedWithinDeclaredContract=false).
        $diamond = new GraphResult(
            $s,
            [$this->node($s, 'A'), $this->node($s, 'B'), $this->node($s, 'C'), $this->node($s, 'D')],
            [
                $this->edge($s, 'e_ab', 'A', 'B'),
                $this->edge($s, 'e_ac', 'A', 'C'),
                $this->edge($s, 'e_bd', 'B', 'D'),
                $this->edge($s, 'e_cd', 'C', 'D'),
            ],
            AnalysisCoverage::Unestablished,
        );
        $partialFound = $explorer->explore(
            new TraversalInput($diamond),
            TraversalQuery::shortestPath(
                new StructureRef($s, 'A'),
                new StructureRef($s, 'D'),
                TraversalDirection::Forward,
                [RelationType::Calls],
                new TraversalLimits(maxProcessedEdges: 3),
            ),
        );
        self::assertSame(TraversalOutcome::Found, $partialFound->outcome);
        self::assertSame(2, $partialFound->observedShortestDistance);
        self::assertTrue($partialFound->limitsReport->truncatedByProcessedEdges);
        self::assertTrue($partialFound->limitsReport->explorationTruncated);
        self::assertFalse($partialFound->assurance->traversalCompletedWithinDeclaredContract);
    }
}
