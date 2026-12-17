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
use App\MosaicCode\Diagnosis\HypothesisEvaluationStatus;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
use App\MosaicCode\Diagnosis\TraversalRequirement;
use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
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
 * Comprehensive G3-P01-F3 remediation & 4-axis invariant verification test suite
 * covering CE-G3-R3-01..04 (Probes 1a/1b/1c, 2a/2b, 3a/3b, 4a/4b), INV-F3-01..07,
 * positive controls, and an independent 54-cell 4-axis finite comparison matrix.
 */
final class SdaDiagnosisF3RemediationTest extends TestCase
{
    /**
     * @return array{
     *   snap: SnapshotId,
     *   graph: GraphResult,
     *   manifest: AnalysisTargetManifest,
     *   coverage: CoverageReport,
     *   report: GraphVerificationReport,
     *   hashA: string,
     *   hashX: string,
     *   rawA: string,
     *   rawX: string
     * }
     */
    private function buildDiamondFixture(): array
    {
        $snap = new SnapshotId('f3-proj', 'imp-1', 'run-1', 'rev-1', 'app');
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

        return compact('snap', 'graph', 'manifest', 'coverage', 'report', 'hashA', 'hashX', 'rawA', 'rawX');
    }

    /**
     * CE-G3-R3-01 (Section 4 / INV-F3-02): Reverified carry-forward effective condition scope
     * is strictly the intersection of old evidence scope and reverification record scope.
     */
    public function test_ce_r3_01_carry_forward_effective_condition_scope_intersection_matrix(): void
    {
        $f = $this->buildDiamondFixture();
        $snap = $f['snap'];
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');

        // 1a (Probe 1a): Old unrestricted [] + rev restricted ['c.other'] -> blocked on c.target, ALLOWED on c.other!
        $evRevOther = new DiagnosisEvidence('ev.rev_other', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Reverified ONLY for c.other', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), applicableConditionIds: ['c.other'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: 'ev.old_unscoped');
        $evOldUnscoped = new DiagnosisEvidence('ev.old_unscoped', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Old unscoped obs', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_other');

        $r1aTarget = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], conditions: [new ConditionFact('c.target', 'Unrelated target', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_unscoped'])], evidences: [$evRevOther, $evOldUnscoped]));
        self::assertNotSame(DiagnosisStatus::DeficiencyConfirmed, $r1aTarget->status);
        self::assertSame(ConditionEvaluationState::Unknown, $r1aTarget->evaluatedConditions[0]->evaluatedState);
        // Non-destructive: original DTO remains []
        self::assertSame([], $evOldUnscoped->applicableConditionIds);

        $r1aOther = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], conditions: [new ConditionFact('c.other', 'Reverified cond', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_unscoped'])], evidences: [$evRevOther, $evOldUnscoped]));
        self::assertSame(DiagnosisStatus::DeficiencyConfirmed, $r1aOther->status);
        self::assertSame(ConditionEvaluationState::Unsatisfied, $r1aOther->evaluatedConditions[0]->evaluatedState);

        // 1b (Probe 1b): Old multi ['c.other', 'c.target'] + rev single ['c.other'] -> blocked on c.target, ALLOWED on c.other!
        $evRevSingle = new DiagnosisEvidence('ev.rev_single', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Reverified ONLY c.other', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), applicableConditionIds: ['c.other'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: 'ev.old_multi');
        $evOldMulti = new DiagnosisEvidence('ev.old_multi', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Old multi', null, applicableConditionIds: ['c.other', 'c.target'], crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_single');

        $r1b = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], conditions: [
            new ConditionFact('c.other', 'Other', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_multi']),
            new ConditionFact('c.target', 'Target', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_multi']),
        ], evidences: [$evRevSingle, $evOldMulti]));
        $ecById = [];
        foreach ($r1b->evaluatedConditions as $ec) {
            $ecById[$ec->condition->id] = $ec;
        }
        self::assertSame(ConditionEvaluationState::Unsatisfied, $ecById['c.other']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $ecById['c.target']->evaluatedState);

        // 1c (Probe 1c): Old answer [] reverified ONLY for ['c.other'] CANNOT satisfy c.res -> Resolved blocked!
        $evRevResOther = new DiagnosisEvidence('ev.rev_res_other', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Reverified only c.other', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), applicableConditionIds: ['c.other'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: 'ev.old_ans');
        $evOldAns = new DiagnosisEvidence('ev.old_ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Old answer', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_res_other');
        $evPassRes = new DiagnosisEvidence('ev.pass_res', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Fix verified', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), applicableConditionIds: ['c.res'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);
        $r1c = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [new ConditionFact('c.res', 'Res', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.old_ans', 'ev.pass_res'])],
            evidences: [$evRevResOther, $evOldAns, $evPassRes],
            lifecycle: new DiagnosisLifecycleState(answerReceived: true, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['c.res'],
        ));
        self::assertNotContains('ev.old_ans', $r1c->evaluatedConditions[0]->applicableSupportingEvidenceIds);
        self::assertContains('ev.old_ans', $r1c->evaluatedConditions[0]->inapplicableEvidenceIds);

        // Partial overlap ['c.a', 'c.b'] ∩ ['c.b', 'c.c'] = ['c.b'] ONLY
        $evRevBC = new DiagnosisEvidence('ev.rev_bc', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Rev bc', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), applicableConditionIds: ['c.b', 'c.c'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: 'ev.old_ab');
        $evOldAB = new DiagnosisEvidence('ev.old_ab', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Old ab', null, applicableConditionIds: ['c.a', 'c.b'], crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_bc');
        $rOverlap = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], conditions: [
            new ConditionFact('c.a', 'A', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_ab']),
            new ConditionFact('c.b', 'B', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_ab']),
            new ConditionFact('c.c', 'C', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_ab']),
        ], evidences: [$evRevBC, $evOldAB]));
        $ov = [];
        foreach ($rOverlap->evaluatedConditions as $ec) {
            $ov[$ec->condition->id] = $ec->evaluatedState;
        }
        self::assertSame(ConditionEvaluationState::Unknown, $ov['c.a']);
        self::assertSame(ConditionEvaluationState::Unsatisfied, $ov['c.b']);
        self::assertSame(ConditionEvaluationState::Unknown, $ov['c.c']);

        // Disjoint ['c.a'] ∩ ['c.b'] = ∅ -> NOT reactivated (never treated as unrestricted!)
        $evRevB = new DiagnosisEvidence('ev.rev_b', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Rev b', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), applicableConditionIds: ['c.b'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: 'ev.old_a');
        $evOldA = new DiagnosisEvidence('ev.old_a', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Old a', null, applicableConditionIds: ['c.a'], crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_b');
        $rDisjoint = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], conditions: [new ConditionFact('c.a', 'A', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_a'])], evidences: [$evRevB, $evOldA]));
        self::assertSame(ConditionEvaluationState::Unknown, $rDisjoint->evaluatedConditions[0]->evaluatedState);
        self::assertContains('evidence_inapplicable:ev.old_a:carry_forward_reverification_condition_scope_mismatch', $rDisjoint->evidenceGaps);

        // Old restricted ['c.a'] + rev unrestricted [] -> effective ['c.a'] ONLY
        $evRevUnr = new DiagnosisEvidence('ev.rev_unr', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Rev unrestricted', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: 'ev.old_only_a');
        $evOldOnlyA = new DiagnosisEvidence('ev.old_only_a', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Old only a', null, applicableConditionIds: ['c.a'], crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_unr');
        $rRevUnr = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], conditions: [
            new ConditionFact('c.a', 'A', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_only_a']),
            new ConditionFact('c.b', 'B', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_only_a']),
        ], evidences: [$evRevUnr, $evOldOnlyA]));
        $ru = [];
        foreach ($rRevUnr->evaluatedConditions as $ec) {
            $ru[$ec->condition->id] = $ec->evaluatedState;
        }
        self::assertSame(ConditionEvaluationState::Unsatisfied, $ru['c.a']);
        self::assertSame(ConditionEvaluationState::Unknown, $ru['c.b']);

        // Multiple reverification records: conflicting failed reverifier targeting same old evidence blocks carry-forward!
        $evRevConflictFail = new DiagnosisEvidence('ev.rev_fail_dup', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Failed duplicate rev', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, reverifiedEvidenceId: 'ev.old_only_a');
        $rConflictRev = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], conditions: [new ConditionFact('c.a', 'A', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.old_only_a'])], evidences: [$evRevUnr, $evRevConflictFail, $evOldOnlyA]));
        self::assertSame(ConditionEvaluationState::Unknown, $rConflictRev->evaluatedConditions[0]->evaluatedState);
        self::assertContains('evidence_inapplicable:ev.old_only_a:carry_forward_reverification_conflicting_failed_record', $rConflictRev->evidenceGaps);
    }

    /**
     * CE-G3-R3-02 (Section 5 / INV-F3-04): Under requireCoverageForResolution=true,
     * Partial with Unanalyzed or Partial relations NEVER produces Resolved, while verified
     * DeclaredScopeCovered (including with unrelated excluded files) DOES produce Resolved.
     */
    public function test_ce_r3_02_required_coverage_for_resolution_blocks_partial_and_out_of_scope_relations(): void
    {
        $f = $this->buildDiamondFixture();
        $snap = $f['snap'];
        $explorer = new GraphExplorer;
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');

        $evAns = new DiagnosisEvidence('ev.ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Approved', $snap);
        $evVer = new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Verified', $snap, new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);
        $cond = new ConditionFact('c.res', 'Relation verified', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.ver']);
        $life = new DiagnosisLifecycleState(answerReceived: true, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true);

        // Probe 2a: Partial + Calls=Unanalyzed (no traversal attached) -> BLOCKED!
        $covCallsUnan = new CoverageReport($snap, CoverageClaim::Partial, $f['coverage']->fileRecords, [
            new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
            new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Unanalyzed),
        ]);
        $repCallsUnan = (new GraphScopeValidator)->validate($f['graph'], $f['manifest'], $covCallsUnan);
        $r2a = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $repCallsUnan, $covCallsUnan, $f['manifest'], conditions: [$cond], evidences: [$evAns, $evVer], lifecycle: $life, requiredResolutionConditionIds: ['c.res'], requireCoverageForResolution: true));
        self::assertNotSame(DiagnosisStatus::Resolved, $r2a->status);
        self::assertContains('resolution_blocked_required_coverage_partial_or_incomplete', $r2a->evidenceGaps);
        self::assertContains('resolution_blocked_relation_coverage_incomplete:Calls=unanalyzed', $r2a->evidenceGaps);

        // Probe 2b: Partial + Calls=Partial (unresolvedReferenceCount=3) WITH applicable Calls traversal -> BLOCKED!
        $covCallsPartial = new CoverageReport($snap, CoverageClaim::Partial, $f['coverage']->fileRecords, [
            new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
            new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Partial, 3, false),
        ], 3, false);
        $repCallsPartial = (new GraphScopeValidator)->validate($f['graph'], $f['manifest'], $covCallsPartial);
        $travPartial = $explorer->explore(new TraversalInput($f['graph'], $repCallsPartial, $covCallsPartial, $f['manifest']), TraversalQuery::forwardReachability(new StructureRef($snap, 'method:A::m'), [RelationType::Calls]));
        $r2b = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $repCallsPartial, $covCallsPartial, $f['manifest'], [$travPartial], conditions: [$cond], evidences: [$evAns, $evVer], lifecycle: $life, requiredResolutionConditionIds: ['c.res'], requireCoverageForResolution: true));
        self::assertNotSame(DiagnosisStatus::Resolved, $r2b->status);
        self::assertContains('resolution_blocked_required_coverage_partial_or_incomplete', $r2b->evidenceGaps);

        // DeclaredScopeCovered but required relation Calls is OutOfDeclaredScope -> BLOCKED!
        $graphContainsOnly = new GraphResult($snap, $f['graph']->nodes, [$f['graph']->edges[0]], AnalysisCoverage::Unestablished);
        $manContainsOnly = new AnalysisTargetManifest($snap, $f['manifest']->files, [StructureType::ClassDefinition, StructureType::Method], [RelationType::Contains]);
        $covContainsOnly = new CoverageReport($snap, CoverageClaim::CompleteForDeclaredScope, $f['coverage']->fileRecords, [new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope)]);
        $repContainsOnly = (new GraphScopeValidator)->validate($graphContainsOnly, $manContainsOnly, $covContainsOnly);
        $travOutScope = $explorer->explore(new TraversalInput($graphContainsOnly, $repContainsOnly, $covContainsOnly, $manContainsOnly), TraversalQuery::forwardReachability(new StructureRef($snap, 'method:A::m'), [RelationType::Calls]));
        $reqCalls = new TraversalRequirement('req.calls', 'Need Calls', new StructureRef($snap, 'method:A::m'), null, TraversalDirection::Forward, [RelationType::Calls]);
        $rOutScope = $diagnoser->diagnose(new DiagnosisInput($targetA, $graphContainsOnly, $repContainsOnly, $covContainsOnly, $manContainsOnly, [$travOutScope], conditions: [$cond], evidences: [$evAns, $evVer], lifecycle: $life, requiredResolutionConditionIds: ['c.res'], requireCoverageForResolution: true, traversalRequirements: [$reqCalls]));
        self::assertSame(DiagnosisStatus::HoldCoverage, $rOutScope->status);
        self::assertNotSame(DiagnosisStatus::Resolved, $rOutScope->status);

        // Positive control: Verified DeclaredScopeCovered with unrelated excluded file -> Resolved!
        $rawUnrel = "<?php\n";
        $manUnrel = new AnalysisTargetManifest($snap, [
            ...$f['manifest']->files,
            ManifestFileEntry::fromRawContent($snap, 'app/Unrelated.php', $rawUnrel, TargetScopeStatus::ExcludedOutOfScope, 'excluded'),
        ], [StructureType::ClassDefinition, StructureType::Method], [RelationType::Contains, RelationType::Calls]);
        $covUnrel = new CoverageReport($snap, CoverageClaim::CompleteForDeclaredScope, [
            ...$f['coverage']->fileRecords,
            new FileCoverageRecord($snap, 'app/Unrelated.php', hash('sha256', $rawUnrel), FileAnalysisStatus::Excluded, 'excluded'),
        ], $f['coverage']->relationRecords);
        $repUnrel = (new GraphScopeValidator)->validate($f['graph'], $manUnrel, $covUnrel);
        $rPos = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $repUnrel, $covUnrel, $manUnrel, conditions: [$cond], evidences: [$evAns, $evVer], lifecycle: $life, requiredResolutionConditionIds: ['c.res'], requireCoverageForResolution: true));
        self::assertSame(DiagnosisStatus::Resolved, $rPos->status);
    }

    /**
     * CE-G3-R3-03 (Section 6 / INV-F3-05): Strictly separates Wayfarer execution (A),
     * full returned results (B), SDA requirement satisfaction (C), and overall status (D),
     * including maxResults=0 and maxResults=1.
     */
    public function test_ce_r3_03_exploration_execution_vs_full_results_vs_requirement_satisfaction(): void
    {
        $f = $this->buildDiamondFixture();
        $snap = $f['snap'];
        $explorer = new GraphExplorer;
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');

        $reqAll = new TraversalRequirement('req.all', 'All shortest paths', new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:A::d'), TraversalDirection::Forward, [RelationType::Calls], requireCompleteResultSet: true);
        $reqExist = new TraversalRequirement('req.exist', 'Existence only', new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:A::d'), TraversalDirection::Forward, [RelationType::Calls], requireCompleteResultSet: false);

        // Full retrieval (maxResults=500) -> A=completed, B=true, C=true
        $travFull = $explorer->explore(new TraversalInput($f['graph'], $f['report'], $f['coverage'], $f['manifest']), TraversalQuery::shortestPath(new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:A::d'), TraversalDirection::Forward, [RelationType::Calls]));
        $rFull = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$travFull], traversalRequirements: [$reqAll]));
        self::assertNotSame(DiagnosisStatus::HoldExplorationLimits, $rFull->status);
        self::assertSame(DiagnosisAssurance::EXPLORATION_COMPLETED, $rFull->assurance->explorationStatus);
        self::assertTrue($rFull->assurance->allReturnedResultsComplete);
        self::assertFalse($rFull->assurance->resultsTruncated);
        self::assertTrue($rFull->assurance->explorationRequirementsSatisfied);
        self::assertTrue($rFull->assurance->explorationCompletedWithinDeclaredContract);

        // Probe 3a: maxResults=1 + requireCompleteResultSet=true -> HoldExplorationLimits AND C=false (NO contradiction!)
        $trav1 = $explorer->explore(new TraversalInput($f['graph'], $f['report'], $f['coverage'], $f['manifest']), TraversalQuery::shortestPath(new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:A::d'), TraversalDirection::Forward, [RelationType::Calls], new TraversalLimits(maxResults: 1)));
        $r3a = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$trav1], traversalRequirements: [$reqAll]));
        self::assertSame(DiagnosisStatus::HoldExplorationLimits, $r3a->status);
        self::assertSame(DiagnosisAssurance::EXPLORATION_COMPLETED, $r3a->assurance->explorationStatus);
        self::assertFalse($r3a->assurance->allReturnedResultsComplete);
        self::assertTrue($r3a->assurance->resultsTruncated);
        self::assertFalse($r3a->assurance->explorationRequirementsSatisfied);
        self::assertFalse($r3a->assurance->explorationCompletedWithinDeclaredContract);
        $proj3a = $r3a->toAtlasPerturbSummary()['assurance'];
        self::assertFalse($proj3a['level_c_all_returned_results_complete']);
        self::assertFalse($proj3a['level_c_exploration_requirements_satisfied']);
        self::assertFalse($proj3a['level_c_exploration_completed_within_declared_contract']);

        // Probe 3b: maxResults=0 (returnedResultCount=0, outcome=Found, observedShortestDistance=2, lowerBound=2)
        $trav0 = $explorer->explore(new TraversalInput($f['graph'], $f['report'], $f['coverage'], $f['manifest']), TraversalQuery::shortestPath(new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:A::d'), TraversalDirection::Forward, [RelationType::Calls], new TraversalLimits(maxResults: 0)));
        self::assertSame(TraversalOutcome::Found, $trav0->outcome);
        self::assertSame(0, $trav0->limitsReport->returnedResultCount);

        // Existence-only (requireCompleteResultSet=false): Wayfarer confirmed outcome+distance+lowerBound -> C=true, B=false, NOT HoldExplorationLimits!
        $r3bExist = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$trav0], traversalRequirements: [$reqExist]));
        self::assertNotSame(DiagnosisStatus::HoldExplorationLimits, $r3bExist->status);
        self::assertSame(DiagnosisAssurance::EXPLORATION_COMPLETED, $r3bExist->assurance->explorationStatus);
        self::assertFalse($r3bExist->assurance->allReturnedResultsComplete);
        self::assertTrue($r3bExist->assurance->resultsTruncated);
        self::assertTrue($r3bExist->assurance->explorationRequirementsSatisfied);

        // Complete result set required (requireCompleteResultSet=true) on maxResults=0 -> HoldExplorationLimits AND C=false!
        $r3bAll = $diagnoser->diagnose(new DiagnosisInput($targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'], [$trav0], traversalRequirements: [$reqAll]));
        self::assertSame(DiagnosisStatus::HoldExplorationLimits, $r3bAll->status);
        self::assertFalse($r3bAll->assurance->allReturnedResultsComplete);
        self::assertFalse($r3bAll->assurance->explorationRequirementsSatisfied);
        self::assertFalse($r3bAll->assurance->explorationCompletedWithinDeclaredContract);
    }

    /**
     * CE-G3-R3-04 (Section 7 / INV-F3-03): Explicit verification outcomes across Stage 3 & Stage 5;
     * abolishes null->passed default, blocks failed records from supporting SAT/Supported,
     * and allows properly scoped failed records as contradicting evidence without affecting unrelated conditions.
     */
    public function test_ce_r3_04_strict_verification_outcomes_in_stage3_and_resolution_gate(): void
    {
        $f = $this->buildDiamondFixture();
        $snap = $f['snap'];
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');
        $locA = new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']);
        $life = new DiagnosisLifecycleState(answerReceived: true, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true);

        // All 5 outcomes + contradictory field vs attribute
        $evPassed = new DiagnosisEvidence('ev.passed', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Passed', $snap, $locA, verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);
        $evFailed = new DiagnosisEvidence('ev.failed', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Failed', $snap, $locA, verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED);
        $evInconclusive = new DiagnosisEvidence('ev.inc', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Inconclusive', $snap, $locA, verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_INCONCLUSIVE);
        $evNotExec = new DiagnosisEvidence('ev.notexec', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Not executed', $snap, $locA, verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_NOT_EXECUTED);
        $evUnknown = new DiagnosisEvidence('ev.unk', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Unknown', $snap, $locA, verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_UNKNOWN);
        $evNull = new DiagnosisEvidence('ev.null', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Arbitrary note with null outcome', $snap, $locA);
        $evContradictMeta = new DiagnosisEvidence('ev.clash', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Clashing metadata', $snap, $locA, attributes: ['verification_outcome' => 'failed'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);

        self::assertTrue($evPassed->isPassingVerificationRecord());
        self::assertTrue($evFailed->isFailingVerificationRecord());
        foreach ([$evFailed, $evInconclusive, $evNotExec, $evUnknown, $evNull, $evContradictMeta] as $nonPass) {
            self::assertFalse($nonPass->isPassingVerificationRecord(), "Expected non-passing for {$nonPass->id}");
        }
        self::assertSame(DiagnosisEvidence::VERIFICATION_OUTCOME_INCONCLUSIVE, $evContradictMeta->resolveVerificationOutcome());

        // Probe 4a: Failed verification record cited as supportingEvidenceIds -> Stage 3 Conflict (NEVER SAT, NEVER Supported!)
        $r4a = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [new ConditionFact('c.sat', 'Fix check', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.failed'])],
            evidences: [$evFailed],
            hypotheses: [new DiagnosticHypothesis('h.fixed', HypothesisKind::ConfirmedFixedValue, 'Fixed', ['c.sat'])],
        ));
        self::assertSame(ConditionEvaluationState::Conflict, $r4a->evaluatedConditions[0]->evaluatedState);
        self::assertSame([], $r4a->knownConditions);
        self::assertSame(HypothesisEvaluationStatus::Conflicted, $r4a->evaluatedHypotheses[0]->status);
        self::assertSame(DiagnosisStatus::Conflict, $r4a->status);

        // Probe 4b: Bare KIND_VERIFICATION_RECORD with null outcome (and inconclusive/not_executed/unknown/clash) NEVER reaches SAT or Resolved!
        foreach ([$evNull, $evInconclusive, $evNotExec, $evUnknown, $evContradictMeta] as $nonPass) {
            $rNonPass = $diagnoser->diagnose(new DiagnosisInput(
                $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
                conditions: [new ConditionFact('c.res', 'Res', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, [$nonPass->id])],
                evidences: [$nonPass],
                lifecycle: $life,
                requiredResolutionConditionIds: ['c.res'],
            ));
            self::assertSame(ConditionEvaluationState::Unknown, $rNonPass->evaluatedConditions[0]->evaluatedState, "Expected Unknown for {$nonPass->id}");
            self::assertNotSame(DiagnosisStatus::Resolved, $rNonPass->status, "Expected non-Resolved for {$nonPass->id}");
            self::assertContains("resolution_blocked_non_passing_verification_record:{$nonPass->id}", $rNonPass->evidenceGaps);
        }

        // Scoped failed verification record in contradictingEvidenceIds legitimately proves UNSAT on its condition, NEVER on an unrelated condition!
        $evFailedScoped = new DiagnosisEvidence('ev.fail_scoped', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Failed check for c.target', $snap, $locA, applicableConditionIds: ['c.target'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED);
        $rFailRefute = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [
                new ConditionFact('c.target', 'Target cond', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.fail_scoped']),
                new ConditionFact('c.unrelated', 'Unrelated cond', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.fail_scoped']),
            ],
            evidences: [$evFailedScoped],
        ));
        $byC = [];
        foreach ($rFailRefute->evaluatedConditions as $ec) {
            $byC[$ec->condition->id] = $ec->evaluatedState;
        }
        self::assertSame(ConditionEvaluationState::Unsatisfied, $byC['c.target']);
        self::assertSame(ConditionEvaluationState::Unknown, $byC['c.unrelated']);
        self::assertSame(DiagnosisStatus::DeficiencyConfirmed, $rFailRefute->status);

        // Positive control: explicit verificationOutcome='passed' reaches SAT and Resolved!
        $rPass = $diagnoser->diagnose(new DiagnosisInput(
            $targetA, $f['graph'], $f['report'], $f['coverage'], $f['manifest'],
            conditions: [new ConditionFact('c.res', 'Res', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.passed'])],
            evidences: [$evPassed],
            lifecycle: $life,
            requiredResolutionConditionIds: ['c.res'],
            requireCoverageForResolution: true,
        ));
        self::assertSame(DiagnosisStatus::Resolved, $rPass->status);
    }

    /**
     * Section 9: Independent 54-cell (3x3x3x2) 4-axis finite comparison matrix derived directly
     * from INV-F3-01..07 (never generating expected outputs from implementation functions!).
     */
    public function test_section9_independent_4_axis_invariant_finite_comparison_matrix(): void
    {
        $f = $this->buildDiamondFixture();
        $snap = $f['snap'];
        $explorer = new GraphExplorer;
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $targetA = new DiagnosisTarget($snap, new StructureRef($snap, 'method:A::m'), new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'A::m');
        $locA = new SourceRange($snap, 'app/A.php', 3, 3, $f['hashA']);
        $life = new DiagnosisLifecycleState(answerReceived: true, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true);

        // Prepare coverage axis fixtures
        $covPartialUnan = new CoverageReport($snap, CoverageClaim::Partial, $f['coverage']->fileRecords, [
            new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
            new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Unanalyzed),
        ]);
        $repPartialUnan = (new GraphScopeValidator)->validate($f['graph'], $f['manifest'], $covPartialUnan);

        $reqComplete = new TraversalRequirement('req.all', 'All paths', new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:A::d'), TraversalDirection::Forward, [RelationType::Calls], requireCompleteResultSet: true);
        $qFull = TraversalQuery::shortestPath(new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:A::d'), TraversalDirection::Forward, [RelationType::Calls]);
        $qTrunc = TraversalQuery::shortestPath(new StructureRef($snap, 'method:A::m'), new StructureRef($snap, 'method:A::d'), TraversalDirection::Forward, [RelationType::Calls], new TraversalLimits(maxResults: 1));

        $scopeModes = ['direct_in_scope', 'carry_forward_for_res', 'carry_forward_for_other'];
        $outcomeModes = ['passed', 'failed', 'unknown_null'];
        $coverageModes = ['declared_scope_covered', 'partial_unanalyzed', 'unverified_raw'];
        $explorationModes = ['satisfied_complete', 'truncated_violates_complete'];

        $resolvedCount = 0;
        $totalCells = 0;

        foreach ($scopeModes as $scopeMode) {
            foreach ($outcomeModes as $outcomeMode) {
                foreach ($coverageModes as $covMode) {
                    foreach ($explorationModes as $expMode) {
                        $totalCells++;

                        // Build coverage/report/manifest & matching traversal for this cell
                        [$rep, $cov, $man] = match ($covMode) {
                            'declared_scope_covered' => [$f['report'], $f['coverage'], $f['manifest']],
                            'partial_unanalyzed' => [$repPartialUnan, $covPartialUnan, $f['manifest']],
                            'unverified_raw' => [null, $f['coverage'], null],
                        };
                        $q = $expMode === 'satisfied_complete' ? $qFull : $qTrunc;
                        $trav = $explorer->explore(new TraversalInput($f['graph'], $rep, $cov, $man), $q);

                        // Build answer evidence (Axis 1 -> c.spec) + verification evidence (Axis 2 -> c.ver)
                        $evidences = [];
                        $ansId = 'ev.ans';
                        if ($scopeMode === 'direct_in_scope') {
                            $evidences[] = new DiagnosisEvidence($ansId, DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Direct answer', $snap, applicableConditionIds: ['c.spec']);
                        } elseif ($scopeMode === 'carry_forward_for_res') {
                            $evidences[] = new DiagnosisEvidence('ev.rev_ans', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Rev for c.spec', $snap, $locA, applicableConditionIds: ['c.spec'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: $ansId);
                            $evidences[] = new DiagnosisEvidence($ansId, DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Old answer', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_ans');
                        } else {
                            $evidences[] = new DiagnosisEvidence('ev.rev_ans', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Rev ONLY for c.other', $snap, $locA, applicableConditionIds: ['c.other'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: $ansId);
                            $evidences[] = new DiagnosisEvidence($ansId, DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Old answer', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_ans');
                        }

                        $verOutcome = match ($outcomeMode) {
                            'passed' => DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
                            'failed' => DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED,
                            'unknown_null' => null,
                        };
                        $evidences[] = new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Ver', $snap, $locA, applicableConditionIds: ['c.ver'], verificationOutcome: $verOutcome);

                        $res = $diagnoser->diagnose(new DiagnosisInput(
                            target: $targetA,
                            graph: $f['graph'],
                            verificationReport: $rep,
                            coverageReport: $cov,
                            manifest: $man,
                            traversalResults: [$trav],
                            conditions: [
                                new ConditionFact('c.spec', 'Spec', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, [$ansId]),
                                new ConditionFact('c.ver', 'Ver', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver']),
                            ],
                            evidences: $evidences,
                            lifecycle: $life,
                            requiredResolutionConditionIds: ['c.spec', 'c.ver'],
                            requireCoverageForResolution: true,
                            traversalRequirements: [$reqComplete],
                        ));

                        $cell = "{$scopeMode}|{$outcomeMode}|{$covMode}|{$expMode}";

                        // Independent invariant-derived expected outcome (INV-F3-01..07):
                        $shouldResolve = ($scopeMode !== 'carry_forward_for_other')
                            && ($outcomeMode === 'passed')
                            && ($covMode === 'declared_scope_covered')
                            && ($expMode === 'satisfied_complete');

                        if ($shouldResolve) {
                            $resolvedCount++;
                            self::assertSame(DiagnosisStatus::Resolved, $res->status, "Cell {$cell} MUST resolve");
                        } else {
                            self::assertNotSame(DiagnosisStatus::Resolved, $res->status, "Cell {$cell} MUST NOT resolve");
                        }

                        // INV-F3-03: Failed verification record in support ALWAYS triggers Conflict (highest epistemic priority after InvalidInput/TargetNotFound)
                        if ($outcomeMode === 'failed') {
                            self::assertSame(DiagnosisStatus::Conflict, $res->status, "Cell {$cell} failed ver MUST be Conflict");
                        } elseif ($expMode === 'truncated_violates_complete') {
                            // INV-F3-05: HoldExplorationLimits NEVER claims satisfied exploration contract
                            self::assertSame(DiagnosisStatus::HoldExplorationLimits, $res->status, "Cell {$cell} MUST HoldExplorationLimits");
                            self::assertFalse($res->assurance->explorationRequirementsSatisfied, "Cell {$cell} C must be false");
                            self::assertFalse($res->assurance->explorationCompletedWithinDeclaredContract, "Cell {$cell} contract must be false");
                        }

                        // INV-F3-02: carry_forward_for_other MUST NEVER appear in c.spec applicableSupportingEvidenceIds
                        if ($scopeMode === 'carry_forward_for_other') {
                            self::assertNotContains($ansId, $res->evaluatedConditions[0]->applicableSupportingEvidenceIds, "Cell {$cell} leaked carry-forward");
                        }

                        // INV-F3-07: Epistemic limits permanently false
                        self::assertFalse($res->assurance->realCodeIntentProven);
                        self::assertFalse($res->assurance->realCodeRelationCompletenessProven);
                        self::assertFalse($res->assurance->openWorldHypothesesExhaustive);
                    }
                }
            }
        }

        self::assertSame(54, $totalCells);
        self::assertSame(2, $resolvedCount);
    }

    /**
     * Conservative C4 contract narrowing check (Section 5 & 10):
     * C4 `fixed` has Partial PHP static extraction (11 unresolved references), so
     * `requireCoverageForResolution=true` conservatively blocks Resolved, whereas
     * `requireCoverageForResolution=false` with explicit passing verification record resolves `U_I`.
     */
    public function test_c4_fixed_conservative_partial_coverage_narrowing(): void
    {
        $extractor = new PhpProjectGraphExtractor;
        $baseRoot = dirname(__DIR__, 3);
        $snap = new SnapshotId('sample-reservation-app', 'sda-fixed', 'run-fixed', '53eb9cc83a57a3f02e2576c1f8accf26cf192f2b:fixed', 'samples/reservation-app/fixed');
        $fixed = $extractor->extractFromDirectory($baseRoot, 'samples/reservation-app/fixed', $snap);
        $hash = null;
        foreach ($fixed->manifest->files as $mf) {
            if ($mf->logicalPath === 'app/ReservationRules.php') {
                $hash = $mf->contentSha256;
                break;
            }
        }
        $target = new DiagnosisTarget($snap, new StructureRef($snap, 'class:Sample\\ReservationApp\\ReservationRules'), new SourceRange($snap, 'app/ReservationRules.php', 12, 12, $hash), DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED, 'C4 fixed Q-001', 'Q-001');
        $cond = new ConditionFact('cond.slot_15_confirmed', 'Confirmed 15 min', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.client.ans', 'ev.fix.ver']);
        $evs = [
            new DiagnosisEvidence('ev.client.ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Client confirmed 15-minute slots.', $snap),
            new DiagnosisEvidence('ev.fix.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Verified SLOT_MINUTES=15 at L12.', $snap, new SourceRange($snap, 'app/ReservationRules.php', 12, 12, $hash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED),
        ];
        $life = new DiagnosisLifecycleState(answerReceived: true, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true);
        $diagnoser = new StructuralDeficiencyDiagnoser;

        $rStrict = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult($target, $fixed, conditions: [$cond], evidences: [$evs[0], $evs[1]], lifecycle: $life, requiredResolutionConditionIds: ['cond.slot_15_confirmed'], requireCoverageForResolution: true));
        self::assertNotSame(DiagnosisStatus::Resolved, $rStrict->status);
        self::assertContains('resolution_blocked_required_coverage_partial_or_incomplete', $rStrict->evidenceGaps);

        $rExplicitNoCov = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult($target, $fixed, conditions: [$cond], evidences: [$evs[0], $evs[1]], lifecycle: $life, requiredResolutionConditionIds: ['cond.slot_15_confirmed'], requireCoverageForResolution: false));
        self::assertSame(DiagnosisStatus::Resolved, $rExplicitNoCov->status);
    }
}
