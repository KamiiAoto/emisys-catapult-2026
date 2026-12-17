<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisInput;
use App\MosaicCode\Diagnosis\DiagnosisLifecycleState;
use App\MosaicCode\Diagnosis\DiagnosisStatus;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisEvaluationStatus;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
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
use App\MosaicCode\Graph\TargetScopeStatus;
use App\MosaicCode\Graph\Traversal\GraphExplorer;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalInput;
use App\MosaicCode\Graph\Traversal\TraversalLimits;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use App\MosaicCode\Graph\TypedEdge;
use PHPUnit\Framework\TestCase;

/**
 * Independent synthetic control test suite covering all 17 required Section 12 cases
 * plus Structure Atlas / Perturb downstream projection (Section 13).
 */
final class SdaDiagnosisSyntheticControlTest extends TestCase
{
    private function snap(string $tag = 's1'): SnapshotId
    {
        return new SnapshotId('sda-synth', "imp-{$tag}", "run-{$tag}", "rev-{$tag}", 'root');
    }

    /**
     * @return array{0: SnapshotId, 1: GraphResult, 2: DiagnosisTarget, 3: string}
     */
    private function baseFixture(string $tag): array
    {
        $s = $this->snap($tag);
        $hash = str_repeat('a', 64);
        $graph = new GraphResult(
            $s,
            [
                new StructureNode(new StructureRef($s, 'method:Pricing::fee'), StructureType::Method, new SourceRange($s, 'src/Pricing.php', 1, 20, $hash)),
                new StructureNode(new StructureRef($s, 'method:Pricing::helper'), StructureType::Method, new SourceRange($s, 'src/Pricing.php', 22, 35, $hash)),
                new StructureNode(new StructureRef($s, 'method:Pricing::leaf'), StructureType::Method, new SourceRange($s, 'src/Pricing.php', 37, 45, $hash)),
            ],
            [
                new TypedEdge('e1', new StructureRef($s, 'method:Pricing::fee'), new StructureRef($s, 'method:Pricing::helper'), RelationType::Calls, new SourceRange($s, 'src/Pricing.php', 10, 10, $hash)),
                new TypedEdge('e2', new StructureRef($s, 'method:Pricing::helper'), new StructureRef($s, 'method:Pricing::leaf'), RelationType::Calls, new SourceRange($s, 'src/Pricing.php', 28, 28, $hash)),
            ],
            AnalysisCoverage::Unestablished,
        );
        $target = new DiagnosisTarget(
            snapshot: $s,
            structureRef: new StructureRef($s, 'method:Pricing::fee'),
            focusLocation: new SourceRange($s, 'src/Pricing.php', 12, 12, $hash),
            targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_METHOD_EXPRESSION,
            scopeDescription: 'return 1000; in Pricing::fee',
        );

        return [$s, $graph, $target, $hash];
    }

