<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Atlas\AtlasAdoptionRecord;
use App\MosaicCode\Atlas\AtlasDiagnosisAssembler;
use App\MosaicCode\Atlas\AtlasDiagnosisBundle;
use App\MosaicCode\Atlas\AtlasDiagnosisRequest;
use App\MosaicCode\Atlas\AtlasFactRecord;
use App\MosaicCode\Atlas\AtlasFeatureObservation;
use App\MosaicCode\Atlas\AtlasNamespaceGuard;
use App\MosaicCode\Atlas\AtlasPatternRegistry;
use App\MosaicCode\Atlas\AtlasPatternRule;
use App\MosaicCode\Atlas\FeatureOrigin;
use App\MosaicCode\Atlas\ProbeCompatibilityEntry;
use App\MosaicCode\Atlas\ResolutionConditionBasis;
use App\MosaicCode\Diagnosis\ConditionEvaluationState;
use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisStatus;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\StructureType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsF8KernelRegressionFixture;

final class AtlasPr120RegressionTest extends TestCase
{
    use BuildsF8KernelRegressionFixture;

    public function test_f01_conflicting_caller_hypothesis_is_reported_without_replacing_rule_definition(): void
    {
        $env = $this->buildF8Environment();
        $ruleHypothesis = new DiagnosticHypothesis(
            id: 'hyp.bug',
            kind: HypothesisKind::ImplementationBug,
            summary: 'Rule-defined defect hypothesis',
            requiredSatisfiedConditionIds: ['c'],
            impliedDeficiencies: [DeficiencyCategory::CriteriaConstraint],
        );
        $callerHypothesis = new DiagnosticHypothesis(
            id: 'hyp.bug',
            kind: HypothesisKind::ConfirmedFixedValue,
            summary: 'Caller replacement with different meaning',
            requiredSatisfiedConditionIds: ['c'],
        );
        $evidence = $this->passingEvidence('v');
        $bundle = $this->assemble(
            $env,
            [$this->makeRule(hypothesisTemplates: [$ruleHypothesis])],
            [new ConditionFact('c', 'resolved condition', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v'])],
            [$evidence],
            [$callerHypothesis],
            ['c'],
        );

        self::assertTrue($bundle->policyConflictDetected);
        self::assertContains('hypothesis_definition_conflict:hyp.bug', $bundle->policyConflictReasons);
        self::assertSame(DiagnosisStatus::Conflict, $bundle->diagnosisResult->status);
        self::assertContains(AtlasNamespaceGuard::hypothesisDefinitionConflictConditionId('hyp.bug'), $bundle->diagnosisResult->conflictResolutionConditionIds);
        $ruleDefinition = null;
        foreach ($bundle->diagnosisResult->evaluatedHypotheses as $evaluated) {
            if ($evaluated->hypothesis->id === 'hyp.bug') {
                $ruleDefinition = $evaluated->hypothesis;
                break;
            }
        }
        self::assertNotNull($ruleDefinition);
        self::assertSame('Rule-defined defect hypothesis', $ruleDefinition->summary);
    }

    public function test_f02_diagnosis_does_not_infer_fixed_value_semantics_from_hypothesis_id(): void
    {
        $env = $this->buildF8Environment();
        $evidence = $this->passingEvidence('v');
        $statuses = [];
        foreach (['hyp.fixed_value', 'hyp.fixed', 'hyp.formula_verified'] as $hypothesisId) {
            $bundle = $this->assemble(
                $env,
                [$this->makeRule()],
                [new ConditionFact('c', 'resolved condition', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v'])],
                [$evidence],
                [new DiagnosticHypothesis(
                    id: $hypothesisId,
                    kind: HypothesisKind::ConfirmedFixedValue,
                    summary: 'Fixed formula hypothesis without an explicit defect-denying assertion',
                    requiredSatisfiedConditionIds: ['c'],
                    impliedDeficiencies: [DeficiencyCategory::CriteriaConstraint],
                )],
                ['c'],
            );

            self::assertFalse($bundle->policyConflictDetected);
            $statuses[] = $bundle->diagnosisResult->status;
        }

        self::assertSame([
            DiagnosisStatus::SingleCandidateOpenWorld,
            DiagnosisStatus::SingleCandidateOpenWorld,
            DiagnosisStatus::SingleCandidateOpenWorld,
        ], $statuses);
    }

    public function test_f02_explicit_semantic_marker_triggers_fixed_value_conflict_for_arbitrary_id(): void
    {
        $env = $this->buildF8Environment();
        $evidence = $this->passingEvidence('v');
        $bundle = $this->assemble(
            $env,
            [$this->makeRule()],
            [new ConditionFact('c', 'resolved condition', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['v'])],
            [$evidence],
            [new DiagnosticHypothesis(
                id: 'hyp.formula_verified',
                kind: HypothesisKind::ConfirmedFixedValue,
                summary: 'A fixed value explicitly denies the eligible defect claim',
                requiredSatisfiedConditionIds: ['c'],
                isDefectDeniedByFixedValue: true,
            )],
            ['c'],
        );

        self::assertSame(DiagnosisStatus::Conflict, $bundle->diagnosisResult->status);
        self::assertContains('confirmed_fixed_conflicts_with_eligible_deficiency_rule:rule.known_fee@1.0', $bundle->policyConflictReasons);
    }

    public function test_f03_conflicting_auxiliary_attribute_cannot_downgrade_explicit_failed_outcome(): void
    {
        $env = $this->buildF8Environment();
        $failed = new DiagnosisEvidence(
            id: 'failed',
            kind: DiagnosisEvidence::KIND_VERIFICATION_RECORD,
            summary: 'Failed verification with noncanonical auxiliary text',
            boundSnapshot: $env['snapshot'],
            location: $this->f8InRangeLocation($env['snapshot'], $env['hash']),
            attributes: ['verification_outcome' => 'see CI log #42'],
            applicableConditionIds: ['c'],
            verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED,
        );
        $run = $this->runSdaRegressionCase(
            $env,
            [new ConditionFact('c', 'condition supported by failed check', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['failed'])],
            [$failed],
            ['c'],
        );

        self::assertSame(DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED, $failed->resolveVerificationOutcome());
        self::assertTrue($failed->isFailingVerificationRecord());
        self::assertSame(ConditionEvaluationState::Conflict, $run['conditionsById']['c']->evaluatedState);
        self::assertSame(DiagnosisStatus::Conflict, $run['result']->status);
    }

    public function test_f04_held_rule_required_evidence_basis_applies_without_caller_relisting_condition(): void
    {
        $env = $this->buildF8Environment();
        $rule = $this->makeRule(
            requiredRelationTypes: [RelationType::Calls],
            requiredEvidenceKinds: [DiagnosisEvidence::KIND_VERIFICATION_RECORD],
        );
        $specification = new DiagnosisEvidence(
            id: 'spec',
            kind: DiagnosisEvidence::KIND_SPECIFICATION,
            summary: 'Specification evidence does not satisfy the held rule verification obligation',
            boundSnapshot: $env['snapshot'],
            applicableConditionIds: ['c', 'other'],
        );
        $request = $this->makeRequest(
            $env,
            [$rule],
            [
                new ConditionFact('c', 'held rule condition', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['spec']),
                new ConditionFact('other', 'independent condition', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['spec']),
            ],
            [$specification],
            requiredIds: ['other'],
            includeCoverage: false,
        );
        $bundle = (new AtlasDiagnosisAssembler)->assembleAndDiagnose($request);
        $conditionIds = array_map(
            static fn ($evaluated): string => $evaluated->condition->id,
            $bundle->diagnosisResult->evaluatedConditions,
        );

        self::assertContains('preserved_held_rule_resolution_basis:rule.known_fee@1.0', $bundle->atlasWarnings);
        self::assertContains(AtlasNamespaceGuard::requiredEvidenceKindsConditionId('c'), $conditionIds);
        self::assertNotSame(DiagnosisStatus::Resolved, $bundle->diagnosisResult->status);
    }

    public function test_f05_registry_sorting_uses_strict_string_rule_ids_and_versions(): void
    {
        $rules = [
            $this->makeRule('7', '1.10', 'c_7_110'),
            $this->makeRule('07', '1.10', 'c_07_110'),
            $this->makeRule('7', '1.1', 'c_7_11'),
            $this->makeRule('07', '1.1', 'c_07_11'),
        ];
        $registry = new AtlasPatternRegistry($rules);

        self::assertSame(
            ['07@1.1', '07@1.10', '7@1.1', '7@1.10'],
            array_map(static fn (AtlasPatternRule $rule): string => $rule->compositeKey(), $registry->all()),
        );
    }

    public function test_f05_probe_compatibility_accepts_distinct_numeric_string_hypothesis_ids(): void
    {
        $probe = new ProbeCompatibilityEntry(
            'probe',
            ['7' => ['passed'], '07' => ['failed']],
        );

        self::assertSame(['07', 7], array_keys($probe->allowedOutcomesByHypothesisId));
        self::assertSame([['failed'], ['passed']], array_values($probe->allowedOutcomesByHypothesisId));
    }

    public function test_f05_numeric_rule_id_versions_surface_conflict_without_type_error(): void
    {
        $env = $this->buildF8Environment();
        $bundle = $this->assemble(
            $env,
            [
                $this->makeRule('7', '1', 'c_v1'),
                $this->makeRule('7', '2', 'c_v2'),
            ],
        );

        self::assertContains('multi_version_rule_conflict:7', $bundle->policyConflictReasons);
    }

    public function test_f05_numeric_rule_id_map_inputs_accept_string_identifiers(): void
    {
        $env = $this->buildF8Environment();
        $rule = $this->makeRule('7');
        $adoption = AtlasAdoptionRecord::forRule(
            $rule,
            'billing',
            $env['snapshot'],
            'method:Fee::calc',
            true,
            'reviewer-1',
            'c',
            $env['target'],
        );
        $errors = [];

        foreach (
            [
                ['adoptionsByRuleId' => ['7' => $adoption]],
                ['behavioralObservationsByRuleId' => ['7' => [true]]],
                ['syntacticOnlyObservationsByRuleId' => ['7' => false]],
            ] as $maps
        ) {
            try {
                $request = $this->makeRequest(
                    $env,
                    [$rule],
                    adoptionsByRuleId: $maps['adoptionsByRuleId'] ?? [],
                    behavioralObservationsByRuleId: $maps['behavioralObservationsByRuleId'] ?? [],
                    syntacticOnlyObservationsByRuleId: $maps['syntacticOnlyObservationsByRuleId'] ?? [],
                    useAdoptionRecords: false,
                );
                if (isset($maps['adoptionsByRuleId'])) {
                    $keys = array_keys($request->adoptionsByRuleId);
                    $values = array_values($request->adoptionsByRuleId);
                    if ($keys !== [7] || ($values[0] ?? null) !== $adoption) {
                        $errors[] = 'adoptionsByRuleId';
                    }
                }
                if (isset($maps['behavioralObservationsByRuleId'])) {
                    $values = array_values($request->behavioralObservationsByRuleId);
                    if (($values[0] ?? null) !== [true]) {
                        $errors[] = 'behavioralObservationsByRuleId';
                    }
                }
                if (isset($maps['syntacticOnlyObservationsByRuleId'])) {
                    $values = array_values($request->syntacticOnlyObservationsByRuleId);
                    if (($values[0] ?? null) !== false) {
                        $errors[] = 'syntacticOnlyObservationsByRuleId';
                    }
                }
            } catch (InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        self::assertSame([], $errors);
    }

    private function makeRule(
        string $id = 'rule.known_fee',
        string $version = '1.0',
        string $conditionId = 'c',
        array $hypothesisTemplates = [],
        array $requiredRelationTypes = [],
        array $requiredEvidenceKinds = [],
    ): AtlasPatternRule {
        return new AtlasPatternRule(
            id: $id,
            version: $version,
            description: 'Known fee rule',
            patternFeatureKey: 'feat.fee_calc',
            guardKey: 'guard.fee',
            exceptionKey: 'exc.fee',
            derivedConditionId: $conditionId,
            derivedConditionDescription: 'local condition',
            derivedConditionCategory: DeficiencyCategory::InformationState,
            accepted: true,
            resolutionBasis: new ResolutionConditionBasis(
                conditionId: $conditionId,
                requiredTargetScope: 'billing',
                resolutionClaimScope: 'local',
                requiredRelationTypes: $requiredRelationTypes,
                requiredEvidenceKinds: $requiredEvidenceKinds,
                dependsOnAbsenceOfUnobservedCode: false,
            ),
            applicableScope: 'billing',
            requiredNodeTypes: [StructureType::Method],
            requiredRelationTypes: $requiredRelationTypes,
            requiredGranularities: [DiagnosisTarget::GRANULARITY_EXACT_NODE],
            hypothesisTemplates: $hypothesisTemplates,
        );
    }

    private function passingEvidence(string $id): DiagnosisEvidence
    {
        return new DiagnosisEvidence(
            id: $id,
            kind: DiagnosisEvidence::KIND_VERIFICATION_RECORD,
            summary: 'Passing verification evidence',
            boundSnapshot: $this->f8Snapshot(),
            location: $this->f8InRangeLocation(),
            applicableConditionIds: ['c'],
            verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
        );
    }

    private function assemble(
        array $env,
        array $rules,
        array $conditions = [],
        array $evidences = [],
        array $hypotheses = [],
        array $requiredIds = [],
    ): AtlasDiagnosisBundle {
        return (new AtlasDiagnosisAssembler)->assembleAndDiagnose(
            $this->makeRequest($env, $rules, $conditions, $evidences, $hypotheses, $requiredIds),
        );
    }

    private function makeRequest(
        array $env,
        array $rules,
        array $conditions = [],
        array $evidences = [],
        array $hypotheses = [],
        array $requiredIds = [],
        bool $includeCoverage = true,
        array $adoptionsByRuleId = [],
        array $behavioralObservationsByRuleId = [],
        array $syntacticOnlyObservationsByRuleId = [],
        bool $useAdoptionRecords = true,
    ): AtlasDiagnosisRequest {
        $features = [];
        $adoptionRecords = [];
        foreach ($rules as $rule) {
            $features[] = new AtlasFeatureObservation(
                featureKey: $rule->patternFeatureKey,
                origin: FeatureOrigin::MosaicObservedStructure,
                snapshot: $env['snapshot'],
                summary: 'Fee::calc observation',
                targetNodeId: 'method:Fee::calc',
                focusLocation: $this->f8InRangeLocation($env['snapshot'], $env['hash']),
            );
            $adoptionRecords[] = AtlasAdoptionRecord::forRule(
                $rule,
                'billing',
                $env['snapshot'],
                'method:Fee::calc',
                true,
                'reviewer-1',
                $rule->derivedConditionId,
                $env['target'],
            );
        }

        return new AtlasDiagnosisRequest(
            target: $env['target'],
            graph: $env['graph'],
            verificationReport: $includeCoverage ? $env['verificationReport'] : null,
            coverageReport: $includeCoverage ? $env['coverage'] : null,
            manifest: $env['manifest'],
            registry: new AtlasPatternRegistry($rules),
            scope: 'billing',
            targetId: 'method:Fee::calc',
            mappingEstablished: true,
            features: $features,
            facts: [
                new AtlasFactRecord('f_guard', 'guard.fee', true, 'billing', $env['snapshot'], 'method:Fee::calc'),
                new AtlasFactRecord('f_exc', 'exc.fee', false, 'billing', $env['snapshot'], 'method:Fee::calc'),
            ],
            adoptionsByRuleId: $adoptionsByRuleId,
            behavioralObservationsByRuleId: $behavioralObservationsByRuleId,
            syntacticOnlyObservationsByRuleId: $syntacticOnlyObservationsByRuleId,
            authorizedActors: ['reviewer-1'],
            additionalConditions: $conditions,
            evidences: $evidences,
            additionalHypotheses: $hypotheses,
            lifecycle: $env['lifecycle'],
            requiredResolutionConditionIds: $requiredIds,
            resolutionClaimScope: 'local',
            adoptionRecords: $useAdoptionRecords ? $adoptionRecords : [],
        );
    }
}
