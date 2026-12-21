<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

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
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsF8KernelRegressionFixture;

/**
 * Permanent CI regression suite for the F8-accepted G3-P02 SDA limited kernel
 * (SA2-T01 through SA2-T08), derived from F8 design decisions (D-F8-01..05,
 * HX01-B, Ia-1 semantic separation) and R9-TARGETED confirmed oracles.
 */
final class SdaDiagnosisF8RegressionTest extends TestCase
{
    use BuildsF8KernelRegressionFixture;

    /**
     * SA2-T01: Passing verification records lacking positive-use eligibility
     * (out-of-bounds line range, mismatched content hash, or empty lineCount=0 file)
     * MUST NOT yield Satisfied/Resolved, while preserving non-expansion boundaries
     * (non-verification kinds, location=null, manifest=null, unregistered path)
     * and D-F8-05 Option B conservative wrong-envelope handling.
     */
    public function test_sa2_t01_ineligible_passed_verification_record_cannot_resolve(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);

        $cases = [
            'out_of_bounds_line' => [
                'env' => $env50,
                'evidence' => $this->makeVerificationEvidence(
                    id: 'v_oob',
                    outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
                    location: $this->f8OutOfBoundsLocation(),
                    conditionScope: ['c1'],
                ),
            ],
            'empty_file_line_count_zero' => [
                'env' => $this->buildF8Environment(lineCount: 0),
                'evidence' => $this->makeVerificationEvidence(
                    id: 'v_empty',
                    outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
                    location: new SourceRange($this->f8Snapshot(), 'src/Fee.php', 1, 1, $this->f8ValidHash()),
                    conditionScope: ['c1'],
                    targetNodeId: 'file:src/Fee.php',
                ),
            ],
        ];

        foreach ($cases as $label => $case) {
            $ev = $case['evidence'];
            $cond = new ConditionFact(
                id: 'c1',
                description: 'Required condition',
                category: DeficiencyCategory::InformationState,
                status: ConditionFact::STATUS_KNOWN_SATISFIED,
                supportingEvidenceIds: [$ev->id],
                contradictingEvidenceIds: [],
            );

            $run = $this->runSdaRegressionCase($case['env'], [$cond], [$ev], ['c1']);

            self::assertSame(ConditionEvaluationState::Unknown, $run['conditionsById']['c1']->evaluatedState, $label);
            self::assertSame([], $run['conditionsById']['c1']->applicableSupportingEvidenceIds, $label);
            self::assertSame([$ev->id], $run['conditionsById']['c1']->inapplicableEvidenceIds, $label);
            self::assertContains(
                "verification_record_location_ineligible_for_positive_support:c1:{$ev->id}",
                $run['result']->evidenceGaps,
                $label,
            );
            self::assertNotSame(DiagnosisStatus::Resolved, $run['result']->status, $label);
            self::assertSame(DiagnosisStatus::DeficiencySuspectedUnconfirmed, $run['result']->status, $label);

            $this->assertNoEmptyEffectiveScope($run['applicability']['effectiveConditionScopeById']);
            self::assertSame(['c1'], $run['applicability']['effectiveConditionScopeById'][$ev->id], $label);
            self::assertSame([$ev->id], $run['applicability']['positiveUseIneligibleIds'], $label);
            self::assertContains(
                "verification_record_location_ineligible_for_positive_use:{$ev->id}",
                $run['applicability']['gaps'],
                $label,
            );
        }

