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
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
use App\MosaicCode\Diagnosis\TraversalRequirement;
use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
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
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use App\MosaicCode\Graph\TypedEdge;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Comprehensive G3-P01-F2 remediation test suite covering all 7 R2 sub-items
 * (CE-G3-R2-01a, 01b, 02a, 02b, 03, 04a, 04b) + OBS-G3-R2-01 + positive controls (Section 12).
 */
final class SdaDiagnosisF2RemediationTest extends TestCase
{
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
    private function buildDiamondFixture(): array
    {
        $snap = new SnapshotId('f2-proj', 'imp-1', 'run-1', 'rev-1', 'app');
        $rawA = "<?php\nclass A {\n    public function m(): void {}\n    public function b(): void {}\n    public function c(): void {}\n    public function d(): void {}\n}\n";
        $rawX = "<?php\nclass X {\n    public function n(): void {}\n}\n";
        $hashA = hash('sha256', $rawA);
        $hashX = hash('sha256', $rawX);

        $refClassA = new StructureRef($snap, 'class:A');
        $refA = new StructureRef($snap, 'method:A::m');
        $refB = new StructureRef($snap, 'method:A::b');
        $refC = new StructureRef($snap, 'method:A::c');
        $refD = new StructureRef($snap, 'method:A::d');
        $refX = new StructureRef($snap, 'method:X::n');

        $graph = new GraphResult(
            snapshot: $snap,
            nodes: [
                new StructureNode($refClassA, StructureType::ClassDefinition, new SourceRange($snap, 'app/A.php', 2, 7, $hashA)),
                new StructureNode($refA, StructureType::Method, new SourceRange($snap, 'app/A.php', 3, 3, $hashA)),
                new StructureNode($refB, StructureType::Method, new SourceRange($snap, 'app/A.php', 4, 4, $hashA)),
                new StructureNode($refC, StructureType::Method, new SourceRange($snap, 'app/A.php', 5, 5, $hashA)),
                new StructureNode($refD, StructureType::Method, new SourceRange($snap, 'app/A.php', 6, 6, $hashA)),
                new StructureNode($refX, StructureType::Method, new SourceRange($snap, 'app/X.php', 3, 3, $hashX)),
            ],
            edges: [
                new TypedEdge('c-am', $refClassA, $refA, RelationType::Contains, new SourceRange($snap, 'app/A.php', 3, 3, $hashA)),
                new TypedEdge('e-ab', $refA, $refB, RelationType::Calls, new SourceRange($snap, 'app/A.php', 3, 3, $hashA)),
                new TypedEdge('e-ac', $refA, $refC, RelationType::Calls, new SourceRange($snap, 'app/A.php', 3, 3, $hashA)),
                new TypedEdge('e-bd', $refB, $refD, RelationType::Calls, new SourceRange($snap, 'app/A.php', 4, 4, $hashA)),
                new TypedEdge('e-cd', $refC, $refD, RelationType::Calls, new SourceRange($snap, 'app/A.php', 5, 5, $hashA)),
            ],
            coverage: AnalysisCoverage::Unestablished,
        );

        $manifest = new AnalysisTargetManifest(
            snapshot: $snap,
            files: [
                ManifestFileEntry::fromRawContent($snap, 'app/A.php', $rawA, TargetScopeStatus::InScope),
                ManifestFileEntry::fromRawContent($snap, 'app/X.php', $rawX, TargetScopeStatus::InScope),
            ],
            declaredStructureTypes: [StructureType::ClassDefinition, StructureType::Method],
            declaredRelationTypes: [RelationType::Contains, RelationType::Calls],
        );

        $coverage = new CoverageReport(
            snapshot: $snap,
            claimedStatus: CoverageClaim::CompleteForDeclaredScope,
            fileRecords: [
                new FileCoverageRecord($snap, 'app/A.php', $hashA, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snap, 'app/X.php', $hashX, FileAnalysisStatus::Parsed),
            ],
            relationRecords: [
                new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope),
            ],
        );