    // Case 1: Formal specification exists for fixed value (single known candidate -> SingleCandidateOpenWorld, never closed-world proof)
    public function test_case_01_formal_specification_for_fixed_value(): void
    {
        [$s, $graph, $target] = $this->baseFixture('c01');
        $hyps = [
            new DiagnosticHypothesis('h.fixed', HypothesisKind::ConfirmedFixedValue, 'Fixed 1000 per spec', ['cond.spec_fixed'], [], []),
            new DiagnosticHypothesis('h.val_placeholder', HypothesisKind::PlaceholderValueOnly, 'Value placeholder', [], ['cond.spec_fixed'], [DeficiencyCategory::InformationState]),
        ];
        $res = (new StructuralDeficiencyDiagnoser)->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [
                new ConditionFact('cond.spec_fixed', 'Formal spec fixes base fee at 1000 JPY.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.spec']),
            ],
            evidences: [
                new DiagnosisEvidence('ev.spec', DiagnosisEvidence::KIND_SPECIFICATION, 'Approved spec section 2.1: fee=1000', $s, referenceUri: 'docs/spec.md#2.1'),
            ],
            hypotheses: $hyps,
        ));

        self::assertSame(DiagnosisStatus::SingleCandidateOpenWorld, $res->status);
        self::assertSame(['h.fixed'], $res->survivingKnownHypothesisIds);
        self::assertSame(['h.fixed', 'hyp.other_unidentified'], $res->survivingHypothesisIds);
        self::assertFalse($res->assurance->openWorldHypothesesExhaustive);
        self::assertFalse($res->assurance->realCodeIntentProven);
    }

    // Case 2: Numeric value only undetermined -> U_I confirmed (DeficiencyConfirmed)
    public function test_case_02_numeric_value_only_undetermined(): void
    {
        [$s, $graph, $target] = $this->baseFixture('c02');
        $res = (new StructuralDeficiencyDiagnoser)->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [
                new ConditionFact('cond.unit_price_known', 'Formal unit price value is known.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.note']),
            ],
            evidences: [
                new DiagnosisEvidence('ev.note', DiagnosisEvidence::KIND_MARKER_OBSERVATION, 'Unit price TBD by client', $s),
            ],
        ));

        self::assertSame(DiagnosisStatus::DeficiencyConfirmed, $res->status);
        self::assertSame([DeficiencyCategory::InformationState], $res->confirmedDeficiencies);
    }

    // Case 3: Calculation method undetermined -> multiple categories (U_I, U_S, U_C) simultaneously confirmed!
    public function test_case_03_calculation_method_undetermined_multi_category_deficiency(): void
    {
        [$s, $graph, $target] = $this->baseFixture('c03');
        $res = (new StructuralDeficiencyDiagnoser)->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [
                new ConditionFact('cond.rate_table', 'Rate table input missing.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.gap']),
                new ConditionFact('cond.calc_link', 'No connection to rate table lookup.', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.gap']),
                new ConditionFact('cond.rounding', 'Rounding & tiered pricing criteria undefined.', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.gap']),
            ],
            evidences: [
                new DiagnosisEvidence('ev.gap', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Hardcoded return 1000; without rate table or rounding spec.', $s),
            ],
        ));

        self::assertSame(DiagnosisStatus::DeficiencyConfirmed, $res->status);
        self::assertSame(
            [DeficiencyCategory::CriteriaConstraint, DeficiencyCategory::InformationState, DeficiencyCategory::StructureRelation],
            $res->confirmedDeficiencies,
        );
    }

    // Case 4: Formal external delegation
    public function test_case_04_formal_external_delegation(): void
    {
        [$s, $graph, $target] = $this->baseFixture('c04');
        $hyps = [
            new DiagnosticHypothesis('h.ext', HypothesisKind::ExternalDelegation, 'Delegated to external billing engine', ['cond.ext_contract'], [], []),
            new DiagnosticHypothesis('h.bug', HypothesisKind::ImplementationBug, 'Bug', [], ['cond.ext_contract'], [DeficiencyCategory::CriteriaConstraint]),
        ];
        $res = (new StructuralDeficiencyDiagnoser)->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [
                new ConditionFact('cond.ext_contract', 'Billing calculation formally delegated externally.', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.arch']),
            ],
            evidences: [
                new DiagnosisEvidence('ev.arch', DiagnosisEvidence::KIND_EXTERNAL_REFERENCE, 'ADR-007 external billing delegation', $s),
            ],
            hypotheses: $hyps,
        ));

        self::assertSame(DiagnosisStatus::SingleCandidateOpenWorld, $res->status);
        self::assertSame(['h.ext'], $res->survivingKnownHypothesisIds);
        self::assertSame(['h.ext', 'hyp.other_unidentified'], $res->survivingHypothesisIds);
        self::assertSame(HypothesisEvaluationStatus::Supported, $res->evaluatedHypotheses[1]->status);
    }

    // Case 5: Contradicting specification and evidence -> Conflict
    public function test_case_05_contradicting_specification_and_evidence(): void
    {
        [$s, $graph, $target] = $this->baseFixture('c05');
        $res = (new StructuralDeficiencyDiagnoser)->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [
                new ConditionFact('cond.fee_rule', 'Fee is fixed at 1000 JPY.', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_CONFLICTED, ['ev.spec_a'], ['ev.spec_b']),
            ],
            evidences: [
                new DiagnosisEvidence('ev.spec_a', DiagnosisEvidence::KIND_SPECIFICATION, 'Doc A says 1000 JPY', $s),
                new DiagnosisEvidence('ev.spec_b', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Client says 1500 JPY', $s),
            ],
        ));

        self::assertSame(DiagnosisStatus::Conflict, $res->status);
        self::assertCount(1, $res->conflictedConditions);
    }

    // Cases 6, 7, 8, 9: Marker removal only, Answer receipt only, Code change only -> NOT Resolved; Explicit resolution -> Resolved!
    public function test_cases_06_07_08_09_lifecycle_separation_and_explicit_resolution(): void
    {
        [$s, $graph, $target] = $this->baseFixture('c0609');
        $diagnoser = new StructuralDeficiencyDiagnoser;

        // Case 6: Marker removal only
        $c6 = $diagnoser->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerPresent: false, markerRemovedSincePriorSnapshot: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $c6->status);

        // Case 7: Answer received only (no code change, no verified fix)
        $c7 = $diagnoser->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [new ConditionFact('cond.ans', 'Client answered.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans'])],
            evidences: [new DiagnosisEvidence('ev.ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Use 1500', $s)],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, questionCreated: true, answerReceived: true, codeChanged: false, fixVerified: false),
            requiredResolutionConditionIds: ['cond.ans'],
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $c7->status);

        // Case 8: Code change only (no verified fix, no formal spec)
        $c8 = $diagnoser->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            lifecycle: new DiagnosisLifecycleState(codeChanged: true, fixVerified: false),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $c8->status);

        // Case 9: Explicit resolution criteria met + fixVerified + bound evidence + verified coverage -> Resolved!
        [, , , $hash] = $this->baseFixture('c0609');
        $man09 = new AnalysisTargetManifest($s, [new ManifestFileEntry($s, 'src/Pricing.php', $hash, 50)], [StructureType::Method], [RelationType::Calls]);
        $cov09 = new CoverageReport($s, CoverageClaim::CompleteForDeclaredScope, [new FileCoverageRecord($s, 'src/Pricing.php', $hash, FileAnalysisStatus::Parsed)], [new RelationCoverageRecord($s, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope)]);
        $ver09 = (new GraphScopeValidator)->validate($graph, $man09, $cov09);
        $c9 = $diagnoser->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            verificationReport: $ver09,
            coverageReport: $cov09,
            manifest: $man09,
            conditions: [new ConditionFact('cond.res', 'Fee 1500 approved and verified.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.ver'])],
            evidences: [
                new DiagnosisEvidence('ev.ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Client approved 1500.', $s),
                new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Tests passed on snapshot.', $s, verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED),
            ],
            lifecycle: new DiagnosisLifecycleState(
                placeholderCandidatePresent: true,
                questionCreated: true,
                answerReceived: true,
                codeChanged: true,
                fixVerified: true,
                explicitResolutionCriteriaMet: true,
            ),
            requiredResolutionConditionIds: ['cond.res'],
        ));
        self::assertSame(DiagnosisStatus::Resolved, $c9->status);
    }

    // Case 10: Unanalyzed relation type (Wayfarer traversal on OutOfDeclaredScope CALLS) -> HoldCoverage
    public function test_case_10_unanalyzed_relation_type_triggers_hold_coverage(): void
    {
        [$s, $graph, $target, $hash] = $this->baseFixture('c10');
        // Graph with ONLY CONTAINS declared in manifest/coverage!
        $containsGraph = new GraphResult(
            $s,
            [
                new StructureNode(new StructureRef($s, 'class:Pricing'), StructureType::ClassDefinition, new SourceRange($s, 'src/Pricing.php', 1, 30, $hash)),
                new StructureNode(new StructureRef($s, 'method:Pricing::fee'), StructureType::Method, new SourceRange($s, 'src/Pricing.php', 5, 20, $hash)),
                new StructureNode(new StructureRef($s, 'method:Pricing::helper'), StructureType::Method, new SourceRange($s, 'src/Pricing.php', 22, 29, $hash)),
            ],
            [
                new TypedEdge('c1', new StructureRef($s, 'class:Pricing'), new StructureRef($s, 'method:Pricing::fee'), RelationType::Contains),
            ],
            AnalysisCoverage::Unestablished,
        );
        $man = new AnalysisTargetManifest($s, [new ManifestFileEntry($s, 'src/Pricing.php', $hash, 40)], [StructureType::ClassDefinition, StructureType::Method], [RelationType::Contains]);
        $cov = new CoverageReport($s, CoverageClaim::CompleteForDeclaredScope, [new FileCoverageRecord($s, 'src/Pricing.php', $hash, FileAnalysisStatus::Parsed)], [new RelationCoverageRecord($s, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope)]);
        $ver = (new GraphScopeValidator)->validate($containsGraph, $man, $cov);

        $trav = (new GraphExplorer)->explore(
            new TraversalInput($containsGraph, $ver, $cov, $man),
            TraversalQuery::shortestPath(new StructureRef($s, 'method:Pricing::fee'), new StructureRef($s, 'method:Pricing::helper'), TraversalDirection::Forward, [RelationType::Calls]),
        );

        $res = (new StructuralDeficiencyDiagnoser)->diagnose(new DiagnosisInput(
            target: $target,
            graph: $containsGraph,
            verificationReport: $ver,
            coverageReport: $cov,
            manifest: $man,
            traversalResults: [$trav],
        ));

        self::assertSame(DiagnosisStatus::HoldCoverage, $res->status);
        self::assertFalse($res->assurance->requiredRelationScopeCovered);
    }

    // Case 11: Exploration limit truncation -> HoldExplorationLimits
    public function test_case_11_exploration_limit_truncation_triggers_hold_exploration_limits(): void
    {
        [$s, $graph, $target] = $this->baseFixture('c11');
        $trav = (new GraphExplorer)->explore(
            new TraversalInput($graph),
            TraversalQuery::shortestPath(
                new StructureRef($s, 'method:Pricing::fee'),
                new StructureRef($s, 'method:Pricing::leaf'),
                TraversalDirection::Forward,
                [RelationType::Calls],
                new TraversalLimits(maxDepth: 1),
            ),
        );

        $res = (new StructuralDeficiencyDiagnoser)->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            traversalResults: [$trav],
        ));

        self::assertSame(DiagnosisStatus::HoldExplorationLimits, $res->status);
        self::assertFalse($res->assurance->explorationCompletedWithinDeclaredContract);
        self::assertNotEmpty($res->explorationGaps);
    }

    // Cases 12 & 13: Different SnapshotId & Stale diagnosis evidence (snapshot or content hash mismatch) -> InvalidInput
    public function test_cases_12_and_13_snapshot_mismatch_and_stale_evidence_rejected(): void
    {
        [$s1, $graph, $target, $hashA] = $this->baseFixture('c12a');
        $s2 = $this->snap('c12b');
        $hashB = str_repeat('b', 64);
        $diagnoser = new StructuralDeficiencyDiagnoser;

        // Case 12: Target belongs to different snapshot
        $badTarget = new DiagnosisTarget($s2, new StructureRef($s2, 'method:Pricing::fee'), null, DiagnosisTarget::GRANULARITY_EXACT_NODE, 'Wrong snapshot');
        $r12 = $diagnoser->diagnose(new DiagnosisInput($badTarget, $graph));
        self::assertSame(DiagnosisStatus::InvalidInput, $r12->status);
        self::assertFalse($r12->binding->subjectValid);

        // Case 13a: Evidence bound to older snapshot
        $r13a = $diagnoser->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            evidences: [new DiagnosisEvidence('ev.old', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Old answer', $s2)],
        ));
        self::assertSame(DiagnosisStatus::InvalidInput, $r13a->status);
        self::assertSame('stale_diagnosis_evidence', $r13a->diagnostics[0]->code);

        // Case 13b: Evidence location contentSha256 contradicts snapshot manifest file hash
        $man = new AnalysisTargetManifest($s1, [new ManifestFileEntry($s1, 'src/Pricing.php', $hashA, 50)], [StructureType::Method], [RelationType::Calls]);
        $r13b = $diagnoser->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            manifest: $man,
            evidences: [new DiagnosisEvidence('ev.stale_hash', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Old bytes', $s1, new SourceRange($s1, 'src/Pricing.php', 12, 12, $hashB))],
        ));
        self::assertSame(DiagnosisStatus::InvalidInput, $r13b->status);
        self::assertSame('evidence_content_hash_mismatch', $r13b->diagnostics[0]->code);
    }

    // Cases 14 & 15: Same code + different requirements / different evidences -> distinct bindings & outcomes!
    public function test_cases_14_and_15_same_code_different_requirements_and_evidences(): void
    {
        [$s, $graph, $target] = $this->baseFixture('c1415');
        $diagnoser = new StructuralDeficiencyDiagnoser;

        $inReqA = new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [new ConditionFact('cond.a', 'Req A undetermined', DeficiencyCategory::InformationState, ConditionFact::STATUS_UNDETERMINED)],
        );
        $inReqB = new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [new ConditionFact('cond.b', 'Req B unsatisfied', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.reqb'])],
            evidences: [new DiagnosisEvidence('ev.reqb', DiagnosisEvidence::KIND_SPECIFICATION, 'Spec shows Req B unsatisfied', $s)],
        );
        $inEvA = new DiagnosisInput(
            target: $target,
            graph: $graph,
            evidences: [new DiagnosisEvidence('ev.1', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'Evidence A', $s)],
        );
        $inEvB = new DiagnosisInput(
            target: $target,
            graph: $graph,
            evidences: [new DiagnosisEvidence('ev.2', DiagnosisEvidence::KIND_SPECIFICATION, 'Evidence B', $s)],
        );

        $rReqA = $diagnoser->diagnose($inReqA);
        $rReqB = $diagnoser->diagnose($inReqB);
        $rEvA = $diagnoser->diagnose($inEvA);
        $rEvB = $diagnoser->diagnose($inEvB);

        self::assertFalse($rReqA->binding->equals($rReqB->binding));
        self::assertFalse($rEvA->binding->equals($rEvB->binding));
        self::assertFalse($rReqA->binding->matchesInput($inReqB));
        self::assertFalse($rEvA->binding->matchesInput($inEvB));
        self::assertSame(DiagnosisStatus::MultipleHypothesesOpen, $rReqA->status);
        self::assertSame(DiagnosisStatus::DeficiencyConfirmed, $rReqB->status);
    }

    // Case 16 + Section 13: Open-world single surviving candidate + discriminating conditions for Atlas/Perturb!
    public function test_case_16_and_section13_single_candidate_open_world_and_atlas_perturb_projection(): void
    {
        [$s, $graph, $target] = $this->baseFixture('c16');
        $diagnoser = new StructuralDeficiencyDiagnoser;

        // Multiple surviving hypotheses with explicit discriminating condition for Perturb
        $hyps = [
            new DiagnosticHypothesis('h.fixed', HypothesisKind::ConfirmedFixedValue, 'Fixed value', ['cond.is_confirmed'], [], []),
            new DiagnosticHypothesis('h.placeholder', HypothesisKind::PlaceholderValueOnly, 'Placeholder value', [], ['cond.is_confirmed'], [DeficiencyCategory::InformationState]),
        ];
        $multi = $diagnoser->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [new ConditionFact('cond.is_confirmed', 'Confirmed by client?', DeficiencyCategory::InformationState, ConditionFact::STATUS_UNDETERMINED)],
            hypotheses: $hyps,
        ));
        self::assertSame(DiagnosisStatus::MultipleHypothesesOpen, $multi->status);
        self::assertSame(['cond.is_confirmed'], $multi->discriminatingConditionIds);
        $summary = $multi->toAtlasPerturbSummary();
        self::assertSame(['cond.is_confirmed'], $summary['discriminating_condition_ids']);
        self::assertSame(['h.fixed', 'h.placeholder'], $summary['surviving_known_hypothesis_ids']);
        self::assertSame(['h.fixed', 'h.placeholder', 'hyp.other_unidentified'], $summary['surviving_hypothesis_ids']);

        // Single surviving candidate when all others refuted -> SingleCandidateOpenWorld (NOT closed-world proof!)
        $single = $diagnoser->diagnose(new DiagnosisInput(
            target: $target,
            graph: $graph,
            conditions: [new ConditionFact('cond.is_confirmed', 'Not confirmed', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.1'])],
            evidences: [new DiagnosisEvidence('ev.1', DiagnosisEvidence::KIND_SPECIFICATION, 'Refutes placeholder', $s)],
            hypotheses: $hyps,
        ));
        self::assertSame(DiagnosisStatus::SingleCandidateOpenWorld, $single->status);
        self::assertSame(['h.fixed'], $single->survivingKnownHypothesisIds);
        self::assertSame(['h.fixed', 'hyp.other_unidentified'], $single->survivingHypothesisIds);
        self::assertFalse($single->assurance->openWorldHypothesesExhaustive);
    }

    // Case 17: Distinguish evidence shortage / excluded scope vs missing target (TargetNotFound)
    public function test_case_17_distinguishes_evidence_shortage_excluded_scope_and_target_not_found(): void
    {
        [$s, $graph, $target, $hash] = $this->baseFixture('c17');
        $diagnoser = new StructuralDeficiencyDiagnoser;

        // 1. Existing node with zero evidence -> MultipleHypothesesOpen + evidenceGap
        $noEv = $diagnoser->diagnose(new DiagnosisInput($target, $graph));
        self::assertSame(DiagnosisStatus::MultipleHypothesesOpen, $noEv->status);
        self::assertContains('no_explicit_diagnosis_evidence_supplied', $noEv->evidenceGaps);

        // 2. Non-existent node in graph -> TargetNotFound
        $missingTarget = new DiagnosisTarget($s, new StructureRef($s, 'method:Pricing::doesNotExist'), null, DiagnosisTarget::GRANULARITY_EXACT_NODE, 'Missing method');
        $notFound = $diagnoser->diagnose(new DiagnosisInput($missingTarget, $graph));
        self::assertSame(DiagnosisStatus::TargetNotFound, $notFound->status);

        // 3. Excluded out-of-scope file -> HoldCoverage (NOT TargetNotFound!)
        $man = new AnalysisTargetManifest(
            $s,
            [
                new ManifestFileEntry($s, 'src/Pricing.php', $hash, 50),
                new ManifestFileEntry($s, 'db/schema.sql', $hash, 20, TargetScopeStatus::ExcludedOutOfScope, 'non_php_sql_out_of_scope'),
            ],
            [StructureType::Method],
            [RelationType::Calls],
        );
        $sqlTarget = new DiagnosisTarget($s, null, new SourceRange($s, 'db/schema.sql', 5, 6, $hash), DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE, 'SQL column');
        $excluded = $diagnoser->diagnose(new DiagnosisInput($sqlTarget, $graph, manifest: $man));
        self::assertSame(DiagnosisStatus::HoldCoverage, $excluded->status);
    }
}