        // Content SHA-256 mismatch (IX-20): formal SDA protects at Stage 1C (InvalidInput, never Resolved),
        // while Stage 2A/3 independently marks positive-use ineligibility without corrupting effective scope.
        $vBadHash = $this->makeVerificationEvidence(
            id: 'v_bad_hash',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8InRangeLocation(hash: $this->f8MismatchedHash()),
            conditionScope: ['c1'],
        );
        $cBadHash = new ConditionFact('c1', 'hash mismatch', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_bad_hash'], []);
        $runBadHash = $this->runSdaRegressionCase($env50, [$cBadHash], [$vBadHash], ['c1']);

        self::assertNotSame(DiagnosisStatus::Resolved, $runBadHash['result']->status);
        self::assertSame(DiagnosisStatus::InvalidInput, $runBadHash['result']->status);
        $this->assertNoEmptyEffectiveScope($runBadHash['applicability']['effectiveConditionScopeById']);
        self::assertSame(['c1'], $runBadHash['applicability']['effectiveConditionScopeById']['v_bad_hash']);
        self::assertSame(['v_bad_hash'], $runBadHash['applicability']['positiveUseIneligibleIds']);
        $ceBadHash = DiagnosisEvaluators::evaluateConditions(
            [$cBadHash],
            $runBadHash['applicability']['applicableById'],
            $runBadHash['applicability']['effectiveConditionScopeById'],
            $runBadHash['applicability']['positiveUseIneligibleIds'],
        );
        self::assertSame(ConditionEvaluationState::Unknown, $ceBadHash['evaluatedById']['c1']->evaluatedState);
        self::assertSame([], $ceBadHash['evaluatedById']['c1']->applicableSupportingEvidenceIds);

        // Non-expansion (HX01-B Clause 6 / R9-SEP-02): non-verification_record kinds with OOB locations remain eligible.
        $nonVrEvidences = [
            new DiagnosisEvidence('ans_oob', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'client answer', $this->f8Snapshot(), $this->f8OutOfBoundsLocation(), 'method:Fee::calc', applicableConditionIds: ['c1']),
            new DiagnosisEvidence('code_oob', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'code obs', $this->f8Snapshot(), $this->f8OutOfBoundsLocation(), 'method:Fee::calc', applicableConditionIds: ['c1']),
            new DiagnosisEvidence('spec_oob', DiagnosisEvidence::KIND_SPECIFICATION, 'spec', $this->f8Snapshot(), $this->f8OutOfBoundsLocation(), 'method:Fee::calc', applicableConditionIds: ['c1']),
        ];
        $condNonVr = new ConditionFact('c1', 'non-vr', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ans_oob', 'code_oob', 'spec_oob'], []);
        $runNonVr = $this->runSdaRegressionCase($env50, [$condNonVr], $nonVrEvidences, ['c1'], requireCodeFixVerification: false);
        self::assertSame([], $runNonVr['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Satisfied, $runNonVr['conditionsById']['c1']->evaluatedState);
        self::assertSame(['ans_oob', 'code_oob', 'spec_oob'], $runNonVr['conditionsById']['c1']->applicableSupportingEvidenceIds);

        // Non-expansion (HX01-B Clause 5 / Q-X01 / R9-SEP-03): location=null, manifest=null, and unregistered file stay eligible.
        $vNullLoc = $this->makeVerificationEvidence('v_null_loc', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, null, ['c1']);
        $runNullLoc = $this->runSdaRegressionCase(
            $env50,
            [new ConditionFact('c1', 'null loc', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_null_loc'], [])],
            [$vNullLoc],
            ['c1'],
        );
        self::assertSame([], $runNullLoc['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Satisfied, $runNullLoc['conditionsById']['c1']->evaluatedState);

        $vOobNoManifest = $this->makeVerificationEvidence('v_no_mf', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1']);
        $runNoManifest = $this->runSdaRegressionCase(
            $env50,
            [new ConditionFact('c1', 'no manifest', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_no_mf'], [])],
            [$vOobNoManifest],
            ['c1'],
            clearManifest: true,
        );
        self::assertSame([], $runNoManifest['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Satisfied, $runNoManifest['conditionsById']['c1']->evaluatedState);

        $vUnregistered = $this->makeVerificationEvidence('v_unreg', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8UnregisteredFileLocation(), ['c1']);
        $runUnregistered = $this->runSdaRegressionCase(
            $env50,
            [new ConditionFact('c1', 'unregistered', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_unreg'], [])],
            [$vUnregistered],
            ['c1'],
        );
        self::assertSame([], $runUnregistered['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Satisfied, $runUnregistered['conditionsById']['c1']->evaluatedState);

        // D-F8-05 Option B (C.local.wrongEnvelope / R9-API-02): wrong-snapshot manifest marks positive-use ineligible
        // conservatively without corrupting effectiveConditionScopeById, while formal SDA rejects via InvalidInput.
        $otherSnapshot = $this->f8Snapshot('rev-other');
        $wrongManifest = new AnalysisTargetManifest(
            snapshot: $otherSnapshot,
            files: [new ManifestFileEntry($otherSnapshot, 'src/Fee.php', $this->f8ValidHash(), 50, TargetScopeStatus::InScope)],
            declaredStructureTypes: [StructureType::File, StructureType::Method],
            declaredRelationTypes: [RelationType::Contains],
        );
        $vOk = $this->makeVerificationEvidence('v_ok', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['c1']);
        $runWrongEnv = $this->runSdaRegressionCase(
            $env50,
            [new ConditionFact('c1', 'wrong env', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_ok'], [])],
            [$vOk],
            ['c1'],
            manifestOverride: $wrongManifest,
        );
        $this->assertNoEmptyEffectiveScope($runWrongEnv['applicability']['effectiveConditionScopeById']);
        self::assertSame(['c1'], $runWrongEnv['applicability']['effectiveConditionScopeById']['v_ok']);
        self::assertSame(['v_ok'], $runWrongEnv['applicability']['positiveUseIneligibleIds']);
        self::assertSame(DiagnosisStatus::InvalidInput, $runWrongEnv['result']->status);
    }

    /**
     * SA2-T02: Negative information and conflicts associated with ineligible passed
     * verification records MUST be preserved — including UNSAT contradiction polarity
     * conflict (scoped, unrestricted, and lineCount=0), hypothesis/Perturb conflict
     * projection, same-ID dual polarity clash, and dual-side distinct ineligible records.
     */
    public function test_sa2_t02_ineligible_passed_verification_preserves_negative_info_and_conflicts(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);
        $hypotheses = [
            new DiagnosticHypothesis('hyp.fixed', HypothesisKind::ConfirmedFixedValue, 'Fixed value', ['c1'], [], []),
            new DiagnosticHypothesis('hyp.bug', HypothesisKind::ImplementationBug, 'Bug', [], ['c1'], [DeficiencyCategory::InformationState]),
        ];

        // Scoped OOB passed in UNSAT contradictingEvidenceIds (OBS02-01 / ES-05 / OBS02-10).
        $vScoped = $this->makeVerificationEvidence('v_scoped', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1']);
        $cUnsatScoped = new ConditionFact('c1', 'unsat scoped', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v_scoped']);
        $runScoped = $this->runSdaRegressionCase($env50, [$cUnsatScoped], [$vScoped], ['c1'], $hypotheses);

        self::assertSame(ConditionEvaluationState::Conflict, $runScoped['conditionsById']['c1']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $runScoped['result']->status);
        self::assertSame(['c1'], $runScoped['result']->conflictResolutionConditionIds);
        self::assertSame([], $runScoped['result']->discriminatingConditionIds);
        self::assertSame(HypothesisEvaluationStatus::Conflicted, $runScoped['hypothesesById']['hyp.fixed']->status);
        self::assertSame(HypothesisEvaluationStatus::Conflicted, $runScoped['hypothesesById']['hyp.bug']->status);
        self::assertContains('verification_record_passed_cannot_contradict_condition:c1:v_scoped', $runScoped['result']->evidenceGaps);
        self::assertNotContains('verification_record_location_ineligible_for_positive_support:c1:v_scoped', $runScoped['result']->evidenceGaps);
        $this->assertNoEmptyEffectiveScope($runScoped['applicability']['effectiveConditionScopeById']);
        self::assertSame(['c1'], $runScoped['applicability']['effectiveConditionScopeById']['v_scoped']);
        self::assertSame(['v_scoped'], $runScoped['applicability']['positiveUseIneligibleIds']);

        // Unrestricted OOB passed (applicableConditionIds=[]) preserves null effective scope and UNSAT conflict (OBS02-02).
        $vUnrestricted = $this->makeVerificationEvidence('v_unr', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), []);
        $cUnsatUnr = new ConditionFact('c1', 'unsat unrestricted', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v_unr']);
        $runUnr = $this->runSdaRegressionCase($env50, [$cUnsatUnr], [$vUnrestricted], ['c1']);

        $this->assertNoEmptyEffectiveScope($runUnr['applicability']['effectiveConditionScopeById']);
        self::assertNull($runUnr['applicability']['effectiveConditionScopeById']['v_unr']);
        self::assertSame(['v_unr'], $runUnr['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Conflict, $runUnr['conditionsById']['c1']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $runUnr['result']->status);
        self::assertSame(['c1'], $runUnr['result']->conflictResolutionConditionIds);
        self::assertContains('verification_record_passed_cannot_contradict_condition:c1:v_unr', $runUnr['result']->evidenceGaps);

        // Empty file (lineCount=0) with both SAT support and UNSAT contradiction (R9-SEP-04).
        $env0 = $this->buildF8Environment(lineCount: 0);
        $vEmpty = $this->makeVerificationEvidence(
            id: 'v_empty',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: new SourceRange($this->f8Snapshot(), 'src/Fee.php', 1, 1, $this->f8ValidHash()),
            conditionScope: ['c1', 'c2'],
            targetNodeId: 'file:src/Fee.php',
        );
        $runEmpty = $this->runSdaRegressionCase(
            $env0,
            [
                new ConditionFact('c1', 'sat empty', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_empty'], []),
                new ConditionFact('c2', 'unsat empty', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v_empty']),
            ],
            [$vEmpty],
            ['c1'],
        );
        self::assertSame(['c1', 'c2'], $runEmpty['applicability']['effectiveConditionScopeById']['v_empty']);
        self::assertSame(['v_empty'], $runEmpty['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Unknown, $runEmpty['conditionsById']['c1']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Conflict, $runEmpty['conditionsById']['c2']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $runEmpty['result']->status);

        // Same-ID dual polarity clash (OBS02-14 / R9-POL-07) across SAT, UNSAT, and other-condition-scoped cases.
        foreach (
            [
                'sat_same_id' => [ConditionFact::STATUS_KNOWN_SATISFIED, ['c1']],
                'unsat_same_id' => [ConditionFact::STATUS_KNOWN_UNSATISFIED, ['c1']],
                'other_scope_same_id' => [ConditionFact::STATUS_KNOWN_UNSATISFIED, ['c2']],
            ] as $label => [$status, $scope]
        ) {
            $vClash = $this->makeVerificationEvidence('v_clash', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), $scope);
            $cClash = new ConditionFact('c1', $label, DeficiencyCategory::InformationState, $status, ['v_clash'], ['v_clash']);
            $runClash = $this->runSdaRegressionCase($env50, [$cClash], [$vClash], ['c1']);

            self::assertSame(ConditionEvaluationState::Conflict, $runClash['conditionsById']['c1']->evaluatedState, $label);
            self::assertSame(DiagnosisStatus::Conflict, $runClash['result']->status, $label);
            self::assertContains(
                'same_evidence_id_cited_as_both_supporting_and_contradicting',
                $runClash['conditionsById']['c1']->evaluationNotes,
                $label,
            );
        }

        // Distinct ineligible passed IDs on both sides of UNSAT (F8-ADD-05): v1 excluded from support, v2 triggers polarity conflict.
        $v1 = $this->makeVerificationEvidence('v1', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1']);
        $v2 = $this->makeVerificationEvidence('v2', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1']);
        $cDual = new ConditionFact('c1', 'dual distinct', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, ['v1'], ['v2']);
        $runDual = $this->runSdaRegressionCase($env50, [$cDual], [$v1, $v2], ['c1']);

        self::assertSame(ConditionEvaluationState::Conflict, $runDual['conditionsById']['c1']->evaluatedState);
        self::assertSame([], $runDual['conditionsById']['c1']->applicableSupportingEvidenceIds);
        self::assertContains('verification_record_location_ineligible_for_positive_support:c1:v1', $runDual['result']->evidenceGaps);
        self::assertContains('verification_record_passed_cannot_contradict_condition:c1:v2', $runDual['result']->evidenceGaps);
    }

    /**
     * SA2-T03: Coexistence of ineligible passed verification records with valid/OOB
     * failed verification records MUST NOT produce spurious DeficiencyConfirmed
     * (CE-R8-03 / OBS02-07 / R9-POL-01 / R9-POL-05 / R9-POL-08), while preserving
     * legitimate DeficiencyConfirmed when only support has ineligible passed (OBS02-12).
     */
    public function test_sa2_t03_coexistence_with_failed_evidence_prevents_spurious_deficiency_confirmed(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);

        // UNSAT contradicting=[v_oob_passed, f_valid_failed] MUST stay Conflict with empty confirmed deficiencies (OBS02-07 / CE-R8-03).
        $vOob = $this->makeVerificationEvidence('v_oob', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1']);
        $fOk = $this->makeVerificationEvidence('f_ok', DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, $this->f8InRangeLocation(), ['c1']);
        $cUnsatCoexist = new ConditionFact('c1', 'coexist', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v_oob', 'f_ok']);
        $runCoexist = $this->runSdaRegressionCase($env50, [$cUnsatCoexist], [$vOob, $fOk], ['c1']);

        self::assertSame(ConditionEvaluationState::Conflict, $runCoexist['conditionsById']['c1']->evaluatedState);
        self::assertSame(['f_ok'], $runCoexist['conditionsById']['c1']->applicableContradictingEvidenceIds);
        self::assertNotSame(DiagnosisStatus::DeficiencyConfirmed, $runCoexist['result']->status);
        self::assertSame(DiagnosisStatus::Conflict, $runCoexist['result']->status);
        self::assertSame([], $runCoexist['result']->confirmedDeficiencies);
        self::assertSame(['c1'], $runCoexist['result']->conflictResolutionConditionIds);
        self::assertContains('verification_record_passed_cannot_contradict_condition:c1:v_oob', $runCoexist['result']->evidenceGaps);
        $this->assertNoEmptyEffectiveScope($runCoexist['applicability']['effectiveConditionScopeById']);
        self::assertSame(['v_oob'], $runCoexist['applicability']['positiveUseIneligibleIds']);

        // SAT supporting=[v_oob_passed, f_oob_failed] MUST preserve failed polarity conflict and never put failed in positiveUseIneligibleIds (R9-POL-05 / OBS02-13).
        $fOob = $this->makeVerificationEvidence('f_oob', DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, $this->f8OutOfBoundsLocation(), ['c1']);
        $cSatCoexist = new ConditionFact('c1', 'sat coexist', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_oob', 'f_oob'], []);
        $runSatCoexist = $this->runSdaRegressionCase($env50, [$cSatCoexist], [$vOob, $fOob], ['c1']);

        self::assertSame(['v_oob'], $runSatCoexist['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Conflict, $runSatCoexist['conditionsById']['c1']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $runSatCoexist['result']->status);
        self::assertSame([], $runSatCoexist['result']->confirmedDeficiencies);
        self::assertContains('verification_record_failed_cannot_support_condition:c1:f_oob', $runSatCoexist['result']->evidenceGaps);

        // Direct Stage 3 loop order verification (R9-POL-01): Step 3 (failed polarity) runs strictly before Step 4 (positiveUseIneligibleIds).
        $cDirect = new ConditionFact('c1', 'direct order', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['f_oob'], []);
        $ceDirect = DiagnosisEvaluators::evaluateConditions([$cDirect], ['f_oob' => $fOob], ['f_oob' => ['c1']], ['f_oob']);
        self::assertSame(ConditionEvaluationState::Conflict, $ceDirect['evaluatedById']['c1']->evaluatedState);
        self::assertContains('asserted_satisfied_contradicts_failed_verification_record', $ceDirect['evaluatedById']['c1']->evaluationNotes);
        self::assertContains('verification_record_failed_cannot_support_condition:c1:f_oob', $ceDirect['gaps']);
        self::assertNotContains('verification_record_location_ineligible_for_positive_support:c1:f_oob', $ceDirect['gaps']);

        // Contrast control (OBS02-12): UNSAT supporting=[v_oob_passed], contradicting=[f_ok] legitimately confirms deficiency.
        $cControl = new ConditionFact('c1', 'legit unsat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, ['v_oob'], ['f_ok']);
        $runControl = $this->runSdaRegressionCase($env50, [$cControl], [$vOob, $fOk], ['c1']);
        self::assertSame(ConditionEvaluationState::Unsatisfied, $runControl['conditionsById']['c1']->evaluatedState);
        self::assertSame([], $runControl['conditionsById']['c1']->applicableSupportingEvidenceIds);
        self::assertSame(['f_ok'], $runControl['conditionsById']['c1']->applicableContradictingEvidenceIds);
        self::assertSame(DiagnosisStatus::DeficiencyConfirmed, $runControl['result']->status);
        self::assertSame([DeficiencyCategory::InformationState], $runControl['result']->confirmedDeficiencies);

        // Non-binary verification outcomes (inconclusive / unknown) with OOB locations do not enter positiveUseIneligibleIds (R9-POL-08).
        $vInc = $this->makeVerificationEvidence('v_inc', DiagnosisEvidence::VERIFICATION_OUTCOME_INCONCLUSIVE, $this->f8OutOfBoundsLocation(), ['c_sup', 'c_con']);
        $vUnk = $this->makeVerificationEvidence('v_unk', DiagnosisEvidence::VERIFICATION_OUTCOME_UNKNOWN, $this->f8OutOfBoundsLocation(), ['c_sup', 'c_con']);
        $runNonBinary = $this->runSdaRegressionCase(
            $env50,
            [
                new ConditionFact('c_sup', 'sup', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_inc', 'v_unk'], []),
                new ConditionFact('c_con', 'con', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v_inc', 'v_unk']),
            ],
            [$vInc, $vUnk],
            ['c_sup'],
        );
        self::assertSame([], $runNonBinary['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Unknown, $runNonBinary['conditionsById']['c_sup']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $runNonBinary['conditionsById']['c_con']->evaluatedState);
        self::assertNotContains('verification_record_location_ineligible_for_positive_use:v_inc', $runNonBinary['applicability']['gaps']);
        self::assertNotContains('verification_record_location_ineligible_for_positive_use:v_unk', $runNonBinary['applicability']['gaps']);
    }

    /**
     * SA2-T04: Cross-condition spillover MUST NOT resurrect ineligible or out-of-scope
     * evidence, nor corrupt original effectiveConditionScopeById (OBS02-04 / CE-R8-06 /
     * F8-ADD-03 / F8-ADD-04 / R9-SEP-01 / R9-POL-03 / R9-PROJ-01d).
     */
    public function test_sa2_t04_cross_condition_spillover_does_not_resurrect_or_leak_ineligible_evidence(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);

        // Supporting side across 2 conditions (F8-ADD-03): v scoped to ['c2'] cited by c1(SAT) and c2(SAT).
        $vScopedC2 = $this->makeVerificationEvidence('v_c2', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c2']);
        $runSupSplit = $this->runSdaRegressionCase(
            $env50,
            [
                new ConditionFact('c1', 'other cond', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_c2'], []),
                new ConditionFact('c2', 'scoped cond', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_c2'], []),
            ],
            [$vScopedC2],
            ['c1', 'c2'],
        );
        self::assertSame(ConditionEvaluationState::Unknown, $runSupSplit['conditionsById']['c1']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $runSupSplit['conditionsById']['c2']->evaluatedState);
        self::assertContains('evidence_not_scoped_to_condition:c1:v_c2', $runSupSplit['result']->evidenceGaps);
        self::assertNotContains('verification_record_location_ineligible_for_positive_support:c1:v_c2', $runSupSplit['result']->evidenceGaps);
        self::assertContains('verification_record_location_ineligible_for_positive_support:c2:v_c2', $runSupSplit['result']->evidenceGaps);
        self::assertNotContains('evidence_not_scoped_to_condition:c2:v_c2', $runSupSplit['result']->evidenceGaps);
        $this->assertNoEmptyEffectiveScope($runSupSplit['applicability']['effectiveConditionScopeById']);
        self::assertSame(['c2'], $runSupSplit['applicability']['effectiveConditionScopeById']['v_c2']);
        self::assertSame(['v_c2'], $runSupSplit['applicability']['positiveUseIneligibleIds']);

        // Contradicting side across 2 conditions (OBS02-04 / F8-ADD-04 / CE-R8-06): c1 stays Unknown (not_scoped), c2 is Conflict.
        $runConSplit = $this->runSdaRegressionCase(
            $env50,
            [
                new ConditionFact('c1', 'other unsat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v_c2']),
                new ConditionFact('c2', 'scoped unsat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['v_c2']),
            ],
            [$vScopedC2],
            ['c1', 'c2'],
        );
        self::assertSame(['c2'], $runConSplit['applicability']['effectiveConditionScopeById']['v_c2']);
        self::assertSame(ConditionEvaluationState::Unknown, $runConSplit['conditionsById']['c1']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Conflict, $runConSplit['conditionsById']['c2']->evaluatedState);
        self::assertContains('evidence_not_scoped_to_condition:c1:v_c2', $runConSplit['result']->evidenceGaps);
        self::assertNotContains('verification_record_passed_cannot_contradict_condition:c1:v_c2', $runConSplit['result']->evidenceGaps);
        self::assertNotContains('verification_record_location_ineligible_for_positive_support:c1:v_c2', $runConSplit['result']->evidenceGaps);
        self::assertContains('verification_record_passed_cannot_contradict_condition:c2:v_c2', $runConSplit['result']->evidenceGaps);
        self::assertSame(['c2'], $runConSplit['result']->conflictResolutionConditionIds);

        // Base-inapplicable evidence (wrong target node, R9-SEP-01 / R9-POL-03) stays completely excluded and never enters positiveUseIneligibleIds.
        $vUnr = $this->makeVerificationEvidence('v_unr', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), []);
        $vScoped = $this->makeVerificationEvidence('v_scoped', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1', 'c2']);
        $vBadNode = $this->makeVerificationEvidence('v_bad_node', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1'], targetNodeId: 'method:Other::nope');
        $wScoped = $this->makeVerificationEvidence('w_scoped', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['c1']);
        $fOob = $this->makeVerificationEvidence('f_oob', DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, $this->f8OutOfBoundsLocation(), ['c2']);

        $runStates = $this->runSdaRegressionCase(
            $env50,
            [
                new ConditionFact('c1', 'c1', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_bad_node'], []),
            ],
            [$vUnr, $vScoped, $vBadNode, $wScoped, $fOob],
            ['c1'],
        );
        $this->assertNoEmptyEffectiveScope($runStates['applicability']['effectiveConditionScopeById']);
        self::assertArrayHasKey('v_unr', $runStates['applicability']['effectiveConditionScopeById']);
        self::assertNull($runStates['applicability']['effectiveConditionScopeById']['v_unr']);
        self::assertSame(['c1', 'c2'], $runStates['applicability']['effectiveConditionScopeById']['v_scoped']);
        self::assertArrayNotHasKey('v_bad_node', $runStates['applicability']['applicableById']);
        self::assertArrayNotHasKey('v_bad_node', $runStates['applicability']['effectiveConditionScopeById']);
        self::assertSame(['v_scoped', 'v_unr'], $runStates['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Unknown, $runStates['conditionsById']['c1']->evaluatedState);
        self::assertContains('condition_references_inapplicable_evidence:c1:v_bad_node', $runStates['result']->evidenceGaps);

        // Two-condition isolation (R9-PROJ-01d): c1(SAT, sup=[v_oob]) stays Unknown while c2(UNSAT, con=[f_ok]) cleanly confirms deficiency.
        $vC1 = $this->makeVerificationEvidence('v_c1', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1']);
        $fC2 = $this->makeVerificationEvidence('f_c2', DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, $this->f8InRangeLocation(), ['c2']);
        $hyps2 = [
            new DiagnosticHypothesis('hyp.fixed', HypothesisKind::ConfirmedFixedValue, 'Fixed', ['c1', 'c2'], [], []),
            new DiagnosticHypothesis('hyp.bug', HypothesisKind::ImplementationBug, 'Bug', [], ['c2'], [DeficiencyCategory::InformationState]),
        ];
        $runIso = $this->runSdaRegressionCase(
            $env50,
            [
                new ConditionFact('c1', 'c1', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_c1'], []),
                new ConditionFact('c2', 'c2', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['f_c2']),
            ],
            [$vC1, $fC2],
            ['c1', 'c2'],
            $hyps2,
        );
        self::assertSame(ConditionEvaluationState::Unknown, $runIso['conditionsById']['c1']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unsatisfied, $runIso['conditionsById']['c2']->evaluatedState);
        self::assertSame(DiagnosisStatus::DeficiencyConfirmed, $runIso['result']->status);
        self::assertSame([DeficiencyCategory::InformationState], $runIso['result']->confirmedDeficiencies);
        self::assertSame([], $runIso['result']->conflictResolutionConditionIds);
        self::assertSame(HypothesisEvaluationStatus::Refuted, $runIso['hypothesesById']['hyp.fixed']->status);
        self::assertSame(HypothesisEvaluationStatus::Undetermined, $runIso['hypothesesById']['hyp.bug']->status);
    }

    /**
     * SA2-T05: Independent eligible evidence MUST retain its legitimate effect even
     * when coexisting with ineligible passed records — across direct SAT support,
     * SAT with ineligible contradiction, UNSAT dual-polarity with witness+failed,
     * Pass 2 carry-forward with witness, and non-verification specification tolerance.
     */
    public function test_sa2_t05_independent_eligible_evidence_preserves_legitimate_judgment(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);

        $vOob = $this->makeVerificationEvidence('v_oob', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1']);
        $vOob2 = $this->makeVerificationEvidence('v_oob2', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['c1']);
        $wOk = $this->makeVerificationEvidence('w_ok', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['c1']);
        $fOk = $this->makeVerificationEvidence('f_ok', DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, $this->f8InRangeLocation(), ['c1']);

        // 1) SAT with [v_oob, w_ok] resolves cleanly via w_ok while excluding v_oob (H.51.0.1.K).
        $cSatWitness = new ConditionFact('c1', 'sat witness', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v_oob', 'w_ok'], []);
        $runWitness = $this->runSdaRegressionCase($env50, [$cSatWitness], [$vOob, $wOk], ['c1']);

        self::assertSame(['v_oob'], $runWitness['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Satisfied, $runWitness['conditionsById']['c1']->evaluatedState);
        self::assertSame(['w_ok'], $runWitness['conditionsById']['c1']->applicableSupportingEvidenceIds);
        self::assertSame(['v_oob'], $runWitness['conditionsById']['c1']->inapplicableEvidenceIds);
        self::assertSame(DiagnosisStatus::Resolved, $runWitness['result']->status);

        // 2) SAT with sup=[w_ok], con=[v_oob] remains Satisfied/Resolved while recording passed_cannot_contradict (R9-POL-06).
        $cSatConOob = new ConditionFact('c1', 'sat con oob', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['w_ok'], ['v_oob']);
        $runSatConOob = $this->runSdaRegressionCase($env50, [$cSatConOob], [$vOob, $wOk], ['c1']);

        self::assertSame(ConditionEvaluationState::Satisfied, $runSatConOob['conditionsById']['c1']->evaluatedState);
        self::assertSame(['w_ok'], $runSatConOob['conditionsById']['c1']->applicableSupportingEvidenceIds);
        self::assertSame([], $runSatConOob['conditionsById']['c1']->applicableContradictingEvidenceIds);
        self::assertSame(DiagnosisStatus::Resolved, $runSatConOob['result']->status);
        self::assertContains('verification_record_passed_cannot_contradict_condition:c1:v_oob', $runSatConOob['result']->evidenceGaps);

        // 3) UNSAT with sup=[v_oob, w_ok], con=[v_oob2, f_ok] preserves w_ok, f_ok, and Conflict (F8-ADD-06 / R9-POL-04).
        $cFullMix = new ConditionFact('c1', 'full mix', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, ['v_oob', 'w_ok'], ['v_oob2', 'f_ok']);
        $runFullMix = $this->runSdaRegressionCase($env50, [$cFullMix], [$vOob, $vOob2, $wOk, $fOk], ['c1']);

        self::assertSame(ConditionEvaluationState::Conflict, $runFullMix['conditionsById']['c1']->evaluatedState);
        self::assertSame(['w_ok'], $runFullMix['conditionsById']['c1']->applicableSupportingEvidenceIds);
        self::assertSame(['f_ok'], $runFullMix['conditionsById']['c1']->applicableContradictingEvidenceIds);
        self::assertSame(DiagnosisStatus::Conflict, $runFullMix['result']->status);
        self::assertSame([], $runFullMix['result']->confirmedDeficiencies);
        self::assertSame(['c1'], $runFullMix['result']->conflictResolutionConditionIds);

        // 4) Pass 2 carry-forward with ineligible origin + eligible reply + independent witness w_ok resolves cleanly (R9-REV-05).
        $revOk = $this->makeVerificationEvidence(
            id: 'rev_ok',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8InRangeLocation(),
            conditionScope: ['c1'],
            reverifiedEvidenceId: 'orig_oob',
        );
        $origOob = $this->makeVerificationEvidence(
            id: 'orig_oob',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8OutOfBoundsLocation(),
            conditionScope: ['c1'],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: 'rev_ok',
            boundSnapshot: $this->f8Snapshot(),
        );
        $cCarryWitness = new ConditionFact('c1', 'carry witness', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['orig_oob', 'w_ok'], []);
        $runCarryWitness = $this->runSdaRegressionCase($env50, [$cCarryWitness], [$revOk, $origOob, $wOk], ['c1']);

        self::assertSame(['orig_oob'], $runCarryWitness['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Satisfied, $runCarryWitness['conditionsById']['c1']->evaluatedState);
        self::assertSame(['w_ok'], $runCarryWitness['conditionsById']['c1']->applicableSupportingEvidenceIds);
        self::assertSame(DiagnosisStatus::Resolved, $runCarryWitness['result']->status);

        // 5) Direct Stage 3 non-verification_record tolerance (R9-POL-02): specification is never blocked by positiveUseIneligibleIds.
        $spec = new DiagnosisEvidence('spec_1', DiagnosisEvidence::KIND_SPECIFICATION, 'spec', $this->f8Snapshot(), $this->f8InRangeLocation(), 'method:Fee::calc', applicableConditionIds: ['c1']);
        $cSpec = new ConditionFact('c1', 'spec', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['spec_1'], []);
        $ceSpec = DiagnosisEvaluators::evaluateConditions([$cSpec], ['spec_1' => $spec], ['spec_1' => ['c1']], ['spec_1']);
        self::assertSame(ConditionEvaluationState::Satisfied, $ceSpec['evaluatedById']['c1']->evaluatedState);
        self::assertSame(['spec_1'], $ceSpec['evaluatedById']['c1']->applicableSupportingEvidenceIds);
    }

    /**
     * SA2-T06: An ineligible reply verification record MUST NOT resurrect any carry-forward
     * origin (neither specification nor verification_record, neither on SAT nor UNSAT).
     * Also verifies multi-hop carry-forward rejection (R9-REV-03) and conflicting OOB failed
     * reply blocking (R9-REV-04 / R5-01/02).
     */
    public function test_sa2_t06_ineligible_reply_prevents_carry_forward_origin_resurrection(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);

        // 1) Ineligible OOB passed reply attempting to revalidate specification and verification_record origins (F8-ADD-08 / R9-REV-02).
        $revSpec = $this->makeVerificationEvidence(
            id: 'rev_spec_oob',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8OutOfBoundsLocation(),
            conditionScope: ['c_sat', 'c_unsat'],
            reverifiedEvidenceId: 'orig_spec',
        );
        $origSpec = new DiagnosisEvidence(
            id: 'orig_spec',
            kind: DiagnosisEvidence::KIND_SPECIFICATION,
            summary: 'carry-forward spec',
            boundSnapshot: null,
            location: $this->f8InRangeLocation(),
            targetNodeId: 'method:Fee::calc',
            applicableConditionIds: ['c_sat', 'c_unsat'],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: 'rev_spec_oob',
        );

        $revVr = $this->makeVerificationEvidence(
            id: 'rev_vr_oob',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8OutOfBoundsLocation(),
            conditionScope: ['c_sat', 'c_unsat'],
            reverifiedEvidenceId: 'orig_vr',
        );
        $origVr = $this->makeVerificationEvidence(
            id: 'orig_vr',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8InRangeLocation(),
            conditionScope: ['c_sat', 'c_unsat'],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: 'rev_vr_oob',
        );

        $runIneligReply = $this->runSdaRegressionCase(
            $env50,
            [
                new ConditionFact('c_sat', 'sat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['orig_spec', 'orig_vr'], []),
                new ConditionFact('c_unsat', 'unsat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['orig_spec', 'orig_vr']),
            ],
            [$revSpec, $origSpec, $revVr, $origVr],
            ['c_sat'],
        );

        self::assertSame(ConditionEvaluationState::Unknown, $runIneligReply['conditionsById']['c_sat']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $runIneligReply['conditionsById']['c_unsat']->evaluatedState);
        self::assertContains('condition_references_inapplicable_evidence:c_sat:orig_spec', $runIneligReply['result']->evidenceGaps);
        self::assertContains('condition_references_inapplicable_evidence:c_unsat:orig_vr', $runIneligReply['result']->evidenceGaps);
        self::assertNotSame(DiagnosisStatus::Resolved, $runIneligReply['result']->status);
        self::assertNotSame(DiagnosisStatus::Conflict, $runIneligReply['result']->status);
        $this->assertNoEmptyEffectiveScope($runIneligReply['applicability']['effectiveConditionScopeById']);
        self::assertSame(['rev_spec_oob', 'rev_vr_oob'], array_keys($runIneligReply['applicability']['applicableById']));
        self::assertSame(['rev_spec_oob', 'rev_vr_oob'], $runIneligReply['applicability']['positiveUseIneligibleIds']);
        self::assertArrayNotHasKey('orig_spec', $runIneligReply['applicability']['applicableById']);
        self::assertArrayNotHasKey('orig_vr', $runIneligReply['applicability']['applicableById']);
        self::assertArrayNotHasKey('orig_spec', $runIneligReply['applicability']['effectiveConditionScopeById']);
        self::assertArrayNotHasKey('orig_vr', $runIneligReply['applicability']['effectiveConditionScopeById']);
        self::assertSame(
            'carry_forward_reverification_inapplicable_or_failed',
            $runIneligReply['applicability']['inapplicableReasons']['orig_spec'],
        );
        self::assertSame(
            'carry_forward_reverification_inapplicable_or_failed',
            $runIneligReply['applicability']['inapplicableReasons']['orig_vr'],
        );

        // 2) Multi-hop carry-forward chain (z_orig -> a_mid -> rev, R9-REV-03) MUST remain blocked.
        $revDirect = $this->makeVerificationEvidence('rev', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['c1'], reverifiedEvidenceId: 'a_mid');
        $aMid = $this->makeVerificationEvidence(
            id: 'a_mid',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8InRangeLocation(),
            conditionScope: ['c1'],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: 'rev',
            reverifiedEvidenceId: 'z_orig',
        );
        $zOrig = $this->makeVerificationEvidence(
            id: 'z_orig',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8InRangeLocation(),
            conditionScope: ['c1'],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: 'a_mid',
        );
        $runChain = $this->runSdaRegressionCase(
            $env50,
            [new ConditionFact('c1', 'chain', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['z_orig'], [])],
            [$zOrig, $aMid, $revDirect],
            ['c1'],
        );
        self::assertSame(['a_mid', 'rev'], array_keys($runChain['applicability']['applicableById']));
        self::assertSame('carry_forward_reverification_inapplicable_or_failed', $runChain['applicability']['inapplicableReasons']['z_orig']);
        self::assertSame(ConditionEvaluationState::Unknown, $runChain['conditionsById']['c1']->evaluatedState);

        // 3) Conflicting OOB failed reply blocks carry-forward when overlapping scope, but allows when disjoint (R9-REV-04).
        $revPass = $this->makeVerificationEvidence('rev_pass', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['c2'], reverifiedEvidenceId: 'orig_cf');
        $origCf = $this->makeVerificationEvidence(
            id: 'orig_cf',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8InRangeLocation(),
            conditionScope: ['c2'],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: 'rev_pass',
        );
        $fOverlap = $this->makeVerificationEvidence('f_overlap', DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, $this->f8OutOfBoundsLocation(), ['c2'], reverifiedEvidenceId: 'orig_cf');
        $fDisjoint = $this->makeVerificationEvidence('f_disjoint', DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, $this->f8OutOfBoundsLocation(), ['c9'], reverifiedEvidenceId: 'orig_cf');

        $runOverlap = $this->runSdaRegressionCase(
            $env50,
            [new ConditionFact('c2', 'overlap', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['orig_cf'], [])],
            [$revPass, $origCf, $fOverlap],
            ['c2'],
        );
        self::assertArrayNotHasKey('orig_cf', $runOverlap['applicability']['applicableById']);
        self::assertSame('carry_forward_reverification_conflicting_failed_record', $runOverlap['applicability']['inapplicableReasons']['orig_cf']);
        self::assertSame(ConditionEvaluationState::Unknown, $runOverlap['conditionsById']['c2']->evaluatedState);

        $runDisjoint = $this->runSdaRegressionCase(
            $env50,
            [new ConditionFact('c2', 'disjoint', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['orig_cf'], [])],
            [$revPass, $origCf, $fDisjoint],
            ['c2'],
        );
        self::assertArrayHasKey('orig_cf', $runDisjoint['applicability']['applicableById']);
        self::assertSame(['c2'], $runDisjoint['applicability']['effectiveConditionScopeById']['orig_cf']);
        self::assertSame(ConditionEvaluationState::Satisfied, $runDisjoint['conditionsById']['c2']->evaluatedState);
    }

    /**
     * SA2-T07: Eligible reply + location-ineligible passed origin MUST preserve exact
     * intersected effectiveConditionScopeById (never []), restrict positive support via
     * positiveUseIneligibleIds, block out-of-intersection conditions with not_scoped,
     * and preserve UNSAT negative polarity conflict inside the intersection
     * (OBS02-09 / CE-R8-04 / F8-ADD-07 / R9-REV-01).
     */
    public function test_sa2_t07_eligible_reply_and_ineligible_origin_preserves_scope_and_negative_conflict(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);

        // 1) Partial intersection (R9-REV-01): rev=['c1','c2','c2b'] ∩ orig(OOB)=['c2','c2b','c3'] => ['c2','c2b'].
        $rev = $this->makeVerificationEvidence(
            id: 'rev',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8InRangeLocation(),
            conditionScope: ['c1', 'c2', 'c2b'],
            reverifiedEvidenceId: 'orig',
        );
        $orig = $this->makeVerificationEvidence(
            id: 'orig',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8OutOfBoundsLocation(),
            conditionScope: ['c2', 'c2b', 'c3'],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: 'rev',
        );

        $runIntersect = $this->runSdaRegressionCase(
            $env50,
            [
                new ConditionFact('c1', 'only in rev', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['orig']),
                new ConditionFact('c2', 'in intersection unsat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['orig']),
                new ConditionFact('c2b', 'in intersection sat', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['orig'], []),
                new ConditionFact('c3', 'only in orig', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['orig']),
            ],
            [$rev, $orig],
            ['c2b'],
        );

        self::assertSame(ConditionEvaluationState::Unknown, $runIntersect['conditionsById']['c1']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Conflict, $runIntersect['conditionsById']['c2']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $runIntersect['conditionsById']['c2b']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $runIntersect['conditionsById']['c3']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $runIntersect['result']->status);
        self::assertSame(['c2'], $runIntersect['result']->conflictResolutionConditionIds);
        self::assertContains('evidence_not_scoped_to_condition:c1:orig', $runIntersect['result']->evidenceGaps);
        self::assertContains('verification_record_passed_cannot_contradict_condition:c2:orig', $runIntersect['result']->evidenceGaps);
        self::assertContains('verification_record_location_ineligible_for_positive_support:c2b:orig', $runIntersect['result']->evidenceGaps);
        self::assertContains('evidence_not_scoped_to_condition:c3:orig', $runIntersect['result']->evidenceGaps);
        $this->assertNoEmptyEffectiveScope($runIntersect['applicability']['effectiveConditionScopeById']);
        self::assertSame(['c2', 'c2b'], $runIntersect['applicability']['effectiveConditionScopeById']['orig']);
        self::assertSame(['orig'], $runIntersect['applicability']['positiveUseIneligibleIds']);

        // 2) Unrestricted origin ([]) + scoped eligible reply (['c1']) (OBS02-09 / F8-ADD-07).
        $revC1 = $this->makeVerificationEvidence(
            id: 'rev_c1',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8InRangeLocation(),
            conditionScope: ['c1'],
            reverifiedEvidenceId: 'orig_unr',
        );
        $origUnr = $this->makeVerificationEvidence(
            id: 'orig_unr',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8OutOfBoundsLocation(),
            conditionScope: [],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: 'rev_c1',
        );
        $runUnrOrig = $this->runSdaRegressionCase(
            $env50,
            [
                new ConditionFact('c1', 'in rev scope', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['orig_unr']),
                new ConditionFact('c2', 'outside rev scope', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['orig_unr']),
            ],
            [$revC1, $origUnr],
            ['c1'],
        );

        $this->assertNoEmptyEffectiveScope($runUnrOrig['applicability']['effectiveConditionScopeById']);
        self::assertSame(['c1'], $runUnrOrig['applicability']['effectiveConditionScopeById']['orig_unr']);
        self::assertSame(['orig_unr'], $runUnrOrig['applicability']['positiveUseIneligibleIds']);
        self::assertSame(ConditionEvaluationState::Conflict, $runUnrOrig['conditionsById']['c1']->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $runUnrOrig['conditionsById']['c2']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $runUnrOrig['result']->status);
        self::assertSame(['c1'], $runUnrOrig['result']->conflictResolutionConditionIds);
        self::assertContains('verification_record_passed_cannot_contradict_condition:c1:orig_unr', $runUnrOrig['result']->evidenceGaps);
        self::assertContains('evidence_not_scoped_to_condition:c2:orig_unr', $runUnrOrig['result']->evidenceGaps);
    }

    /**
     * SA2-T08: Numeric-string identifiers "7" and "07" (plus "0", "-1", "-01") MUST
     * remain strictly distinct string identities across positiveUseIneligibleIds
     * generation, lookup, Stage 3 evaluation, and Pass 2 revalidation (R6-01 /
     * F8-ADD-02 / R9-ID-01 / R9-ID-02 / R9-REV-06).
     */
    public function test_sa2_t08_numeric_string_identifiers_7_and_07_remain_strictly_distinct(): void
    {
        $env50 = $this->buildF8Environment(lineCount: 50);

        // 1) Full numeric-string ID matrix with condition-ID × evidence-ID intersection (R9-ID-01 / F8-ADD-02).
        $evidences = [
            $this->makeVerificationEvidence('7', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['7']),
            $this->makeVerificationEvidence('07', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['07']),
            $this->makeVerificationEvidence('0', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['0']),
            $this->makeVerificationEvidence('-1', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), ['-1']),
            $this->makeVerificationEvidence('-01', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8OutOfBoundsLocation(), []),
            $this->makeVerificationEvidence('ev_alpha', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['7']),
        ];
        $conditions = [
            new ConditionFact('7', 'c 7', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['7', 'ev_alpha'], []),
            new ConditionFact('07', 'c 07', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['7', '07'], []),
            new ConditionFact('0', 'c 0', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['0'], []),
            new ConditionFact('-1', 'c -1', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['-1']),
        ];

        $runId = $this->runSdaRegressionCase($env50, $conditions, $evidences, ['7']);

        $cond7 = $this->evaluatedCondition($runId['conditionsById'], '7');
        $cond07 = $this->evaluatedCondition($runId['conditionsById'], '07');
        $cond0 = $this->evaluatedCondition($runId['conditionsById'], '0');
        $condNeg1 = $this->evaluatedCondition($runId['conditionsById'], '-1');

        self::assertSame(ConditionEvaluationState::Satisfied, $cond7->evaluatedState);
        self::assertSame(['ev_alpha'], $cond7->applicableSupportingEvidenceIds);
        self::assertSame(['7'], $cond7->inapplicableEvidenceIds);
        self::assertSame('string', gettype($cond7->inapplicableEvidenceIds[0]));

        self::assertSame(ConditionEvaluationState::Unknown, $cond07->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $cond0->evaluatedState);
        self::assertSame(ConditionEvaluationState::Conflict, $condNeg1->evaluatedState);

        self::assertContains('verification_record_location_ineligible_for_positive_support:7:7', $runId['result']->evidenceGaps);
        self::assertContains('evidence_not_scoped_to_condition:07:7', $runId['result']->evidenceGaps);
        self::assertContains('verification_record_location_ineligible_for_positive_support:07:07', $runId['result']->evidenceGaps);
        self::assertContains('verification_record_location_ineligible_for_positive_support:0:0', $runId['result']->evidenceGaps);
        self::assertContains('verification_record_passed_cannot_contradict_condition:-1:-1', $runId['result']->evidenceGaps);

        $ineligible = $runId['applicability']['positiveUseIneligibleIds'];
        self::assertSame(['-01', '-1', '0', '07', '7'], $ineligible);
        foreach ($ineligible as $id) {
            self::assertSame('string', gettype($id));
        }

        // 2) Direct Stage 3 lookup with duplicates & empty string where "7" is ineligible and "07" is eligible (R9-ID-02).
        $directEvidenceList = [
            $this->makeVerificationEvidence('0', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['0']),
            $this->makeVerificationEvidence('7', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['7']),
            $this->makeVerificationEvidence('07', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['07']),
            $this->makeVerificationEvidence('-1', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['-1']),
        ];
        $directConds = [
            new ConditionFact('0', 'c 0', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['0'], []),
            new ConditionFact('7', 'c 7', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['7'], []),
            new ConditionFact('07', 'c 07', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['07'], []),
            new ConditionFact('-1', 'c -1', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['-1'], []),
        ];
        $directRun = $this->runSdaRegressionCase($env50, $directConds, $directEvidenceList, ['7']);
        $ce = DiagnosisEvaluators::evaluateConditions(
            $directConds,
            $directRun['applicability']['applicableById'],
            $directRun['applicability']['effectiveConditionScopeById'],
            ['7', '7', '', '0', '-1', '-1'],
        );

        self::assertSame(ConditionEvaluationState::Unknown, $this->evaluatedCondition($ce['evaluatedById'], '0')->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $this->evaluatedCondition($ce['evaluatedById'], '7')->evaluatedState);
        self::assertSame(ConditionEvaluationState::Satisfied, $this->evaluatedCondition($ce['evaluatedById'], '07')->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $this->evaluatedCondition($ce['evaluatedById'], '-1')->evaluatedState);

        // 3) Pass 2 carry-forward with numeric-string IDs: orig="07" (['07','7']) × eligible rev="7" (['7']) (R9-REV-06).
        $rev7 = $this->makeVerificationEvidence('7', DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, $this->f8InRangeLocation(), ['7'], reverifiedEvidenceId: '07');
        $orig07 = $this->makeVerificationEvidence(
            id: '07',
            outcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            location: $this->f8OutOfBoundsLocation(),
            conditionScope: ['07', '7'],
            crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD,
            reverificationEvidenceId: '7',
        );
        $runPass2Id = $this->runSdaRegressionCase(
            $env50,
            [
                new ConditionFact('07', 'c 07', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['07'], []),
                new ConditionFact('7', 'c 7', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['07'], []),
            ],
            [$rev7, $orig07],
            ['7'],
        );

        self::assertSame(ConditionEvaluationState::Unknown, $this->evaluatedCondition($runPass2Id['conditionsById'], '07')->evaluatedState);
        self::assertSame(ConditionEvaluationState::Unknown, $this->evaluatedCondition($runPass2Id['conditionsById'], '7')->evaluatedState);
        self::assertContains('evidence_not_scoped_to_condition:07:07', $runPass2Id['result']->evidenceGaps);
        self::assertContains('verification_record_location_ineligible_for_positive_support:7:07', $runPass2Id['result']->evidenceGaps);
        self::assertSame(['7'], $runPass2Id['applicability']['effectiveConditionScopeById']['07']);
        self::assertSame(['07'], $runPass2Id['applicability']['positiveUseIneligibleIds']);
        self::assertSame('string', gettype($runPass2Id['applicability']['positiveUseIneligibleIds'][0]));
    }
}
