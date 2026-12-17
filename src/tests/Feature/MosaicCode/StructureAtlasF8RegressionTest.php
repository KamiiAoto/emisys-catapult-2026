<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Atlas\AtlasDiagnosisBundle;
use App\MosaicCode\Diagnosis\ConditionEvaluationState;
use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisEvaluators;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisStatus;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisEvaluationStatus;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsF8KernelRegressionFixture;

/**
 * Permanent CI regression suite for SA2-T09: contract propagation from formal
 * SDA (StructuralDeficiencyDiagnoser) and Structure Atlas (AtlasDiagnosisAssembler,
 * AtlasEvidenceSupport) entrypoints through final diagnosis, Atlas classification,
 * coverage waiver, Perturb payload, and manual review / question flags.
 */
final class StructureAtlasF8RegressionTest extends TestCase
{
    use BuildsF8KernelRegressionFixture;

    /**
     * SA2-T09 (D-F8-02 / D-F8-04 / R9-API-01 / R9-API-04):
     * Stage 2A exposes the approved 5-key return structure including list
     * `positiveUseIneligibleIds`; 4-arg Stage 3 enforces HX01-B while 2/3-arg
     * low-level calls remain backward-compatible.
     */
    public function test_sa2_t09_approved_stage2a_stage3_boundary_and_4arg_contract(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);
        $vOob = $this->makeVerificationEvidence('v', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1']);
        $cSat = new ConditionFact('c1', 'sat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v'], []);
        $cUnsat = new ConditionFact('c1', 'unsat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v']);

        $input = $this->buildDiagnosisInput($env50, [$cSat], [$vOob], ['c1']);
        $app = DiagnosisEvaluators::evaluateEvidenceApplicability($input, ['v' => $vOob]);

        self::assertSame(
            ['applicableById', 'effectiveConditionScopeById', 'inapplicableReasons', 'gaps', 'positiveUseIneligibleIds'],
            array_keys($app),
        );
        self::assertSame([0], array_keys($app['positiveUseIneligibleIds']));
        self::assertSame(['v'], $app['positiveUseIneligibleIds']);
        self::assertSame(['c1'], $app['effectiveConditionScopeById']['v']);

        // Low-level 2-arg and 3-arg calls stay backward-compatible without throwing.
        $ce2 = DiagnosisEvaluators::evaluateConditions([$cSat], $app['applicableById']);
        $ce3 = DiagnosisEvaluators::evaluateConditions([$cSat], $app['applicableById'], $app['effectiveConditionScopeById']);
        self::assertSame(ConditionEvaluationState::Satisfied, $ce2['evaluatedById']['c1']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Satisfied, $ce3['evaluatedById']['c1']->evaluatedState);

        // Formal 4-arg call blocks ineligible positive support while preserving UNSAT polarity conflict.
        $ce4Sat = DiagnosisEvaluators::evaluateConditions(
            [$cSat],
            $app['applicableById'],
            $app['effectiveConditionScopeById'],
            $app['positiveUseIneligibleIds'],
        );
        $ce4Unsat = DiagnosisEvaluators::evaluateConditions(
            [$cUnsat],
            $app['applicableById'],
            $app['effectiveConditionScopeById'],
            $app['positiveUseIneligibleIds'],
        );

        self::assertSame(ConditionEvaluationState::Unknown, $ce4Sat['evaluatedById']['c1']->evaluatedState);
        self::assertSame([], $ce4Sat['evaluatedById']['c1']->applicableSupportingEvidenceIds);
        self::assertSame(ConditionEvaluationState::Conflict, $ce4Unsat['evaluatedById']['c1']->evaluatedState);
    }

    /**
     * SA2-T09 (R9-PROJ-01a / R9-PROJ-01b / H.51.0.0.K.W / H.51.0.1.K.W):
     * End-to-end propagation under Atlas Partial coverage + waiver request:
     * (1) Ineligible passed alone blocks resolution, local proof, and coverage waiver.
     * (2) Independent eligible witness grants local proof & coverage waiver and resolves
     *     when no EC-E02 confirmed-fixed rule conflict exists.
     * (3) Independent eligible witness with hyp.fixed sole survival still fires EC-E02
     *     conflict while preserving local_proof=true and waiver_granted=true.
     */
    public function test_sa2_t09_atlas_partial_waiver_blocks_ineligible_and_preserves_independent_witness(): void
    {
        $envPartial = $this->buildF8Environment(lineCount: 50, partialCoverage: true);
        $vOob = $this->makeVerificationEvidence('v_oob', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c']);
        $wOk = $this->makeVerificationEvidence('w_ok', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['c']);

        $hypsC = [
            new DiagnosticHypothesis('hyp.fixed', HypothesisKind::ConfirmedFixedValue, 'Fixed value', ['c'], [], []),
            new DiagnosticHypothesis('hyp.bug', HypothesisKind::ImplementationBug, 'Bug', [], ['c'], [DeficiencyCategory::InformationState]),
        ];

        // 1) Ineligible passed alone (R9-PROJ-01a): unresolved, local_proof=false, waiver=false, question_required=true.
        $cIneligOnly = new ConditionFact('c', 'local condition', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_oob'], []);
        $r1a = $this->runAtlasRegressionCase(
            env: $envPartial,
            conditions: [$cIneligOnly],
            evidences: [$vOob],
            requiredResolutionConditionIds: ['c'],
            hypotheses: $hypsC,
            knownRule: true,
            declareRequiredVerificationKind: true,
            allowCoverageWaiver: true,
        );

        self::assertSame(DiagnosisStatus::DeficiencySuspectedUnconfirmed, $r1a['diagnosis']->status);
        self::assertSame(AtlasDiagnosisBundle::RESOLUTION_CLASS_UNRESOLVED, $r1a['bundle']->resolutionClassification);
        self::assertSame(ConditionEvaluationState::Unknown, $r1a['conditionsById']['c']->evaluatedState);
        self::assertSame(HypothesisEvaluationStatus::Undetermined, $r1a['hypothesesById']['hyp.fixed']->status);
        self::assertSame(HypothesisEvaluationStatus::Undetermined, $r1a['hypothesesById']['hyp.bug']->status);
        self::assertSame(['c'], $r1a['diagnosis']->discriminatingConditionIds);
        self::assertSame([], $r1a['diagnosis']->conflictResolutionConditionIds);
        self::assertSame([], $r1a['support']->presentKinds);
        self::assertFalse($r1a['support']->verifiesLocalCondition($envPartial['target'], 'c'));
        self::assertFalse($r1a['bundle']->policyDeclaration->coverageWaiverGranted);
        self::assertTrue($r1a['bundle']->questionRequired);
        self::assertTrue($r1a['bundle']->questionGenerationEligible);
        self::assertFalse($r1a['bundle']->manualReviewRequired);
        self::assertNotEmpty($r1a['payload']['pending_obligations']);

        // 2) Ineligible passed + independent eligible witness without hyp.fixed conflict (H.51.0.1.K.W): resolved_placeholder.
        $cWithWitness = new ConditionFact('c', 'local condition', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_oob', 'w_ok'], []);
        $rWitnessResolve = $this->runAtlasRegressionCase(
            env: $envPartial,
            conditions: [$cWithWitness],
            evidences: [$vOob, $wOk],
            requiredResolutionConditionIds: ['c'],
            hypotheses: [],
            knownRule: true,
            declareRequiredVerificationKind: true,
            allowCoverageWaiver: true,
        );

        self::assertSame(DiagnosisStatus::Resolved, $rWitnessResolve['diagnosis']->status);
        self::assertSame(AtlasDiagnosisBundle::RESOLUTION_CLASS_RESOLVED_PLACEHOLDER, $rWitnessResolve['bundle']->resolutionClassification);
        self::assertSame(ConditionEvaluationState::Satisfied, $rWitnessResolve['conditionsById']['c']->evaluatedState);
        self::assertSame([DiagnosisEvidence::KIND_VERIFICATION_RECORD => true], $rWitnessResolve['support']->presentKinds['c'] ?? []);
        self::assertTrue($rWitnessResolve['support']->verifiesLocalCondition($envPartial['target'], 'c'));
        self::assertTrue($rWitnessResolve['bundle']->policyDeclaration->coverageWaiverGranted);
        self::assertFalse($rWitnessResolve['bundle']->questionRequired);
        self::assertFalse($rWitnessResolve['bundle']->questionGenerationEligible);
        self::assertFalse($rWitnessResolve['bundle']->manualReviewRequired);

        // 3) Ineligible passed + independent eligible witness + hyp.fixed sole survival (R9-PROJ-01b / EC-E02 intersection).
        $r1b = $this->runAtlasRegressionCase(
            env: $envPartial,
            conditions: [$cWithWitness],
            evidences: [$vOob, $wOk],
            requiredResolutionConditionIds: ['c'],
            hypotheses: $hypsC,
            knownRule: true,
            declareRequiredVerificationKind: false,
            allowCoverageWaiver: true,
        );

        self::assertTrue($r1b['support']->verifiesLocalCondition($envPartial['target'], 'c'));
        self::assertTrue($r1b['bundle']->policyDeclaration->coverageWaiverGranted);
        self::assertSame(HypothesisEvaluationStatus::Supported, $r1b['hypothesesById']['hyp.fixed']->status);
        self::assertSame(HypothesisEvaluationStatus::Refuted, $r1b['hypothesesById']['hyp.bug']->status);
        self::assertSame(DiagnosisStatus::Conflict, $r1b['diagnosis']->status);
        self::assertSame(AtlasDiagnosisBundle::RESOLUTION_CLASS_UNRESOLVED, $r1b['bundle']->resolutionClassification);
        self::assertSame(['atlas.confirmed_fixed_conflict.rule.known_fee@1.0'], $r1b['diagnosis']->conflictResolutionConditionIds);
        self::assertTrue($r1b['bundle']->manualReviewRequired);
        self::assertTrue($r1b['bundle']->questionRequired);
    }

    /**
     * SA2-T09 (OBS02-05 / OBS02-06 / OBS02-08 / F8-ADD-01 / F8-ADD-07 / F8-ADD-10 / R9-PROJ-01c / R9-API-03):
     * End-to-end Atlas propagation of negative polarity conflicts — including coexistence
     * with valid failed evidence, placeholder=false with empty questionCandidates,
     * Pass 2 carry-forward conflict under Atlas, and AtlasEvidenceSupport alignment.
     */
    public function test_sa2_t09_atlas_propagates_negative_conflicts_manual_review_and_support_alignment(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);
        $vOob = $this->makeVerificationEvidence('v_oob', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c']);
        $fOk = $this->makeVerificationEvidence('f_ok', DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, $this->f8InRangeLocation(), ['c']);
        $hypsC = [
            new DiagnosticHypothesis('hyp.fixed', HypothesisKind::ConfirmedFixedValue, 'Fixed value', ['c'], [], []),
            new DiagnosticHypothesis('hyp.bug', HypothesisKind::ImplementationBug, 'Bug', [], ['c'], [DeficiencyCategory::InformationState]),
        ];

        // 1) Known rule + UNSAT con=[v_oob] (OBS02-05 / OBS02-06): conflict + manual_review_required=true.
        $cUnsatOob = new ConditionFact('c', 'unsat oob', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v_oob']);
        $rObs05 = $this->runAtlasRegressionCase(
            env: $env50,
            conditions: [$cUnsatOob],
            evidences: [$vOob],
            requiredResolutionConditionIds: ['c'],
            hypotheses: $hypsC,
            knownRule: true,
            declareRequiredVerificationKind: true,
        );

        self::assertSame(ConditionEvaluationState::Conflict, $rObs05['conditionsById']['c']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $rObs05['diagnosis']->status);
        self::assertSame(AtlasDiagnosisBundle::RESOLUTION_CLASS_UNRESOLVED, $rObs05['bundle']->resolutionClassification);
        self::assertSame([], $rObs05['support']->presentKinds);
        self::assertFalse($rObs05['support']->verifiesLocalCondition($env50['target'], 'c'));
        self::assertTrue($rObs05['bundle']->manualReviewRequired);
        self::assertTrue($rObs05['bundle']->questionRequired);
        self::assertTrue($rObs05['bundle']->questionGenerationEligible);
        self::assertSame(['c'], $rObs05['diagnosis']->conflictResolutionConditionIds);

        // 2) Known rule + UNSAT con=[v_oob, f_ok] + hypotheses (OBS02-08 / R9-PROJ-01c):
        //    MUST stay Conflict (never DeficiencyConfirmed), manual_review_required=true, all 10 projections aligned.
        $cUnsatCoexist = new ConditionFact('c', 'unsat coexist', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v_oob', 'f_ok']);
        $r1c = $this->runAtlasRegressionCase(
            env: $env50,
            conditions: [$cUnsatCoexist],
            evidences: [$vOob, $fOk],
            requiredResolutionConditionIds: ['c'],
            hypotheses: $hypsC,
            knownRule: true,
        );

        self::assertSame(ConditionEvaluationState::Conflict, $r1c['conditionsById']['c']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $r1c['diagnosis']->status);
        self::assertSame([], $r1c['diagnosis']->confirmedDeficiencies);
        self::assertSame(AtlasDiagnosisBundle::RESOLUTION_CLASS_UNRESOLVED, $r1c['bundle']->resolutionClassification);
        self::assertSame(HypothesisEvaluationStatus::Conflicted, $r1c['hypothesesById']['hyp.fixed']->status);
        self::assertSame(HypothesisEvaluationStatus::Conflicted, $r1c['hypothesesById']['hyp.bug']->status);
        self::assertSame(HypothesisEvaluationStatus::Undetermined, $r1c['hypothesesById']['hyp.other_unidentified']->status);
        self::assertSame([], $r1c['diagnosis']->discriminatingConditionIds);
        self::assertSame(['c'], $r1c['diagnosis']->conflictResolutionConditionIds);
        self::assertSame([], $r1c['support']->presentKinds);
        self::assertFalse($r1c['support']->verifiesLocalCondition($env50['target'], 'c'));
        self::assertTrue($r1c['bundle']->questionRequired);
        self::assertTrue($r1c['bundle']->questionGenerationEligible);
        self::assertTrue($r1c['bundle']->manualReviewRequired);
        self::assertContains('sda_status_not_resolved:conflict', $r1c['payload']['pending_obligations']);

        // 3) No known rule (questionCandidates=[]) + placeholderCandidatePresent=false + UNSAT con=[v_oob, f_ok] (F8-ADD-01):
        //    question_required MUST stay true via conflictedConditions (catches F7 DeficiencyConfirmed escalation).
        $envNoPlaceholder = $this->buildF8Environment(lineCount: 50, partialCoverage: false, placeholderCandidatePresent: false);
        $rAdd01 = $this->runAtlasRegressionCase(
            env: $envNoPlaceholder,
            conditions: [$cUnsatCoexist],
            evidences: [$vOob, $fOk],
            requiredResolutionConditionIds: ['c'],
            hypotheses: $hypsC,
            knownRule: false,
        );

        self::assertSame([], $rAdd01['bundle']->questionCandidates);
        self::assertSame(ConditionEvaluationState::Conflict, $rAdd01['conditionsById']['c']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $rAdd01['diagnosis']->status);
        self::assertSame([], $rAdd01['diagnosis']->confirmedDeficiencies);
        self::assertTrue($rAdd01['bundle']->manualReviewRequired);
        self::assertTrue($rAdd01['bundle']->questionRequired);
        self::assertTrue($rAdd01['bundle']->questionGenerationEligible);

        // 4) Pass 2 eligible reply (['c']) + ineligible OOB origin ([]) under Atlas known rule (F8-ADD-07):
        //    c becomes Conflict with manual_review_required=true, while unrelated c2 stays Unknown (not_scoped).
        $revC = $this->makeVerificationEvidence('rev_c', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['c'], reverifiedEvidenceId: 'orig_unr');
        $origUnr = $this->makeVerificationEvidence(
            id: 'orig_unr',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8OutOfBoundsLocation(),
            conditionScope: [],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: 'rev_c',
        );
        $rAdd07 = $this->runAtlasRegressionCase(
            env: $env50,
            conditions: [
                new ConditionFact('c', 'in rev scope', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['orig_unr']),
                new ConditionFact('c2', 'outside rev scope', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['orig_unr']),
            ],
            evidences: [$revC, $origUnr],
            requiredResolutionConditionIds: ['c'],
            hypotheses: $hypsC,
            knownRule: true,
        );

        self::assertSame(ConditionEvaluationState::Conflict, $rAdd07['conditionsById']['c']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $rAdd07['conditionsById']['c2']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $rAdd07['diagnosis']->status);
        self::assertTrue($rAdd07['bundle']->manualReviewRequired);
        self::assertContains('evidence_not_scoped_to_condition:c2:orig_unr', $rAdd07['diagnosis']->evidenceGaps);

        // 5) Wrong-snapshot manifest under formal Atlas entrypoint (D-F8-05 Option B / R9-API-02):
        //    rejects via InvalidInput with empty presentKinds and manualReviewRequired=true.
        $otherSnapshot = $this->f8Snapshot('rev-other');
        $wrongManifest = new AnalysisTargetManifest(
            snapshot: $otherSnapshot,
            files: [new ManifestFileEntry($otherSnapshot, 'src/Fee.php', $this->f8ValidHash(), 50, TargetScopeStatus::InScope)],
            declaredStructureTypes: [StructureType::File, StructureType::Method],
            declaredRelationTypes: [RelationType::Contains],
        );
        $vOk = $this->makeVerificationEvidence('v_ok', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['c']);
        $rWrongAtlas = $this->runAtlasRegressionCase(
            env: $env50,
            conditions: [new ConditionFact('c', 'wrong env', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_ok'], [])],
            evidences: [$vOk],
            requiredResolutionConditionIds: ['c'],
            knownRule: true,
            manifestOverride: $wrongManifest,
        );

        self::assertSame(DiagnosisStatus::InvalidInput, $rWrongAtlas['diagnosis']->status);
        self::assertSame([], $rWrongAtlas['support']->presentKinds);
        self::assertTrue($rWrongAtlas['bundle']->manualReviewRequired);
    }
}
