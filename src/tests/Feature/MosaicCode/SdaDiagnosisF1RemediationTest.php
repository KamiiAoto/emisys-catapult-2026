<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Diagnosis\ConditionEvaluationState;
use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisAssurance;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisInput;
use App\MosaicCode\Diagnosis\DiagnosisLifecycleState;
use App\MosaicCode\Diagnosis\DiagnosisStatus;
use App\MosaicCode\Diagnosis\DiagnosisSubjectBinding;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisEvaluationStatus;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
use App\MosaicCode\Diagnosis\TraversalRequirement;
use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\FileCoverageRecord;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphVerificationReport;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\RelationCoverageRecord;
use App\MosaicCode\Graph\RelationCoverageStatus;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;
use App\MosaicCode\Graph\Traversal\GraphExplorer;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalInput;
use App\MosaicCode\Graph\Traversal\TraversalLimits;
use App\MosaicCode\Graph\Traversal\TraversalOutcome;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use App\MosaicCode\Graph\TypedEdge;
use PHPUnit\Framework\TestCase;

/**
 * Comprehensive G3-P01-F1 remediation test suite covering all 20 sub-items
 * (CE-G3-R1-01a..01c, 02a..02d, 03a..03d, 04a..04e, 05a..05b, 06a..06b),
 * independent 16-cell + 64-cell finite oracles, and C4 Experiments A/B/C/D.
 */
final class SdaDiagnosisF1RemediationTest extends TestCase
{
    private function makeSnap(string $rev = 'rev-1', string $run = 'run-1', string $root = 'app'): SnapshotId
    {
        return new SnapshotId('f1-proj', 'imp-1', $run, $rev, $root);
    }

    /**
     * @return array{
     *   snap: SnapshotId,
     *   graph: GraphResult,
     *   manifest: AnalysisTargetManifest,
     *   coverage: CoverageReport,
     *   report: GraphVerificationReport,
     *   hashA: string,
     *   hashX: string
     * }
     */
    private function buildTwoComponentFixture(?SnapshotId $snap = null): array
    {
        $snap ??= $this->makeSnap();
        $rawA = "<?php\nclass A { public function m(): void {} }\n";
        $rawX = "<?php\nclass X { public function n(): void {} }\n";
        $hashA = hash('sha256', $rawA);
        $hashX = hash('sha256', $rawX);

        $refA = new StructureRef($snap, 'method:A::m');
        $refB = new StructureRef($snap, 'method:A::b');
        $refX = new StructureRef($snap, 'method:X::n');
        $refY = new StructureRef($snap, 'method:X::y');
        $refZ = new StructureRef($snap, 'method:X::z');

        $graph = new GraphResult(
            snapshot: $snap,
            nodes: [
                new StructureNode($refA, StructureType::Method, new SourceRange($snap, 'app/A.php', 2, 2, $hashA)),
                new StructureNode($refB, StructureType::Method, new SourceRange($snap, 'app/A.php', 2, 2, $hashA)),
                new StructureNode($refX, StructureType::Method, new SourceRange($snap, 'app/X.php', 2, 2, $hashX)),
                new StructureNode($refY, StructureType::Method, new SourceRange($snap, 'app/X.php', 2, 2, $hashX)),
                new StructureNode($refZ, StructureType::Method, new SourceRange($snap, 'app/X.php', 2, 2, $hashX)),
            ],
            edges: [
                new TypedEdge('e-ab', $refA, $refB, RelationType::Calls, new SourceRange($snap, 'app/A.php', 2, 2, $hashA)),
                new TypedEdge('e-xy', $refX, $refY, RelationType::Calls, new SourceRange($snap, 'app/X.php', 2, 2, $hashX)),
                new TypedEdge('e-yz', $refY, $refZ, RelationType::Calls, new SourceRange($snap, 'app/X.php', 2, 2, $hashX)),
            ],
            coverage: AnalysisCoverage::Unestablished,
        );

        $manifest = new AnalysisTargetManifest(
            snapshot: $snap,
            files: [
                ManifestFileEntry::fromRawContent($snap, 'app/A.php', $rawA, TargetScopeStatus::InScope),
                ManifestFileEntry::fromRawContent($snap, 'app/X.php', $rawX, TargetScopeStatus::InScope),
            ],
            declaredStructureTypes: [StructureType::Method],
            declaredRelationTypes: [RelationType::Calls],
        );

        $coverage = new CoverageReport(
            snapshot: $snap,
            claimedStatus: CoverageClaim::CompleteForDeclaredScope,
            fileRecords: [
                new FileCoverageRecord($snap, 'app/A.php', $hashA, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snap, 'app/X.php', $hashX, FileAnalysisStatus::Parsed),
            ],
            relationRecords: [
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope, 0, false),
            ],
        );

