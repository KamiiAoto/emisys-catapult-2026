<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Atlas\AtlasAdoptionEvaluation;
use App\MosaicCode\Atlas\AtlasAdoptionRecord;
use App\MosaicCode\Atlas\AtlasDiagnosisBundle;
use App\MosaicCode\Atlas\AtlasFactRecord;
use App\MosaicCode\Atlas\AtlasFeatureObservation;
use App\MosaicCode\Atlas\AtlasPatternEvaluation;
use App\MosaicCode\Atlas\AtlasPatternRegistry;
use App\MosaicCode\Atlas\AtlasPatternRule;
use App\MosaicCode\Atlas\FeatureOrigin;
use App\MosaicCode\Atlas\ResolutionConditionBasis;
use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisStatus;
use App\MosaicCode\Diagnosis\DiagnosisSubjectBinding;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\HypothesisSemanticRole as Role;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsF8KernelRegressionFixture;

final class AtlasF2SemanticRegressionTest extends TestCase
{
    use BuildsF8KernelRegressionFixture;

    private function claim(string $id, Role $role = Role::Unspecified, array $required = ['c'], bool $legacy = false): DiagnosticHypothesis
    {
        return new DiagnosticHypothesis($id, HypothesisKind::ConfirmedFixedValue, 'same assertion', $required,
            isDefectDeniedByFixedValue: $legacy, semanticRole: $role);
    }

    private function diagnose(array $claims, bool $known = true, bool $partial = false): AtlasDiagnosisBundle
    {
        $env = $this->buildF8Environment(partialCoverage: $partial);
        $evidence = [$this->makeVerificationEvidence('w_ok', 'passed', $this->f8InRangeLocation(), ['c'])];
        if ($partial) {
            $evidence[] = $this->makeVerificationEvidence('v_oob', 'passed', $this->f8OutOfBoundsLocation(), ['c']);
            $claims[] = new DiagnosticHypothesis('second', HypothesisKind::ImplementationBug, 'alternative', [], ['c'], [DeficiencyCategory::InformationState]);
        }
        $condition = new ConditionFact('c', 'local', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, array_column($evidence, 'id'));

        return $this->runAtlasRegressionCase($env, [$condition], $evidence, ['c'], $claims, $known, allowCoverageWaiver: $partial)['bundle'];
    }

    public function test_n01_partial_waiver_does_not_clear_an_unspecified_claim_after_rename(): void
    {
        foreach (['hyp.fixed', 'hyp.fixed_value', 'custom', '07'] as $id) {
            $result = $this->diagnose([$this->claim($id)], partial: true);
            self::assertTrue($result->policyDeclaration->coverageWaiverGranted);
            self::assertSame(DiagnosisStatus::Conflict, $result->diagnosisResult->status);
            self::assertSame('unresolved', $result->resolutionClassification);
            self::assertTrue($result->manualReviewRequired);
            self::assertTrue($result->questionRequired);
            self::assertTrue($result->questionGenerationEligible);
            self::assertSame(['atlas.confirmed_fixed_conflict.rule.known_fee@1.0'], $result->diagnosisResult->conflictResolutionConditionIds);
        }
    }

    public function test_n02_only_a_single_live_claim_with_an_eligible_rule_triggers_the_control(): void
    {
        foreach ([Role::Unspecified, Role::DefectDeniedByFixedValue] as $role) {
            foreach ([[], ['c']] as $required) {
                $h = $this->claim('custom', $role, $required);
                self::assertTrue($this->diagnose([$h])->policyConflictDetected);
                self::assertFalse($this->diagnose([$h, $this->claim('second')])->policyConflictDetected);
                self::assertSame(DiagnosisStatus::Resolved, $this->diagnose([$h], false)->diagnosisResult->status);
            }
        }
        $refuted = new DiagnosticHypothesis('refuted', HypothesisKind::ConfirmedFixedValue, 'a', [], ['c'], semanticRole: Role::DefectDeniedByFixedValue);
        self::assertFalse($this->diagnose([$refuted])->policyConflictDetected);
    }

    public function test_n03_formula_and_other_are_not_denials_even_with_the_old_trigger_name(): void
    {
        foreach ([Role::VerifiedFormula, Role::Other] as $role) {
            foreach (['hyp.fixed', 'hyp.formula_verified', 'custom'] as $id) {
                $result = $this->diagnose([$this->claim($id, $role)]);
                self::assertFalse($result->policyConflictDetected);
                self::assertSame(DiagnosisStatus::Resolved, $result->diagnosisResult->status);
            }
        }
        $roles = [];
        foreach (AtlasPatternRegistry::defaultResearchAndEmisysCatalog()->all() as $rule) {
            foreach ($rule->hypothesisTemplates as $template) {
                if ($template->kind === HypothesisKind::ConfirmedFixedValue) {
                    $roles[$template->id] = $template->semanticRole;
                }
            }
        }
        self::assertSame(Role::VerifiedFormula, $roles['hyp.formula_verified']);
        self::assertSame(Role::DefectDeniedByFixedValue, $roles['hyp.fixed']);
        self::assertSame(Role::DefectDeniedByFixedValue, $roles['hyp.confirmed_fixed_value']);
        self::assertSame(Role::Other, $roles['hyp.confirmed_extracted_rule']);
    }