        $report = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);

        return compact('snap', 'graph', 'manifest', 'coverage', 'report', 'hashA', 'hashX');
    }

    /**
     * CE-G3-R2-01a & 01b:
     * - Mismatched analysis evidence on attached traversal is rejected as InvalidInput (traversal_analysis_evidence_mismatch).
     * - Same evidence with permuted file/relation enumeration order remains accepted!
     * - resultsTruncated=true is propagated into assurance + explorationGaps without spurious HoldExplorationLimits
     *   when only existence is needed, and DOES trigger HoldExplorationLimits when requireCompleteResultSet=true.
     */
    public function test_ce_r2_01_traversal_evidence_reconciliation_and_results_truncation_separation(): void
    {
        $f = $this->buildDiamondFixture();
        $snap = $f['snap'];
        $explorer = new GraphExplorer;
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');

        // 01a: Traversal computed over CALLS=Covered rejected on DiagnosisInput with CALLS=Unanalyzed!
        $unanalyzedCov = new CoverageReport(
            $snap,
            CoverageClaim::Partial,
            [
                new FileCoverageRecord($snap, 'app/A.php', $f['hashA'], FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snap, 'app/X.php', $f['hashX'], FileAnalysisStatus::Parsed),
            ],
            [
                new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Unanalyzed),
            ],
        );
        $unanalyzedRep = (new GraphScopeValidator)->validate($f['graph'], $f['manifest'], $unanalyzedCov);
        $cleanTrav = $explorer->explore(
            new TraversalInput($f['graph'], $f['report'], $f['coverage'], $f['manifest']),
            TraversalQuery::forwardReachability(new StructureRef($snap, 'method:A::m'), [RelationType::Calls]),
        );

        $rMismatch = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $unanalyzedRep, $unanalyzedCov, $f['manifest'], [$cleanTrav]));
        self::assertSame(DiagnosisStatus::InvalidInput, $rMismatch->status);
        self::assertFalse($rMismatch->binding->subjectValid);
        self::assertSame('traversal_analysis_evidence_mismatch', $rMismatch->diagnostics[0]->code);

        // Positive control: Same DVB report/coverage with permuted SDA evidences, conditions, and traversals stays 100% order-invariant!
        $ev1 = new DiagnosisEvidence('ev.1', DiagnosisEvidence::KIND_SPECIFICATION, 'Spec 1', $snap);
        $ev2 = new DiagnosisEvidence('ev.2', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Ans 2', $snap);
        $c1 = new ConditionFact('c.1', 'Cond 1', DeficiencyCategory::InformationState, ConditionFact::STATUS_UNDETERMINED);
        $c2 = new ConditionFact('c.2', 'Cond 2', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.1']);
        $cleanTravBwd = $explorer->explore(
            new TraversalInput($f['graph'], $f['report'], $f['coverage'], $f['manifest']),
            TraversalQuery::backwardReachability(new StructureRef($snap, 'method:A::m'), [RelationType::Calls]),
        );
        $rOrderA = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$cleanTrav, $cleanTravBwd], [$c1, $c2], [$ev1, $ev2]));
        $rOrderB = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$cleanTravBwd, $cleanTrav], [$c2, $c1], [$ev2, $ev1]));
        self::assertTrue($rOrderA->binding->subjectValid);
        self::assertTrue($rOrderA->assurance->requiredRelationScopeCovered);
        self::assertTrue($rOrderA->binding->equals($rOrderB->binding));
        self::assertSame($rOrderA->toArray(), $rOrderB->toArray());

        // 01b: ShortestPath(maxResults: 1) on diamond -> resultsTruncated=true propagated!
        $resTruncTrav = $explorer->explore(
            new TraversalInput($f['graph'], $f['report'], $f['coverage'], $f['manifest']),
            TraversalQuery::shortestPath(
                new StructureRef($snap, 'method:A::m'),
                new StructureRef($snap, 'method:A::d'),
                TraversalDirection::Forward,
                [RelationType::Calls],
                new TraversalLimits(maxResults: 1),
            ),
        );

        // Existence-only (requireCompleteResultSet: false): completed=true, NOT HoldExplorationLimits, yet resultsTruncated=true & gap present!
        $rExist = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$resTruncTrav]));
        self::assertNotSame(DiagnosisStatus::HoldExplorationLimits, $rExist->status);
        self::assertSame(DiagnosisAssurance::EXPLORATION_COMPLETED, $rExist->assurance->explorationStatus);
        self::assertTrue($rExist->assurance->resultsTruncated);
        self::assertNotEmpty($rExist->explorationGaps);
        self::assertTrue($rExist->toAtlasPerturbSummary()['assurance']['level_c_results_truncated']);

        // Complete-result-set required (requireCompleteResultSet: true): triggers HoldExplorationLimits!
        $reqAllPaths = new TraversalRequirement('req.all_paths', 'Need all shortest paths', new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:A::d'), TraversalDirection::Forward, [RelationType::Calls], requireCompleteResultSet: true);
        $rNeedAll = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$resTruncTrav], traversalRequirements: [$reqAllPaths]));
        self::assertSame(DiagnosisStatus::HoldExplorationLimits, $rNeedAll->status);
        self::assertTrue($rNeedAll->assurance->resultsTruncated);
    }

    /**
     * CE-G3-R2-02a & 02b:
     * - Unreferenced/other-condition KIND_VERIFICATION_RECORD and failed verification records NEVER produce Resolved.
     * - Directly cited passing verification record DOES produce Resolved (positive control).
     * - Carry-forward reverification rejects inapplicable/self/cyclic/unlinked reverifiers, and accepts valid explicitly linked reverifier!
     */
    public function test_ce_r2_02_scoped_resolution_verification_and_two_pass_carry_forward(): void
    {
        $f = $this->buildDiamondFixture();
        $snap = $f['snap'];
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');

        $evAns = new DiagnosisEvidence('ev.ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Approved', $snap);
        $evOtherCondVer = new DiagnosisEvidence('ev.other', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'For c.other only', $snap, applicableConditionIds: ['c.other']);
        $life = new DiagnosisLifecycleState(answerReceived: true, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true);

        // 02a negative: unreferenced other-condition verification record MUST NOT produce Resolved!
        $rOtherCond = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [new ConditionFact('c.res', 'Res', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans'])],
            evidences: [$evAns, $evOtherCondVer],
            lifecycle: $life,
            requiredResolutionConditionIds: ['c.res'],
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $rOtherCond->status);
        self::assertContains('resolution_blocked_missing_current_snapshot_verification_record_on_resolution_condition', $rOtherCond->evidenceGaps);

        // 02a negative: failed verification outcome directly cited on c.res MUST NOT produce Resolved!
        $evFailedVer = new DiagnosisEvidence('ev.fail', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Tests failed', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED);
        $rFailedVer = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [new ConditionFact('c.res', 'Res', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.fail'])],
            evidences: [$evAns, $evFailedVer],
            lifecycle: $life,
            requiredResolutionConditionIds: ['c.res'],
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $rFailedVer->status);
        self::assertContains('resolution_blocked_non_passing_verification_record:ev.fail', $rFailedVer->evidenceGaps);

        // 02a positive: directly cited passing verification record DOES produce Resolved!
        $evPassVer = new DiagnosisEvidence('ev.pass', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Tests passed', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);
        $rPassVer = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [new ConditionFact('c.res', 'Res', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.pass'])],
            evidences: [$evAns, $evPassVer],
            lifecycle: $life,
            requiredResolutionConditionIds: ['c.res'],
        ));
        self::assertSame(DiagnosisStatus::Resolved, $rPassVer->status);

        // 02b negative: inapplicable reverifier on X::n + self-ref + mutual cycle are ALL rejected!
        $evRevX = new DiagnosisEvidence('ev.rev_x', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'On X', $snap, new SourceRange($snap, 'app/X.php', 3, 3, $f['hashX']), targetNodeId: 'method:X::n', reverifiedEvidenceId: 'ev.old_x');
        $evOldX = new DiagnosisEvidence('ev.old_x', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Old obs', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_x');
        $evSelf = new DiagnosisEvidence('ev.self', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Self ref', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.self', reverifiedEvidenceId: 'ev.self');
        $evCycA = new DiagnosisEvidence('ev.cyc_a', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Cyc A', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.cyc_b', reverifiedEvidenceId: 'ev.cyc_b');
        $evCycB = new DiagnosisEvidence('ev.cyc_b', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Cyc B', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.cyc_a', reverifiedEvidenceId: 'ev.cyc_a');

        $rBadCarry = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [new ConditionFact('c.carry', 'Carry', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_x', 'ev.self', 'ev.cyc_a'])],
            evidences: [$evRevX, $evOldX, $evSelf, $evCycA, $evCycB],
        ));
        self::assertNotSame(DiagnosisStatus::DeficiencyConfirmed, $rBadCarry->status);
        self::assertSame(ConditionEvaluationState::Unknown, $rBadCarry->evaluatedConditions[0]->evaluatedState);

        // 02b positive: valid applicable current-snapshot passing reverifier explicitly linked to ev.old_ok IS accepted!
        $evRevOk = new DiagnosisEvidence('ev.rev_ok', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Reverified old obs on current snap', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: 'ev.old_ok');
        $evOldOk = new DiagnosisEvidence('ev.old_ok', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Prior observation still holds', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_ok');
        $rGoodCarry = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [new ConditionFact('c.carry_ok', 'Carry verified', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_ok'])],
            evidences: [$evRevOk, $evOldOk],
        ));
        self::assertSame(DiagnosisStatus::DeficiencyConfirmed, $rGoodCarry->status);
        self::assertSame(ConditionEvaluationState::Unsatisfied, $rGoodCarry->evaluatedConditions[0]->evaluatedState);
    }

    /**
     * CE-G3-R2-03 & CE-G3-R2-04a/04b & OBS-G3-R2-01:
     * - OtherUnidentified rejects required/refuting conditions; neutral OtherUnidentified & duplicates preserve invariants.
     * - requireCoverageForResolution=true blocks truncated coverage, unverified raw CoverageReport, and unverified target hash.
     * - DiagnosisTarget structureRef vs focusLocation file/range mismatch rejected as InvalidInput; valid exact & enclosing accepted!
     */
    public function test_ce_r2_03_open_world_sentinel_and_ce_r2_04_coverage_and_target_location_reconciliation(): void
    {
        $f = $this->buildDiamondFixture();
        $snap = $f['snap'];
        $diagnoser = new StructuralDeficiencyDiagnoser;

        // 03: Refuting/required conditions on OtherUnidentified rejected!
        $rejected = false;
        try {
            new DiagnosticHypothesis('h.bad_other', HypothesisKind::OtherUnidentified, 'Bad', [], ['c.sat']);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        self::assertTrue($rejected);

        // 03 positive: Duplicate neutral OtherUnidentified preserves SingleCandidateOpenWorld without altering survivingKnownHypothesisIds!
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');
        $ev1 = new DiagnosisEvidence('ev.1', DiagnosisEvidence::KIND_SPECIFICATION, 'Spec', $snap);
        $rDupOpen = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [new ConditionFact('c.sat', 'Sat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.1'])],
            evidences: [$ev1],
            hypotheses: [
                new DiagnosticHypothesis('h.fixed', HypothesisKind::ConfirmedFixedValue, 'Fixed', ['c.sat']),
                new DiagnosticHypothesis('h.o1', HypothesisKind::OtherUnidentified, 'Open 1'),
                new DiagnosticHypothesis('h.o2', HypothesisKind::OtherUnidentified, 'Open 2'),
            ],
        ));
        self::assertSame(DiagnosisStatus::SingleCandidateOpenWorld, $rDupOpen->status);
        self::assertSame(['h.fixed'], $rDupOpen->survivingKnownHypothesisIds);
        self::assertTrue($rDupOpen->toAtlasPerturbSummary()['open_world_sentinel_protected']);
        self::assertSame('single_condition_counterfactual_only_does_not_preclude_multi_condition_joint_discrimination', $rDupOpen->toAtlasPerturbSummary()['discriminating_analysis_scope']);

        // 04a: Truncated coverage, unverified raw CoverageReport, and unverified target hash ALL block Resolved under requireCoverageForResolution=true!
        $evVer = new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Verified', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);
        $cond = new ConditionFact('c.res', 'Res', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.1', 'ev.ver']);
        $life = new DiagnosisLifecycleState(answerReceived: true, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true);

        // (i) Unverified raw CoverageReport (verificationReport=null): CompleteForDeclaredScope -> unestablished; Partial -> unverified!
        $rUnverComplete = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], null, $f['coverage'], null, conditions: [$cond], evidences: [$ev1, $evVer], lifecycle: $life, requiredResolutionConditionIds: ['c.res'], requireCoverageForResolution: true));
        self::assertNotSame(DiagnosisStatus::Resolved, $rUnverComplete->status);
        self::assertContains('resolution_blocked_required_coverage_unestablished_or_failed', $rUnverComplete->evidenceGaps);

        $rawPartialCov = new CoverageReport($snap, CoverageClaim::Partial, [new FileCoverageRecord($snap, 'app/A.php', $f['hashA'], FileAnalysisStatus::Parsed), new FileCoverageRecord($snap, 'app/X.php', $f['hashX'], FileAnalysisStatus::Parsed)], [new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope), new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Partial, 1, false)], 1, false);
        $rUnverPartial = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], null, $rawPartialCov, null, conditions: [$cond], evidences: [$ev1, $evVer], lifecycle: $life, requiredResolutionConditionIds: ['c.res'], requireCoverageForResolution: true));
        self::assertNotSame(DiagnosisStatus::Resolved, $rUnverPartial->status);
        self::assertContains('resolution_blocked_required_coverage_unverified', $rUnverPartial->evidenceGaps);

        // (ii) Truncated coverage (even with GraphVerificationReport!)
        $truncCov = new CoverageReport($snap, CoverageClaim::Partial, [new FileCoverageRecord($snap, 'app/A.php', $f['hashA'], FileAnalysisStatus::Parsed), new FileCoverageRecord($snap, 'app/X.php', $f['hashX'], FileAnalysisStatus::Parsed)], [new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope), new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Partial, 1, true)], 1, true);
        $truncRep = (new GraphScopeValidator)->validate($f['graph'], $f['manifest'], $truncCov);
        $rTruncCov = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $truncRep, $truncCov, $f['manifest'], conditions: [$cond], evidences: [$ev1, $evVer], lifecycle: $life, requiredResolutionConditionIds: ['c.res'], requireCoverageForResolution: true));
        self::assertNotSame(DiagnosisStatus::Resolved, $rTruncCov->status);
        self::assertContains('resolution_blocked_source_extraction_truncated', $rTruncCov->evidenceGaps);
        self::assertTrue($rTruncCov->assurance->sourceAnalysisTruncated);

        // (iii) Unverified target focusLocation contentSha256=null
        $noHashTarget = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 3, 3, null), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'No hash');
        $rNoHash = $diagnoser->diagnose(new DiagnosisInput($noHashTarget, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], conditions: [$cond], evidences: [$ev1, $evVer], lifecycle: $life, requiredResolutionConditionIds: ['c.res'], requireCoverageForResolution: true));
        self::assertNotSame(DiagnosisStatus::Resolved, $rNoHash->status);
        self::assertContains('resolution_blocked_target_location_hash_unverified', $rNoHash->evidenceGaps);

        // 04b: structureRef vs focusLocation mismatch (wrong file & outside line range) -> InvalidInput!
        $wrongFileTarget = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/X.php', 3, 3, $f['hashX']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'Wrong file');
        $rWrongFile = $diagnoser->diagnose(new DiagnosisInput($wrongFileTarget, $f['graph'], $f['report'], $f['coverage'], $f['manifest']));
        self::assertSame(DiagnosisStatus::InvalidInput, $rWrongFile->status);
        self::assertSame('target_location_node_file_mismatch', $rWrongFile->diagnostics[0]->code);

        $outsideLineTarget = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 6, 6, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'Outside method line range');
        $rOutside = $diagnoser->diagnose(new DiagnosisInput($outsideLineTarget, $f['graph'], $f['report'], $f['coverage'], $f['manifest']));
        self::assertSame(DiagnosisStatus::InvalidInput, $rOutside->status);
        self::assertSame('target_location_outside_node_range', $rOutside->diagnostics[0]->code);

        // 04b positive: Enclosing class node (lines 2-7) with inner line 3 IS valid!
        $enclosingOk = new DiagnosisTarget($snap, new StructureRef($snap, 'class:A'), new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED, 'Enclosing class valid');
        $rEnclOk = $diagnoser->diagnose(new DiagnosisInput($enclosingOk, $f['graph'], $f['report'], $f['coverage'], $f['manifest']));
        self::assertTrue($rEnclOk->binding->subjectValid);
    }
}