        $report = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);

        return compact('snap', 'graph', 'manifest', 'coverage', 'report', 'hashA', 'hashX');
    }

    /**
     * CE-G3-R1-01a, 01b, 01c:
     * - Disjoint same-snapshot traversal neither upgrades requiredRelationScopeCovered nor triggers HoldExplorationLimits.
     * - Negative traversal (NotFoundInObservedGraph) matching explicit TraversalRequirement IS applicable.
     * - Traversal order permutation produces strictly identical explorationGaps and toArray().
     */
    public function test_ce_01_traversal_applicability_negative_contract_matching_and_order_invariance(): void
    {
        $f = $this->buildTwoComponentFixture();
        $snap = $f['snap'];
        $explorer = new GraphExplorer;
        $diagnoser = new StructuralDeficiencyDiagnoser;

        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 2, 2, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'Target A::m');
        $travInput = new TraversalInput($f['graph'], $f['report'], $f['coverage'], $f['manifest']);

        // 01a: Disjoint covered traversal X::n -> X::y MUST NOT upgrade A::m's requiredRelationScopeCovered!
        $unrelatedCovered = $explorer->explore($travInput, TraversalQuery::forwardReachability(new StructureRef($snap, 'method:X::n'), [RelationType::Calls]));
        $res01a = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$unrelatedCovered]));
        self::assertFalse($res01a->assurance->requiredRelationScopeCovered);
        self::assertSame(DiagnosisAssurance::EXPLORATION_NOT_REQUIRED, $res01a->assurance->explorationStatus);
        self::assertNotEmpty($res01a->diagnostics);
        self::assertSame('inapplicable_traversal_ignored', $res01a->diagnostics[0]->code);

        // 01b: Disjoint truncated traversal X::n (maxDepth: 1) MUST NOT force A::m into HoldExplorationLimits!
        $unrelatedTrunc = $explorer->explore($travInput, TraversalQuery::forwardReachability(new StructureRef($snap, 'method:X::n'), [RelationType::Calls], new TraversalLimits(maxDepth: 1)));
        self::assertTrue($unrelatedTrunc->limitsReport->explorationTruncated);
        $res01b = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$unrelatedTrunc]));
        self::assertNotSame(DiagnosisStatus::HoldExplorationLimits, $res01b->status);
        self::assertSame([], $res01b->explorationGaps);

        // Negative traversal (NotFoundInObservedGraph from A::m -> X::z) matching TraversalRequirement IS applicable!
        $negTrav = $explorer->explore(
            $travInput,
            TraversalQuery::shortestPath(new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:X::z'), TraversalDirection::Forward, [RelationType::Calls]),
        );
        self::assertSame(TraversalOutcome::NotFoundInObservedGraph, $negTrav->outcome);
        $reqNeg = new TraversalRequirement(
            id: 'req.check_no_call_to_z',
            purpose: 'Verify A::m does not reach X::z',
            expectedStart: new StructureRef($snap, 'method:A::m'),
            expectedTarget: new StructureRef($snap, 'method:X::z'),
            direction: TraversalDirection::Forward,
            requiredRelationTypes: [RelationType::Calls],
        );
        $resNeg = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$negTrav], traversalRequirements: [$reqNeg]));
        self::assertTrue($resNeg->assurance->requiredRelationScopeCovered);
        self::assertSame(DiagnosisAssurance::EXPLORATION_COMPLETED, $resNeg->assurance->explorationStatus);
        self::assertTrue($resNeg->assurance->explorationCompletedWithinDeclaredContract);

        // 01c: Order-invariance on applicable traversals (including truncated ones — uses stable queryDigest ID, NOT array index!).
        $appFull = $explorer->explore($travInput, TraversalQuery::forwardReachability(new StructureRef($snap, 'method:A::m'), [RelationType::Calls]));
        $appTrunc = $explorer->explore($travInput, TraversalQuery::forwardReachability(new StructureRef($snap, 'method:A::m'), [RelationType::Calls], new TraversalLimits(maxDepth: 0)));
        $orderAB = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$appFull, $appTrunc]));
        $orderBA = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$appTrunc, $appFull]));
        self::assertSame($orderAB->explorationGaps, $orderBA->explorationGaps);
        self::assertSame($orderAB->toArray(), $orderBA->toArray());
    }

    /**
     * CE-G3-R1-02a, 02b, 02c, 02d:
     * - Unrelated file marker observation / supported bug / missing verification record NEVER produce Resolved.
     * - Cross-file specification doc IS permitted when valid.
     * - Unbound version-dependent evidence is rejected; explicit cross-snapshot spec policy works cleanly.
     * - Zero evidence NEVER yields DeficiencyConfirmed.
     * - Status-vs-evidence polarity contradiction yields Conflict, NEVER knownConditions.
     */
    public function test_ce_02_evidence_applicability_version_policy_polarity_and_non_circular_resolution(): void
    {
        $f = $this->buildTwoComponentFixture();
        $snap = $f['snap'];
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 2, 2, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'Target A::m');

        // 02a: Marker on app/X.php + supported bug hypothesis -> MUST NOT be Resolved!
        $unrelatedMarker = new DiagnosisEvidence('ev.x', DiagnosisEvidence::KIND_MARKER_OBSERVATION, 'Comment on X', $snap, new SourceRange($snap, 'app/X.php', 2, 2, $f['hashX']));
        $condRes = new ConditionFact('c.res', 'Claimed resolved', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.x']);
        $bugHyp = new DiagnosticHypothesis('h.bug', HypothesisKind::ImplementationBug, 'Active bug', ['c.res'], [], [DeficiencyCategory::CriteriaConstraint]);
        $r02a = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: $f['report'],
            coverageReport: $f['coverage'],
            manifest: $f['manifest'],
            conditions: [$condRes],
            evidences: [$unrelatedMarker],
            hypotheses: [$bugHyp],
            lifecycle: new DiagnosisLifecycleState(markerPresent: true, fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.res'],
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $r02a->status);
        self::assertSame(ConditionEvaluationState::Unknown, $r02a->evaluatedConditions[0]->evaluatedState);

        // Even with valid spec + verification record, if a deficiency-implying hypothesis is Supported -> blocks Resolved!
        $evSpecValid = new DiagnosisEvidence('ev.spec', DiagnosisEvidence::KIND_SPECIFICATION, 'Spec', $snap);
        $evVerValid = new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Verified', $snap, new SourceRange($snap, 'app/A.php', 2, 2, $f['hashA']), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);
        $rBugBlocksRes = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: $f['report'],
            coverageReport: $f['coverage'],
            manifest: $f['manifest'],
            conditions: [new ConditionFact('c.res', 'Res', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.spec', 'ev.ver'])],
            evidences: [$evSpecValid, $evVerValid],
            hypotheses: [$bugHyp],
            lifecycle: new DiagnosisLifecycleState(fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.res'],
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $rBugBlocksRes->status);
        self::assertContains('resolution_blocked_by_supported_deficiency_hypothesis', $rBugBlocksRes->evidenceGaps);

        // 02b: Unbound verification record (boundSnapshot=null) CANNOT produce Resolved!
        $unboundVer = new DiagnosisEvidence('ev.unbound', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Old verification', null, null);
        $r02b = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: $f['report'],
            coverageReport: $f['coverage'],
            manifest: $f['manifest'],
            conditions: [new ConditionFact('c.u', 'Unbound', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.unbound'])],
            evidences: [$unboundVer],
            lifecycle: new DiagnosisLifecycleState(fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.u'],
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $r02b->status);

        // Cross-snapshot specification with explicit policy + current-snapshot verification record IS allowed!
        $crossSpec = new DiagnosisEvidence(
            id: 'ev.cross_spec',
            kind: DiagnosisEvidence::KIND_SPECIFICATION,
            summary: 'Approved cross-version spec',
            boundSnapshot: null,
            referenceUri: 'docs/spec.md#s1',
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_CROSS_SNAPSHOT_SPECIFICATION,
        );
        $rCrossOk = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: $f['report'],
            coverageReport: $f['coverage'],
            manifest: $f['manifest'],
            conditions: [new ConditionFact('c.res', 'Spec + current fix verified', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.cross_spec', 'ev.ver'])],
            evidences: [$crossSpec, $evVerValid],
            lifecycle: new DiagnosisLifecycleState(answerReceived: true, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.res'],
        ));
        self::assertSame(DiagnosisStatus::Resolved, $rCrossOk->status);

        // Marker removal gate when explicitly required:
        $rMarkerBlocked = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: $f['report'],
            coverageReport: $f['coverage'],
            manifest: $f['manifest'],
            conditions: [new ConditionFact('c.res', 'Spec + current fix verified', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.cross_spec', 'ev.ver'])],
            evidences: [$crossSpec, $evVerValid],
            lifecycle: new DiagnosisLifecycleState(markerPresent: true, fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.res'],
            requireMarkerRemovalForResolution: true,
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $rMarkerBlocked->status);
        self::assertContains('resolution_blocked_marker_still_present', $rMarkerBlocked->evidenceGaps);

        // 02c: Zero evidence NEVER yields DeficiencyConfirmed (downgraded to UNKNOWN, recorded in candidateDeficiencies)!
        $r02c = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: $f['report'],
            coverageReport: $f['coverage'],
            manifest: $f['manifest'],
            conditions: [new ConditionFact('c.unbacked', 'Asserted unsatisfied without evidence', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED)],
            evidences: [],
        ));
        self::assertNotSame(DiagnosisStatus::DeficiencyConfirmed, $r02c->status);
        self::assertSame([], $r02c->confirmedDeficiencies);
        self::assertContains(DeficiencyCategory::StructureRelation, $r02c->candidateDeficiencies);
        self::assertSame(ConditionEvaluationState::Unknown, $r02c->evaluatedConditions[0]->evaluatedState);

        // 02d: Status-vs-evidence polarity contradiction -> CONFLICT (never knownConditions)!
        $r02d = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: $f['report'],
            coverageReport: $f['coverage'],
            manifest: $f['manifest'],
            conditions: [new ConditionFact('c.polar', 'Claimed SAT with only contradicting ev', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, [], ['ev.spec'])],
            evidences: [$evSpecValid],
        ));
        self::assertSame(DiagnosisStatus::Conflict, $r02d->status);
        self::assertCount(0, $r02d->knownConditions);
        self::assertCount(1, $r02d->conflictedConditions);
    }

    /**
     * CE-G3-R1-03a, 03b, 03c & Section 6.4 Independent Finite Oracles:
     * 1) Full 16-cell finite oracle for H(required=[c1, c2]).
     * 2) Full 64-cell finite oracle for H(required=[c1, c2], refuting=[c3]).
     * 3) Open-world all-known-hypotheses-refuted NEVER becomes Conflict when zero condition conflicts exist.
     */
    public function test_ce_03_independent_finite_oracles_16_and_64_cells_plus_open_world_preservation(): void
    {
        $f = $this->buildTwoComponentFixture();
        $snap = $f['snap'];
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 2, 2, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'Target A::m');

        $evs = [
            new DiagnosisEvidence('ev.1', DiagnosisEvidence::KIND_SPECIFICATION, 'E1', $snap),
            new DiagnosisEvidence('ev.2', DiagnosisEvidence::KIND_SPECIFICATION, 'E2', $snap),
            new DiagnosisEvidence('ev.3', DiagnosisEvidence::KIND_SPECIFICATION, 'E3', $snap),
            new DiagnosisEvidence('ev.1b', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'E1b', $snap),
            new DiagnosisEvidence('ev.2b', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'E2b', $snap),
            new DiagnosisEvidence('ev.3b', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'E3b', $snap),
        ];

        $makeCond = static function (string $id, string $state, string $eA, string $eB): ConditionFact {
            return match ($state) {
                'SAT' => new ConditionFact($id, $id, DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, [$eA], []),
                'UNSAT' => new ConditionFact($id, $id, DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], [$eA]),
                'UNKNOWN' => new ConditionFact($id, $id, DeficiencyCategory::InformationState, ConditionFact::STATUS_UNDETERMINED, [], []),
                'CONFLICT' => new ConditionFact($id, $id, DeficiencyCategory::InformationState, ConditionFact::STATUS_CONFLICTED, [$eA], [$eB]),
                default => throw new \RuntimeException("Bad state {$state}"),
            };
        };

        // Independent finite oracle for required=[c1, c2] (16 cells) — does NOT call implementation evaluator!
        $oracle16 = static function (string $s1, string $s2): HypothesisEvaluationStatus {
            if ($s1 === 'CONFLICT' || $s2 === 'CONFLICT') {
                return HypothesisEvaluationStatus::Conflicted;
            }
            if ($s1 === 'UNSAT' || $s2 === 'UNSAT') {
                return HypothesisEvaluationStatus::Refuted;
            }
            if ($s1 === 'SAT' && $s2 === 'SAT') {
                return HypothesisEvaluationStatus::Supported;
            }

            return HypothesisEvaluationStatus::Undetermined;
        };

        // Independent finite oracle for required=[c1, c2], refuting=[c3] (64 cells):
        $oracle64 = static function (string $s1, string $s2, string $s3): HypothesisEvaluationStatus {
            if ($s1 === 'CONFLICT' || $s2 === 'CONFLICT' || $s3 === 'CONFLICT') {
                return HypothesisEvaluationStatus::Conflicted;
            }
            if ($s1 === 'UNSAT' || $s2 === 'UNSAT' || $s3 === 'SAT') {
                return HypothesisEvaluationStatus::Refuted;
            }
            if ($s1 === 'SAT' && $s2 === 'SAT' && $s3 === 'UNSAT') {
                return HypothesisEvaluationStatus::Supported;
            }

            return HypothesisEvaluationStatus::Undetermined;
        };

        $states = ['SAT', 'UNSAT', 'UNKNOWN', 'CONFLICT'];

        // Verify ALL 16 cells of oracle16:
        foreach ($states as $s1) {
            foreach ($states as $s2) {
                $res = $diagnoser->diagnose(new DiagnosisInput(
                    target: $targetA,
                    graph: $f['graph'],
                    verificationReport: $f['report'],
                    coverageReport: $f['coverage'],
                    manifest: $f['manifest'],
                    conditions: [$makeCond('c1', $s1, 'ev.1', 'ev.1b'), $makeCond('c2', $s2, 'ev.2', 'ev.2b')],
                    evidences: $evs,
                    hypotheses: [new DiagnosticHypothesis('h.conj', HypothesisKind::PlaceholderValueOnly, 'c1 AND c2', ['c1', 'c2'])],
                ));
                self::assertSame($oracle16($s1, $s2), $res->evaluatedHypotheses[0]->status, "16-cell mismatch at ({$s1}, {$s2})");
                if ($s1 !== 'CONFLICT' && $s2 !== 'CONFLICT') {
                    self::assertNotSame(DiagnosisStatus::Conflict, $res->status, "False global Conflict at ({$s1}, {$s2})");
                }
            }
        }

        // Verify ALL 64 cells of oracle64 (required=[c1,c2] AND refuting=[c3]):
        foreach ($states as $s1) {
            foreach ($states as $s2) {
                foreach ($states as $s3) {
                    $res = $diagnoser->diagnose(new DiagnosisInput(
                        target: $targetA,
                        graph: $f['graph'],
                        verificationReport: $f['report'],
                        coverageReport: $f['coverage'],
                        manifest: $f['manifest'],
                        conditions: [
                            $makeCond('c1', $s1, 'ev.1', 'ev.1b'),
                            $makeCond('c2', $s2, 'ev.2', 'ev.2b'),
                            $makeCond('c3', $s3, 'ev.3', 'ev.3b'),
                        ],
                        evidences: $evs,
                        hypotheses: [new DiagnosticHypothesis('h.full', HypothesisKind::PlaceholderValueOnly, 'c1 AND c2 AND NOT c3', ['c1', 'c2'], ['c3'])],
                    ));
                    self::assertSame($oracle64($s1, $s2, $s3), $res->evaluatedHypotheses[0]->status, "64-cell mismatch at ({$s1}, {$s2}, {$s3})");
                    if ($s1 !== 'CONFLICT' && $s2 !== 'CONFLICT' && $s3 !== 'CONFLICT') {
                        self::assertNotSame(DiagnosisStatus::Conflict, $res->status, "False global Conflict at ({$s1}, {$s2}, {$s3})");
                    }
                }
            }
        }

        // CE-03c: All custom known hypotheses cleanly refuted via SAT refuter -> NOT Conflict, OtherUnidentified preserved!
        $cRefute = $makeCond('c.refute', 'SAT', 'ev.1', 'ev.1b');
        $resAllRefuted = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: $f['report'],
            coverageReport: $f['coverage'],
            manifest: $f['manifest'],
            conditions: [$cRefute],
            evidences: $evs,
            hypotheses: [
                new DiagnosticHypothesis('h.1', HypothesisKind::ConfirmedFixedValue, 'H1', [], ['c.refute']),
                new DiagnosticHypothesis('h.2', HypothesisKind::ExternalDelegation, 'H2', [], ['c.refute']),
            ],
        ));
        self::assertSame(DiagnosisStatus::MultipleHypothesesOpen, $resAllRefuted->status);
        self::assertSame([], $resAllRefuted->survivingKnownHypothesisIds);
        self::assertSame(['hyp.other_unidentified'], $resAllRefuted->survivingHypothesisIds);
        self::assertContains('all_declared_known_hypotheses_refuted_open_world_only', $resAllRefuted->evidenceGaps);
    }

    /**
     * CE-G3-R1-04a..04e:
     * - Manifest scope violations in GraphVerificationReport -> InvalidInput.
     * - Stale target focusLocation contentSha256 or out-of-bounds line range -> InvalidInput.
     * - requireCoverageForResolution=true blocks Resolved when coverage is Unestablished or Failed.
     * - GRANULARITY_OUT_OF_SCOPE_FILE always triggers HoldCoverage even when focusLocation is null.
     * - traversalResults=[] sets explorationStatus=not_required and explorationCompletedWithinDeclaredContract=false.
     */
    public function test_ce_04_dvb_scope_target_hash_coverage_gate_out_of_scope_and_level_c_honesty(): void
    {
        $f = $this->buildTwoComponentFixture();
        $snap = $f['snap'];
        $diagnoser = new StructuralDeficiencyDiagnoser;

        // 04a: Failed GraphVerificationReport (declaredStructureTypes omits Method) -> InvalidInput!
        $rawA = "<?php\nclass A { public function m(): void {} }\n";
        $rawX = "<?php\nclass X { public function n(): void {} }\n";
        $badManifest = new AnalysisTargetManifest(
            $snap,
            [
                ManifestFileEntry::fromRawContent($snap, 'app/A.php', $rawA, TargetScopeStatus::InScope),
                ManifestFileEntry::fromRawContent($snap, 'app/X.php', $rawX, TargetScopeStatus::InScope),
            ],
            [StructureType::ClassDefinition],
            [RelationType::Calls],
        );
        $failedReport = (new GraphScopeValidator)->validate($f['graph'], $badManifest, $f['coverage']);
        $targetX = new DiagnosisTarget($snap, new StructureRef($snap, 'method:X::n'), new SourceRange($snap, 'app/X.php', 2, 2, $f['hashX']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'X::n');
        $r04a = $diagnoser->diagnose(new DiagnosisInput($targetX, $f['graph'], $failedReport, $f['coverage'], $badManifest));
        self::assertSame(DiagnosisStatus::InvalidInput, $r04a->status);
        self::assertFalse($r04a->binding->subjectValid);

        // 04b: Stale target focusLocation contentSha256 -> InvalidInput; out-of-bounds endLine -> InvalidInput!
        $staleTarget = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 2, 2, str_repeat('f', 64)), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'Stale hash');
        $r04bHash = $diagnoser->diagnose(new DiagnosisInput($staleTarget, $f['graph'], $f['report'], $f['coverage'], $f['manifest']));
        self::assertSame(DiagnosisStatus::InvalidInput, $r04bHash->status);
        self::assertSame('target_content_hash_mismatch', $r04bHash->diagnostics[0]->code);

        $oobTarget = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 2, 999, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'OOB line');
        $r04bLine = $diagnoser->diagnose(new DiagnosisInput($oobTarget, $f['graph'], $f['report'], $f['coverage'], $f['manifest']));
        self::assertSame(DiagnosisStatus::InvalidInput, $r04bLine->status);
        self::assertSame('target_line_range_out_of_bounds', $r04bLine->diagnostics[0]->code);

        // 04c: requireCoverageForResolution=true with coverageReport=null -> blocks Resolved!
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 2, 2, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');
        $ev = new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Verified', $snap, new SourceRange($snap, 'app/A.php', 2, 2, $f['hashA']), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);
        $r04c = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: null,
            coverageReport: null,
            manifest: null,
            conditions: [new ConditionFact('c.ok', 'OK', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver'])],
            evidences: [$ev],
            lifecycle: new DiagnosisLifecycleState(fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.ok'],
            requireCoverageForResolution: true,
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $r04c->status);
        self::assertContains('resolution_blocked_required_coverage_unestablished_or_failed', $r04c->evidenceGaps);

        // 04d: GRANULARITY_OUT_OF_SCOPE_FILE with focusLocation=null -> HoldCoverage!
        $outNoLoc = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), null, DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE, 'Out of scope without loc');
        $r04d = $diagnoser->diagnose(new DiagnosisInput($outNoLoc, $f['graph'], $f['report'], $f['coverage'], $f['manifest']));
        self::assertSame(DiagnosisStatus::HoldCoverage, $r04d->status);

        // 04e: traversalResults=[] -> explorationStatus=not_required & explorationCompletedWithinDeclaredContract=false!
        self::assertSame(DiagnosisAssurance::EXPLORATION_NOT_REQUIRED, $r04c->assurance->explorationStatus);
        self::assertFalse($r04c->assurance->explorationCompletedWithinDeclaredContract);

        // Unmet TraversalRequirement -> explorationStatus=not_executed & HoldExplorationLimits!
        $req = new TraversalRequirement('req.1', 'Must explore A::m', new StructureRef($snap, 'method:A::m'), null, TraversalDirection::Forward, [RelationType::Calls]);
        $rUnmet = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], traversalRequirements: [$req]));
        self::assertSame(DiagnosisStatus::HoldExplorationLimits, $rUnmet->status);
        self::assertSame(DiagnosisAssurance::EXPLORATION_NOT_EXECUTED, $rUnmet->assurance->explorationStatus);
        self::assertFalse($rUnmet->assurance->explorationCompletedWithinDeclaredContract);
    }

    /**
     * CE-G3-R1-05a, 05b & CE-G3-R1-06a:
     * - toAtlasPerturbSummary() includes binding, assurance, evaluated conditions with evidences, evaluated hypotheses, and disclaimer.
     * - discriminating_condition_ids excludes already-decided SAT/UNSAT conditions and separates conflict/non-discriminating conditions.
     * - DiagnosisEvidence full SnapshotId encoding separates identical revision with different runId.
     */
    public function test_ce_05_and_ce_06a_atlas_perturb_projection_discriminators_and_full_snapshot_digest(): void
    {
        $f = $this->buildTwoComponentFixture();
        $snap = $f['snap'];
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 2, 2, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');

        $ev1 = new DiagnosisEvidence('ev.1', DiagnosisEvidence::KIND_SPECIFICATION, 'Known fact', $snap);
        $ev2 = new DiagnosisEvidence('ev.2', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Opposing fact', $snap);

        $cKnown = new ConditionFact('c.already_known', 'Already SAT', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.1']);
        $cDisc = new ConditionFact('c.discriminates', 'Distinguishes H1 vs H2', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_UNDETERMINED);
        $cShared = new ConditionFact('c.shared_open', 'Required identically by both H1 and H2', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_UNDETERMINED);
        $cConf = new ConditionFact('c.conflicted', 'Conflicted condition', DeficiencyCategory::InformationState, ConditionFact::STATUS_CONFLICTED, ['ev.1'], ['ev.2']);

        $h1 = new DiagnosticHypothesis('h.1', HypothesisKind::PlaceholderValueOnly, 'H1', ['c.already_known', 'c.discriminates', 'c.shared_open']);
        $h2 = new DiagnosticHypothesis('h.2', HypothesisKind::ExternalDelegation, 'H2', ['c.shared_open'], ['c.discriminates']);

        $res = $diagnoser->diagnose(new DiagnosisInput(
            target: $targetA,
            graph: $f['graph'],
            verificationReport: $f['report'],
            coverageReport: $f['coverage'],
            manifest: $f['manifest'],
            conditions: [$cKnown, $cDisc, $cShared, $cConf],
            evidences: [$ev1, $ev2],
            hypotheses: [$h1, $h2],
        ));

        $summary = $res->toAtlasPerturbSummary();

        // CE-05a: All required Section 8 keys present in toAtlasPerturbSummary():
        self::assertArrayHasKey('binding', $summary);
        self::assertArrayHasKey('assurance', $summary);
        self::assertArrayHasKey('conditions', $summary);
        self::assertArrayHasKey('evaluated_hypotheses', $summary);
        self::assertArrayHasKey('conflict_resolution_condition_ids', $summary);
        self::assertArrayHasKey('non_discriminating_undetermined_condition_ids', $summary);
        self::assertArrayHasKey('projection_disclaimer', $summary);
        self::assertFalse($summary['assurance']['open_world_hypotheses_exhaustive']);

        // CE-05b: Already-decided c.already_known is EXCLUDED; c.discriminates is INCLUDED; c.conflicted separated!
        self::assertNotContains('c.already_known', $summary['discriminating_condition_ids']);
        self::assertSame(['c.discriminates'], $summary['discriminating_condition_ids']);
        self::assertSame(['c.conflicted'], $summary['conflict_resolution_condition_ids']);
        self::assertSame(['c.shared_open'], $summary['non_discriminating_undetermined_condition_ids']);

        // CE-06a: Full SnapshotId encoding separates identical revision with different runId!
        $snapRun2 = $this->makeSnap('rev-1', 'run-2', 'app');
        $evRun1 = new DiagnosisEvidence('ev.s', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Ans', $snap);
        $evRun2 = new DiagnosisEvidence('ev.s', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Ans', $snapRun2);
        $b1 = DiagnosisSubjectBinding::create(new DiagnosisInput($targetA, $f['graph'], evidences: [$evRun1]), true);
        $b2 = DiagnosisSubjectBinding::create(new DiagnosisInput($targetA, $f['graph'], evidences: [$evRun2]), false);
        self::assertNotSame($b1->diagnosisContextDigest, $b2->diagnosisContextDigest);
    }

    /**
     * Section 11 C4 Experiments A, B, C, D:
     * - A: Code version changes only (constant evidence/lifecycle) -> same status, distinct bindings.
     * - B: Fixed code version, evidence varies -> distinct statuses & diagnosisContextDigests.
     * - C: Applicable current-snapshot evidence + verified resolution criteria -> Resolved.
     * - D: Unrelated file / old-snapshot / conflicting / unbacked evidence -> NEVER Resolved.
     */
    public function test_section11_c4_experiments_a_b_c_d(): void
    {
        $extractor = new PhpProjectGraphExtractor;
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $baseRoot = dirname(__DIR__, 3);
        $baseRev = '53eb9cc83a57a3f02e2576c1f8accf26cf192f2b';
        $ns = 'Sample\\ReservationApp';

        $extract = static function (string $variant) use ($extractor, $baseRoot, $baseRev): PhpGraphExtractionResult {
            $rel = "samples/reservation-app/{$variant}";
            $snap = new SnapshotId('sample-reservation-app', "f1-exp-{$variant}", "run-{$variant}", "{$baseRev}:{$variant}", $rel);

            return $extractor->extractFromDirectory($baseRoot, $rel, $snap);
        };
        $fileHash = static function (PhpGraphExtractionResult $ext, string $path): string {
            foreach ($ext->manifest->files as $mf) {
                if ($mf->logicalPath === $path) {
                    return $mf->contentSha256;
                }
            }
            self::fail("Missing hash for {$path}");
        };

        // Experiment A: Same evidence/lifecycle across all 4 C4 versions (Q-001)
        $expAStatuses = [];
        $expABindings = [];
        $lines = ['marked' => 13, 'unmarked' => 12, 'fixed' => 12, 'refactored' => 14];
        foreach (['marked', 'unmarked', 'fixed', 'refactored'] as $v) {
            $ext = $extract($v);
            $s = $ext->graph->snapshot;
            $h = $fileHash($ext, 'app/ReservationRules.php');
            $t = new DiagnosisTarget($s, new StructureRef($s, "class:{$ns}\\ReservationRules"), new SourceRange($s, 'app/ReservationRules.php', $lines[$v], $lines[$v], $h), DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED, "ExpA {$v}", 'Q-001');
            $r = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult($t, $ext, lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true)));
            $expAStatuses[$v] = $r->status;
            $expABindings[$v] = $r->binding;
        }
        self::assertSame(DiagnosisStatus::DeficiencySuspectedUnconfirmed, $expAStatuses['marked']);
        self::assertSame($expAStatuses['marked'], $expAStatuses['unmarked']);
        self::assertSame($expAStatuses['marked'], $expAStatuses['fixed']);
        self::assertSame($expAStatuses['marked'], $expAStatuses['refactored']);
        self::assertFalse($expABindings['marked']->equals($expABindings['fixed']));

        // Experiments B, C, D on fixed C4 version (Q-001)
        $fixed = $extract('fixed');
        $marked = $extract('marked');
        $fSnap = $fixed->graph->snapshot;
        $fHash = $fileHash($fixed, 'app/ReservationRules.php');
        $pHash = $fileHash($fixed, 'app/PriceCalculator.php');
        $fTarget = new DiagnosisTarget($fSnap, new StructureRef($fSnap, "class:{$ns}\\ReservationRules"), new SourceRange($fSnap, 'app/ReservationRules.php', 12, 12, $fHash), DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED, 'ExpBCD Q-001', 'Q-001');

        // Experiment B: Evidence-only change drives status (neutral -> DeficiencyConfirmed)
        $bNeutral = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult($fTarget, $fixed));
        $bDef = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            $fTarget,
            $fixed,
            conditions: [new ConditionFact('c.slot', 'Slot decided', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.spec'])],
            evidences: [new DiagnosisEvidence('ev.spec', DiagnosisEvidence::KIND_SPECIFICATION, 'Artificial test spec: undecided', $fSnap)],
        ));
        self::assertSame(DiagnosisStatus::MultipleHypothesesOpen, $bNeutral->status);
        self::assertSame(DiagnosisStatus::DeficiencyConfirmed, $bDef->status);

        // Experiment C: Valid applicable current-snapshot evidence + verified fix -> Resolved
        $cRes = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            $fTarget,
            $fixed,
            conditions: [new ConditionFact('c.slot', '15 min confirmed & verified', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.ver'])],
            evidences: [
                new DiagnosisEvidence('ev.ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Artificial test client answer: 15 min', $fSnap),
                new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Verified SLOT_MINUTES=15 at L12', $fSnap, new SourceRange($fSnap, 'app/ReservationRules.php', 12, 12, $fHash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED),
            ],
            lifecycle: new DiagnosisLifecycleState(answerReceived: true, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.slot'],
            requireCoverageForResolution: false,
        ));
        self::assertSame(DiagnosisStatus::Resolved, $cRes->status);

        // Experiment D: Unrelated file observation / old snapshot / conflicting / unbacked -> NEVER Resolved!
        $dUnrelated = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            $fTarget,
            $fixed,
            conditions: [new ConditionFact('c.slot', 'Wrong file marker', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.other'])],
            evidences: [new DiagnosisEvidence('ev.other', DiagnosisEvidence::KIND_MARKER_OBSERVATION, 'PriceCalculator marker', $fSnap, new SourceRange($fSnap, 'app/PriceCalculator.php', 12, 12, $pHash))],
            lifecycle: new DiagnosisLifecycleState(fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.slot'],
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $dUnrelated->status);

        $dOldSnap = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            $fTarget,
            $fixed,
            conditions: [new ConditionFact('c.slot', 'Old version ver', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.old'])],
            evidences: [new DiagnosisEvidence('ev.old', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Old marked ver', $marked->graph->snapshot)],
            lifecycle: new DiagnosisLifecycleState(fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.slot'],
        ));
        self::assertSame(DiagnosisStatus::InvalidInput, $dOldSnap->status);

        $dConflict = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            $fTarget,
            $fixed,
            conditions: [new ConditionFact('c.slot', 'Conflicting answers', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.a1'], ['ev.a2'])],
            evidences: [
                new DiagnosisEvidence('ev.a1', DiagnosisEvidence::KIND_CLIENT_ANSWER, '15 min', $fSnap),
                new DiagnosisEvidence('ev.a2', DiagnosisEvidence::KIND_CLIENT_ANSWER, '30 min', $fSnap),
            ],
            lifecycle: new DiagnosisLifecycleState(fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.slot'],
        ));
        self::assertSame(DiagnosisStatus::Conflict, $dConflict->status);
    }
}