    public function test_n04_legacy_and_role_round_trips_do_not_invent_meaning(): void
    {
        $plain = new DiagnosticHypothesis('a', HypothesisKind::ConfirmedFixedValue, 'same assertion', ['c']);
        self::assertSame($plain->toArray(), $this->claim('a')->toArray());
        self::assertCount(6, $plain->toArray());
        foreach ([$plain, $this->claim('a', legacy: true), ...array_map(fn (Role $role) => $this->claim('a', $role), Role::cases())] as $claim) {
            $copy = DiagnosticHypothesis::fromArray($claim->toArray());
            self::assertEquals($claim, $copy);
            self::assertSame($claim->toArray(), $copy->toArray());
        }
        $this->expectException(InvalidArgumentException::class);
        $this->claim('a', Role::VerifiedFormula, legacy: true);
    }

    public function test_n04_incomplete_metadata_cannot_be_read_as_unmarked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DiagnosticHypothesis::fromArray($this->claim('a')->toArray() + ['semantic_role' => 'other']);
    }

    public function test_n05_alias_and_bug_controls_remain_distinct(): void
    {
        foreach (['hyp.fixed', 'custom', 'hyp.confirmed_fixed_value'] as $id) {
            $claim = $this->claim($id, required: []);
            self::assertTrue($this->diagnose([$claim])->policyConflictDetected);
            self::assertSame(Role::Unspecified, $claim->semanticRole);
            self::assertFalse($claim->isDefectDeniedByFixedValue);
            $bug = new DiagnosticHypothesis($id, HypothesisKind::ImplementationBug, 'same assertion');
            self::assertFalse($this->diagnose([$bug])->policyConflictDetected);
        }
    }

    public function test_n06_supported_deficiency_does_not_become_a_denial(): void
    {
        $claim = new DiagnosticHypothesis('hyp.fixed', HypothesisKind::ConfirmedFixedValue, 'a', ['c'], [], [DeficiencyCategory::CriteriaConstraint]);
        $result = $this->diagnose([$claim]);
        self::assertFalse($result->policyConflictDetected);
        self::assertSame(DiagnosisStatus::SingleCandidateOpenWorld, $result->diagnosisResult->status);
    }

    private function rule(DiagnosticHypothesis $claim): AtlasPatternRule
    {
        return new AtlasPatternRule('R', '1', 'rule', 'shape', 'guard', 'exception', 'c', 'local',
            DeficiencyCategory::InformationState, true, new ResolutionConditionBasis('c', 'billing', 'local'), 'billing',
            hypothesisTemplates: [$claim]);
    }

    public function test_n07_role_and_legacy_flag_bind_rule_and_diagnosis(): void
    {
        $env = $this->buildF8Environment();
        $input = fn (DiagnosticHypothesis $h) => $this->buildDiagnosisInput($env, [], [], hypotheses: [$h]);
        $plain = $this->claim('7');
        $original = DiagnosisSubjectBinding::create($input($plain));
        foreach ([$this->claim('7', legacy: true), $this->claim('7', Role::VerifiedFormula), $this->claim('7', Role::DefectDeniedByFixedValue), $this->claim('07')] as $h) {
            $copy = DiagnosticHypothesis::fromArray($h->toArray());
            self::assertNotSame($this->rule($plain)->contentDigest(), $this->rule($h)->contentDigest());
            self::assertSame($this->rule($h)->contentDigest(), $this->rule($copy)->contentDigest());
            self::assertFalse($original->matchesInput($input($h)));
            self::assertTrue(DiagnosisSubjectBinding::create($input($h))->matchesInput($input($copy)));
        }
    }

    public function test_n08_an_old_adoption_cannot_follow_a_role_change(): void
    {
        $env = $this->buildF8Environment();
        $snapshot = $env['snapshot'];
        $target = $env['target'];
        $before = $this->rule($this->claim('a'));
        $after = $this->rule($this->claim('a', Role::VerifiedFormula));
        $approval = fn (AtlasPatternRule $r) => AtlasAdoptionRecord::forRule($r, 'billing', $snapshot, 'calc', true, 'owner', 'c', $target);
        $evaluation = AtlasPatternEvaluation::evaluate(
            $after,
            [new AtlasFeatureObservation('shape', FeatureOrigin::MosaicObservedStructure, $snapshot, targetNodeId: $target->structureRef->nodeId, focusLocation: $target->focusLocation)],
            [new AtlasFactRecord('g', 'guard', true, 'billing', $snapshot, 'calc', true), new AtlasFactRecord('e', 'exception', false, 'billing', $snapshot, 'calc', true)],
            true, 'billing', $snapshot, 'calc', $target, $env['graph'], $env['coverage'],
        );
        $check = fn (AtlasPatternRule $rule) => AtlasAdoptionEvaluation::evaluate($evaluation, $approval($rule), ['owner'], [true], expectedRule: $after);
        self::assertFalse($check($before)->adopted);
        self::assertTrue($check($after)->adopted);
    }
}
