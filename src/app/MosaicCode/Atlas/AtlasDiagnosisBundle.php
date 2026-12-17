<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisInput;
use App\MosaicCode\Diagnosis\DiagnosisResult;
use App\MosaicCode\Diagnosis\DiagnosisStatus;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisEvaluationStatus;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\HypothesisSemanticRole;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
use App\MosaicCode\Diagnosis\TraversalRequirement;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;
use InvalidArgumentException;

/**
 * Sealed, immutable Structure Atlas + SDA diagnosis envelope and Perturb bridge
 * (G3-P02-F1 / INV-ATLAS-01..09).
 *
 * Produced EXCLUSIVELY via `AtlasDiagnosisBundle::assembleAndDiagnose()` (delegated by
 * `AtlasDiagnosisAssembler`), guaranteeing:
 * - Zero public raw-result forgery (CE-04 / INV-ATLAS-07).
 * - Composite `(ruleId@ruleVersion)` indexing without silent overwrite (CE-02 / INV-ATLAS-02).
 * - Reuse of audited SDA `DiagnosisEvaluators::evaluateEvidenceApplicability()` (CE-06 / INV-ATLAS-04).
 * - Monotonic `ResolutionConditionBasis::mergeStrict()` and held-rule basis preservation (CE-07 / INV-ATLAS-05).
 * - `EXCLUDED` isolation, `CANDIDATE_ONLY`/`CONFLICT`/`ADOPTION_CONFLICT` blocking, and `atlas.*` reservation (CE-05, CE-08 / INV-ATLAS-06).
 * - Conservative Perturb probe merging, dependency acyclicity, unmapped-hypothesis semantics, and
 *   question-eligibility vs manual-review separation (CE-09 / INV-ATLAS-08).
 */
final readonly class AtlasDiagnosisBundle
{
    public const RESOLUTION_CLASS_RESOLVED_PLACEHOLDER = 'resolved_placeholder';

    public const RESOLUTION_CLASS_COMPLIANT_WITHOUT_PLACEHOLDER = 'compliant_without_placeholder';

    public const RESOLUTION_CLASS_UNRESOLVED = 'unresolved';

    /** @var list<AtlasPatternEvaluation> */
    public array $patternEvaluations;

    /** @var list<AtlasAdoptionEvaluation> */
    public array $adoptionEvaluations;

    public AtlasPolicyDeclaration $policyDeclaration;

    public DiagnosisResult $diagnosisResult;

    /** @var list<string> */
    public array $matchedRuleIds;

    /** @var list<string> */
    public array $matchedRuleCompositeKeys;

    /** @var list<string> */
    public array $excludedRuleCompositeKeys;

    /** @var list<string> */
    public array $competingMatchedRuleIds;

    public bool $unknownOrUncataloguedStructure;

    public bool $policyConflictDetected;

    /** @var list<string> */
    public array $policyConflictReasons;

    /** @var list<ConditionDependency> */
    public array $conditionDependencies;

    /** @var list<ProbeCompatibilityEntry> */
    public array $probeCompatibility;

    public string $resolutionClassification;

    public bool $questionRequired;

    public bool $questionGenerationEligible;

    public bool $manualReviewRequired;

    /** @var list<array<string, mixed>> */
    public array $questionCandidates;

    /** @var array<string, mixed>|null */
    public ?array $c5QuestionContext;

    public ?string $questionContextStatus;

    /** @var array<string, mixed>|null */
    private ?array $questionContextBinding;

    public array $traversalObligations;

    public array $probeDefinitions;

    /** @var list<string> */
    public array $atlasWarnings;

    /**
     * @param  list<AtlasPatternEvaluation>  $patternEvaluations
     * @param  list<AtlasAdoptionEvaluation>  $adoptionEvaluations
     * @param  list<string>  $matchedRuleIds
     * @param  list<string>  $matchedRuleCompositeKeys
     * @param  list<string>  $excludedRuleCompositeKeys
     * @param  list<string>  $competingMatchedRuleIds
     * @param  list<string>  $policyConflictReasons
     * @param  list<ConditionDependency>  $conditionDependencies
     * @param  list<ProbeCompatibilityEntry>  $probeCompatibility
     * @param  list<array<string, mixed>>  $questionCandidates
     * @param  array<string, mixed>|null  $questionContextBinding
     * @param  array<string, mixed>|null  $c5QuestionContext
     * @param  list<string>  $atlasWarnings
     */
    private function __construct(
        array $patternEvaluations,
        array $adoptionEvaluations,
        AtlasPolicyDeclaration $policyDeclaration,
        DiagnosisResult $diagnosisResult,
        array $matchedRuleIds,
        array $matchedRuleCompositeKeys,
        array $excludedRuleCompositeKeys,
        array $competingMatchedRuleIds,
        bool $unknownOrUncataloguedStructure,
        bool $policyConflictDetected,
        array $policyConflictReasons,
        array $conditionDependencies,
        array $probeCompatibility,
        string $resolutionClassification,
        bool $questionRequired,
        bool $questionGenerationEligible,
        bool $manualReviewRequired,
        array $questionCandidates,
        ?array $c5QuestionContext,
        ?string $questionContextStatus,
        ?array $questionContextBinding,
        array $traversalObligations,
        array $probeDefinitions,
        array $atlasWarnings = [],
    ) {
        $this->patternEvaluations = $patternEvaluations;
        $this->adoptionEvaluations = $adoptionEvaluations;
        $this->policyDeclaration = $policyDeclaration;
        $this->diagnosisResult = $diagnosisResult;
        $this->matchedRuleIds = $matchedRuleIds;
        $this->matchedRuleCompositeKeys = $matchedRuleCompositeKeys;
        $this->excludedRuleCompositeKeys = $excludedRuleCompositeKeys;
        $this->competingMatchedRuleIds = $competingMatchedRuleIds;
        $this->unknownOrUncataloguedStructure = $unknownOrUncataloguedStructure;
        $this->policyConflictDetected = $policyConflictDetected;
        $this->policyConflictReasons = $policyConflictReasons;
        $this->conditionDependencies = $conditionDependencies;
        $this->probeCompatibility = $probeCompatibility;
        $this->resolutionClassification = $resolutionClassification;
        $this->questionRequired = $questionRequired;
        $this->questionGenerationEligible = $questionGenerationEligible;
        $this->manualReviewRequired = $manualReviewRequired;
        $this->questionCandidates = $questionCandidates;
        $this->c5QuestionContext = $c5QuestionContext;
        $this->questionContextStatus = $questionContextStatus;
        $this->questionContextBinding = $questionContextBinding;
        $this->traversalObligations = $traversalObligations;
        $this->probeDefinitions = $probeDefinitions;
        $this->atlasWarnings = $atlasWarnings;
    }

    /**
     * Sole public factory executing the complete Structure Atlas -> SDA -> Perturb pipeline.
     */
    public static function assembleAndDiagnose(
        mixed $request,
        ?StructuralDeficiencyDiagnoser $diagnoser = null,
        ?AtlasApplicabilityEvaluator $evaluator = null,
        ?AtlasAdoptionGate $adoptionGate = null,
    ): self {
        if (! $request instanceof AtlasDiagnosisRequest) {
            throw new InvalidArgumentException('request must be an instance of AtlasDiagnosisRequest.');
        }

        $diagnoser ??= new StructuralDeficiencyDiagnoser;
        $evaluator ??= new AtlasApplicabilityEvaluator;
        $adoptionGate ??= new AtlasAdoptionGate;
        $snapshot = $request->graph->snapshot;

        // 1. Evaluate all registered rules independently keyed by composite `(ruleId@ruleVersion)` (CE-02 / INV-ATLAS-02)
        $rules = $request->registry->all();
        /** @var array<string, AtlasPatternRule> $rulesByKey */
        $rulesByKey = [];
        foreach ($rules as $rule) {
            $rulesByKey[$rule->compositeKey()] = $rule;
        }

        // Keep an inconsistent coverage claim in the SDA input for its integrity diagnostics.
        $coverageMatches = AtlasReferenceValidation::coverageMatchesRequest($request);
        $evaluations = [];
        $featuresByRule = [];
        $referenceGraph = self::graphWithUsableSites($request);
        $targetValid = self::targetInManifest($request);
        foreach ($rules as $rule) {
            $key = $rule->compositeKey();
            $featuresByRule[$key] = $targetValid ? self::featuresForRule($request, $rule, $referenceGraph) : [];
            $evaluations[] = $evaluator->evaluateRule(
                rule: $rule,
                features: $featuresByRule[$key],
                facts: $request->facts,
                mappingEstablished: $request->mappingEstablished,
                scope: $request->scope,
                snapshot: $snapshot,
                targetId: $request->targetId,
                target: $request->target,
                graph: $request->graph,
                coverageReport: $coverageMatches ? $request->coverageReport : null,
                sourceAnalysisTruncated: $request->sourceAnalysisTruncated,
            );
        }

        // 2. Run independent Adoption Gate per composite rule key; keep EXCLUDED out of activeRules (CE-02, CE-05, CE-08c)
        /** @var list<AtlasAdoptionEvaluation> $adoptions */
        $adoptions = [];
        /** @var array<string, AtlasPatternEvaluation> $evaluationsByKey */
        $evaluationsByKey = [];
        /** @var array<string, AtlasAdoptionEvaluation> $adoptionsByKey */
        $adoptionsByKey = [];
        /** @var list<AtlasPatternRule> $activeRules */
        $activeRules = [];
        /** @var list<AtlasPatternRule> $heldRules */
        $heldRules = [];
        /** @var list<string> $matchedRuleIds */
        $matchedRuleIds = [];
        /** @var list<string> $matchedRuleCompositeKeys */
        $matchedRuleCompositeKeys = [];
        /** @var list<string> $excludedRuleCompositeKeys */
        $excludedRuleCompositeKeys = [];
        /** @var array<string, list<string>> $activeVersionsByRuleId */
        $activeVersionsByRuleId = [];
        /** @var list<string> $atlasWarnings */
        $atlasWarnings = [];
        if (! $coverageMatches) {
            $atlasWarnings[] = 'pattern_coverage_binding_invalid';
        }

        foreach ($evaluations as $eval) {
            $rk = $eval->ruleCompositeKey();
            $rule = $rulesByKey[$rk];
            $evaluationsByKey[$rk] = $eval;

            if ($eval->applicabilityStatus === AtlasApplicabilityStatus::HoldInsufficientCoverage) {
                $heldRules[] = $rule;
            } elseif ($eval->applicabilityStatus === AtlasApplicabilityStatus::Applicable) {
                if ($eval->sa01State === AtlasEvaluationState::Excluded) {
                    $excludedRuleCompositeKeys[] = $rk;
                } elseif ($eval->sa01State !== AtlasEvaluationState::NoMatch) {
                    $matchedRuleIds[] = $rule->id;
                    $matchedRuleCompositeKeys[] = $rk;
                    $activeRules[] = $rule;
                    $activeVersionsByRuleId[$rule->id][] = $rule->version;
                }
            }

            if ($eval->syntacticVsBehavioralWarning !== null) {
                $atlasWarnings[] = $rk.':'.$eval->syntacticVsBehavioralWarning;
            }

            $adoptionEval = $adoptionGate->evaluate(
                evaluation: $eval,
                adoption: $request->adoptionRecordsForRule($rule),
                authorizedActors: $request->authorizedActors,
                behavioralObservations: $request->behavioralObservationsForRule($rule),
                requiredAuditKeys: $rule->resolutionBasis->requiredAuditKeys,
                auditFacts: $request->facts,
                requiresBehavioralObservation: $rule->requiresBehavioralObservation,
                observationsAreSyntacticOnly: $request->syntacticOnlyForRule($rule),
                expectedRule: $rule,
            );
            $adoptions[] = $adoptionEval;
            $adoptionsByKey[$rk] = $adoptionEval;
        }

        $uniqueMatchedRuleIds = array_values(array_unique($matchedRuleIds));
        sort($uniqueMatchedRuleIds, SORT_STRING);
        sort($matchedRuleCompositeKeys, SORT_STRING);
        sort($excludedRuleCompositeKeys, SORT_STRING);

        $competingMatchedRuleIds = count($matchedRuleCompositeKeys) >= 2 ? $uniqueMatchedRuleIds : [];
        $unknownOrUncatalogued = $matchedRuleCompositeKeys === []
            && $excludedRuleCompositeKeys === []
            && $request->target->targetGranularity !== DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE;

        if ($unknownOrUncatalogued) {
            $atlasWarnings[] = 'no_known_pattern_matched:unknown_or_uncatalogued_structure_is_not_proof_of_absence_of_placeholders';
        }

        // 3. Collect conditions, hypotheses, monotonic resolution bases, dependencies, and probes (CE-07, CE-08, CE-09)
        /** @var array<string, ConditionFact> $conditionsById */
        $conditionsById = [];
        /** @var array<string, true> $callerConditionIds */
        $callerConditionIds = [];
        /** @var array<string, DiagnosticHypothesis> $hypothesesById */
        $hypothesesById = [];
        /** @var array<string, ResolutionConditionBasis> $basesByConditionId */
        $basesByConditionId = [];
        $traversalObligations = [];
        $addTraversal = static function (TraversalRequirement $traversal, string $origin) use (&$traversalObligations): void {
            $key = ResolutionConditionBasis::traversalKey($traversal);
            $traversalObligations[$traversal->id][$key]['requirement'] = $traversal;
            $traversalObligations[$traversal->id][$key]['origins'][$origin] = true;
        };
        $probeDefinitions = [];
        /** @var list<ConditionDependency> $rawDependencies */
        $rawDependencies = [];
        /** @var array<string, ProbeCompatibilityEntry> $probesByKey */
        $probesByKey = [];
        /** @var list<string> $requiredResolutionConditionIds */
        $requiredResolutionConditionIds = $request->requiredResolutionConditionIds;
        /** @var list<string> $extraWaiverDeniedReasons */
        $extraWaiverDeniedReasons = [];
        /** @var list<string> $policyConflictReasons */
        $policyConflictReasons = [];

        foreach ($request->additionalConditions as $cond) {
            $conditionsById[$cond->id] = $cond;
            $callerConditionIds[$cond->id] = true;
        }
        foreach ($request->additionalResolutionBases as $basis) {
            $basesByConditionId[$basis->conditionId] = $basis;
        }
        foreach ($request->additionalTraversalRequirements as $tr) {
            $addTraversal($tr, 'request');
        }

        // Explicit cross-structure relation obligations: ALWAYS monotonically merged so caller cannot weaken (CE-07a-ii)
        foreach ($request->explicitRelationObligations as $relCond) {
            if (isset($conditionsById[$relCond->id])) {
                $conditionsById[$relCond->id] = self::mergeConditionFactsConservative($conditionsById[$relCond->id], $relCond, $atlasWarnings);
            } else {
                $conditionsById[$relCond->id] = $relCond;
            }
            if (! in_array($relCond->id, $requiredResolutionConditionIds, true)) {
                $requiredResolutionConditionIds[] = $relCond->id;
            }
            $mandatoryRelBasis = new ResolutionConditionBasis(
                conditionId: $relCond->id,
                requiredTargetScope: 'explicit_cross_structure_relation_obligation',
                resolutionClaimScope: 'Explicit cross-structure relation obligation declared by caller.',
                requiredStructureKinds: ['cross_structure_consumers'],
                requiredRelationTypes: [RelationType::Calls],
                requiredEvidenceKinds: [DiagnosisEvidence::KIND_SPECIFICATION, DiagnosisEvidence::KIND_VERIFICATION_RECORD],
                dependsOnAbsenceOfUnobservedCode: true,
            );
            $basesByConditionId[$relCond->id] = isset($basesByConditionId[$relCond->id])
                ? ResolutionConditionBasis::mergeStrict($basesByConditionId[$relCond->id], $mandatoryRelBasis)
                : $mandatoryRelBasis;
        }

        // CE-07b: Held rules (`HoldInsufficientCoverage`) whose condition or pattern feature is targeted MUST retain their ResolutionConditionBasis!
        $heldConditionIds = [];
        foreach ($heldRules as $heldRule) {
            $hCid = $heldRule->derivedConditionId;
            $touchesHeldRule = isset($callerConditionIds[$hCid])
                || in_array($hCid, $requiredResolutionConditionIds, true);
            if (! $touchesHeldRule) {
                foreach ($featuresByRule[$heldRule->compositeKey()] as $feature) {
                    $notes = [];
                    if ($feature->featureKey === $heldRule->patternFeatureKey
                        && AtlasPatternEvaluation::observationApplies($feature, $heldRule, $snapshot, $request->targetId, $request->target, $request->graph, $notes)) {
                        $touchesHeldRule = true;
                        break;
                    }
                }
            }
            if (! $touchesHeldRule) {
                continue;
            }
            $basesByConditionId[$hCid] = isset($basesByConditionId[$hCid])
                ? ResolutionConditionBasis::mergeStrict($basesByConditionId[$hCid], $heldRule->resolutionBasis)
                : $heldRule->resolutionBasis;
            foreach ($heldRule->resolutionBasis->requiredTraversalSpecs as $tr) {
                $addTraversal($tr, 'held_rule:'.$heldRule->compositeKey());
            }
            $heldConditionIds[] = $hCid;
            if (! in_array($hCid, $requiredResolutionConditionIds, true)) {
                $requiredResolutionConditionIds[] = $hCid;
            }
            $extraWaiverDeniedReasons[] = 'held_rule_insufficient_coverage:'.$heldRule->compositeKey();
            $atlasWarnings[] = 'preserved_held_rule_resolution_basis:'.$heldRule->compositeKey();
        }

        // CE-02: Simultaneous active versions of the SAME ruleId -> explicit version conflict (no last-write-wins)
        foreach ($activeVersionsByRuleId as $rId => $versions) {
            $rId = (string) $rId;
            if (count($versions) > 1) {
                $vcId = AtlasNamespaceGuard::ruleVersionConflictConditionId($rId);
                $conditionsById[$vcId] = new ConditionFact(
                    id: $vcId,
                    description: "Multiple conflicting versions of rule {$rId} matched simultaneously: ".implode(', ', $versions),
                    category: DeficiencyCategory::CriteriaConstraint,
                    status: ConditionFact::STATUS_CONFLICTED,
                );
                $basesByConditionId[$vcId] = new ResolutionConditionBasis(
                    conditionId: $vcId,
                    requiredTargetScope: $request->scope,
                    resolutionClaimScope: "Multi-version conflict guard for {$rId}.",
                    requiredEvidenceKinds: [],
                    dependsOnAbsenceOfUnobservedCode: false,
                );
                $requiredResolutionConditionIds[] = $vcId;
                $policyConflictReasons[] = 'multi_version_rule_conflict:'.$rId;
            }
        }

        // Active rules: monotonic basis merge, conservative condition merge, conservative probe merge (CE-07, CE-08, CE-09)
        /** @var array<string, AtlasPatternRule> $ruleByDerivedCondition */
        $ruleByDerivedCondition = [];
        foreach ($activeRules as $rule) {
            $rk = $rule->compositeKey();
            $eval = $evaluationsByKey[$rk];
            $adoptEval = $adoptionsByKey[$rk];
            $cid = $rule->derivedConditionId;

            // CE-07a / CE-08d: Monotonically merge ResolutionConditionBasis (NEVER skip or weaken!)
            $basesByConditionId[$cid] = isset($basesByConditionId[$cid])
                ? ResolutionConditionBasis::mergeStrict($basesByConditionId[$cid], $rule->resolutionBasis)
                : $rule->resolutionBasis;

            foreach ($rule->resolutionBasis->requiredTraversalSpecs as $tr) {
                $addTraversal($tr, 'rule:'.$rk);
            }
            foreach ($rule->conditionDependencies as $dep) {
                $rawDependencies[] = $dep;
            }
            foreach ($rule->probeCompatibility as $probe) {
                $probeDefinitions[$probe->probeKey][] = [
                    'rule' => $rule->identity()->toArray(),
                    'hypotheses' => array_map(static fn (DiagnosticHypothesis $h): string => $h->id, $rule->hypothesisTemplates),
                    'definition' => $probe->toArray(),
                ];
                if (isset($probesByKey[$probe->probeKey])) {
                    $probeConflicts = [];
                    $probesByKey[$probe->probeKey] = ProbeCompatibilityEntry::mergeConservative(
                        $probesByKey[$probe->probeKey],
                        $probe,
                        $probeConflicts,
                    );
                    foreach ($probeConflicts as $pc) {
                        $atlasWarnings[] = $pc;
                    }
                } else {
                    $probesByKey[$probe->probeKey] = $probe;
                }
            }
            foreach ($rule->hypothesisTemplates as $hyp) {
                if (isset($hypothesesById[$hyp->id]) && (
                    $hypothesesById[$hyp->id]->toArray() !== $hyp->toArray()
                    || $hypothesesById[$hyp->id]->isDefectDeniedByFixedValue !== $hyp->isDefectDeniedByFixedValue
                )) {
                    $atlasWarnings[] = 'competing_rules_hypothesis_definition_conflict:'.$hyp->id;
                    self::recordHypothesisDefinitionConflict(
                        $hyp->id,
                        $conditionsById,
                        $basesByConditionId,
                        $requiredResolutionConditionIds,
                        $policyConflictReasons,
                        $atlasWarnings,
                    );
                } else {
                    $hypothesesById[$hyp->id] = $hyp;
                }
            }

            // Compute rule-derived ConditionFact status
            $ruleStatus = match (true) {
                $eval->sa01State === AtlasEvaluationState::Conflict
                    || $adoptEval->status === AtlasAdoptionStatus::Conflict
                    || $adoptEval->decisionState === AtlasAdoptionDecisionState::Conflict => ConditionFact::STATUS_CONFLICTED,
                $adoptEval->status === AtlasAdoptionStatus::Violated => ConditionFact::STATUS_KNOWN_UNSATISFIED,
                default => ConditionFact::STATUS_UNDETERMINED,
            };
            $ruleCond = new ConditionFact(
                id: $cid,
                description: $rule->derivedConditionDescription,
                category: $rule->derivedConditionCategory,
                status: $ruleStatus,
            );

            if (isset($ruleByDerivedCondition[$cid])) {
                // CE-08d: Multiple active rules targeting same conditionId -> conservative merge, NEVER drop CONFLICT/UNSAT or category clash!
                $prevRule = $ruleByDerivedCondition[$cid];
                if ($prevRule->derivedConditionCategory !== $rule->derivedConditionCategory) {
                    $atlasWarnings[] = "competing_rules_same_condition_category_mismatch:{$cid}:{$prevRule->compositeKey()}:{$rk}";
                }
                $conditionsById[$cid] = self::mergeConditionFactsConservative($conditionsById[$cid], $ruleCond, $atlasWarnings);
            } elseif (! isset($conditionsById[$cid])) {
                $conditionsById[$cid] = $ruleCond;
            } else {
                // Caller pre-supplied condition for $cid: NEVER let caller's SAT erase a rule's CONFLICT or VIOLATED!
                if ($ruleStatus === ConditionFact::STATUS_CONFLICTED || $ruleStatus === ConditionFact::STATUS_KNOWN_UNSATISFIED) {
                    $conditionsById[$cid] = self::mergeConditionFactsConservative($conditionsById[$cid], $ruleCond, $atlasWarnings);
                }
            }
            $ruleByDerivedCondition[$cid] = $rule;

            // CE-08b: Active rule in SA-01 CONFLICT -> ALWAYS surface STATUS_CONFLICTED into SDA
            if ($eval->sa01State === AtlasEvaluationState::Conflict) {
                $rcId = AtlasNamespaceGuard::ruleConflictConditionId($rk);
                $conditionsById[$rcId] = new ConditionFact(
                    id: $rcId,
                    description: "Conflicting guard or exception facts for active rule {$rk}.",
                    category: DeficiencyCategory::CriteriaConstraint,
                    status: ConditionFact::STATUS_CONFLICTED,
                );
                $basesByConditionId[$rcId] = new ResolutionConditionBasis(
                    conditionId: $rcId,
                    requiredTargetScope: $request->scope,
                    resolutionClaimScope: "Rule conflict guard for {$rk}.",
                    requiredEvidenceKinds: [],
                    dependsOnAbsenceOfUnobservedCode: false,
                );
                if (! in_array($rcId, $requiredResolutionConditionIds, true)) {
                    $requiredResolutionConditionIds[] = $rcId;
                }
            }

            // CE-05: Competing authorized approval and rejection -> ALWAYS surface STATUS_CONFLICTED into SDA
            if ($adoptEval->decisionState === AtlasAdoptionDecisionState::Conflict) {
                $acId = AtlasNamespaceGuard::adoptionConflictConditionId($rk);
                $conditionsById[$acId] = new ConditionFact(
                    id: $acId,
                    description: "Competing authorized approval and rejection records for rule {$rk}.",
                    category: DeficiencyCategory::CriteriaConstraint,
                    status: ConditionFact::STATUS_CONFLICTED,
                );
                $basesByConditionId[$acId] = new ResolutionConditionBasis(
                    conditionId: $acId,
                    requiredTargetScope: $request->scope,
                    resolutionClaimScope: "Adoption conflict guard for {$rk}.",
                    requiredEvidenceKinds: [],
                    dependsOnAbsenceOfUnobservedCode: false,
                );
                if (! in_array($acId, $requiredResolutionConditionIds, true)) {
                    $requiredResolutionConditionIds[] = $acId;
                }
                $policyConflictReasons[] = 'adoption_approval_rejection_conflict:'.$rk;
            }

            // CE-07c & CE-08a: Active ELIGIBLE_FOR_REVIEW rule -> enforce derivedConditionId & adoption block on resolution claim!
            if ($eval->sa01State === AtlasEvaluationState::EligibleForReview && $request->lifecycle->explicitResolutionCriteriaMet) {
                if (! in_array($cid, $requiredResolutionConditionIds, true)) {
                    $requiredResolutionConditionIds[] = $cid;
                }
                if (! $adoptEval->adopted || $adoptEval->status !== AtlasAdoptionStatus::Satisfied) {
                    $adoptBlockId = AtlasNamespaceGuard::adoptionBlockedConditionId($rk);
                    $conditionsById[$adoptBlockId] = new ConditionFact(
                        id: $adoptBlockId,
                        description: "Independent adoption and satisfied condition verification required for rule {$rk}.",
                        category: DeficiencyCategory::CriteriaConstraint,
                        status: ($adoptEval->status === AtlasAdoptionStatus::Conflict || $adoptEval->decisionState === AtlasAdoptionDecisionState::Conflict)
                            ? ConditionFact::STATUS_CONFLICTED
                            : ConditionFact::STATUS_UNDETERMINED,
                    );
                    $basesByConditionId[$adoptBlockId] = new ResolutionConditionBasis(
                        conditionId: $adoptBlockId,
                        requiredTargetScope: $request->scope,
                        resolutionClaimScope: "Independent adoption gate for {$rk}.",
                        requiredEvidenceKinds: [],
                        dependsOnAbsenceOfUnobservedCode: false,
                    );
                    if (! in_array($adoptBlockId, $requiredResolutionConditionIds, true)) {
                        $requiredResolutionConditionIds[] = $adoptBlockId;
                    }
                }
            }

            // CE-08a: CANDIDATE_ONLY (unaccepted rule, e.g. R3) or NEEDS_EVIDENCE MUST NEVER be promoted to Resolved via caller additionalConditions!
            if (
                ($eval->sa01State === AtlasEvaluationState::CandidateOnly || $eval->sa01State === AtlasEvaluationState::NeedsEvidence)
                && $request->lifecycle->explicitResolutionCriteriaMet
                && (isset($callerConditionIds[$cid]) || in_array($cid, $requiredResolutionConditionIds, true))
            ) {
                $adoptBlockId = AtlasNamespaceGuard::adoptionBlockedConditionId($rk);
                $conditionsById[$adoptBlockId] = new ConditionFact(
                    id: $adoptBlockId,
                    description: "Rule {$rk} is {$eval->sa01State->value} and cannot be promoted to Resolved without eligibility and independent adoption.",
                    category: DeficiencyCategory::CriteriaConstraint,
                    status: ConditionFact::STATUS_UNDETERMINED,
                );
                $basesByConditionId[$adoptBlockId] = new ResolutionConditionBasis(
                    conditionId: $adoptBlockId,
                    requiredTargetScope: $request->scope,
                    resolutionClaimScope: "Eligibility and independent adoption gate for {$rk}.",
                    requiredEvidenceKinds: [],
                    dependsOnAbsenceOfUnobservedCode: false,
                );
                if (! in_array($adoptBlockId, $requiredResolutionConditionIds, true)) {
                    $requiredResolutionConditionIds[] = $adoptBlockId;
                }
            }
        }

        // Validate & deduplicate merged condition dependencies across active rules (CE-09)
        $dependencies = ConditionDependency::validateAndNormalizeSet($rawDependencies);

        // 4. Filter caller evidences to reject self-supporting or unanalyzed origins
        $sanitizedEvidences = [];
        foreach ($request->evidences as $ev) {
            $originAttr = $ev->attributes['atlas_origin'] ?? null;
            if (
                $originAttr === FeatureOrigin::AtlasInferredCandidate->value
                || $originAttr === FeatureOrigin::UnanalyzedOrUnknown->value
            ) {
                $atlasWarnings[] = 'rejected_self_supporting_or_unanalyzed_evidence:'.$ev->id;

                continue;
            }
            $sanitizedEvidences[] = $ev;
        }

        // 4b. CE-06 / INV-ATLAS-04: Reuse audited SDA `DiagnosisEvaluators::evaluateEvidenceApplicability()`
        //     directly so Atlas NEVER accepts an evidence item that SDA rejects as inapplicable!
        $provisionalInput = new DiagnosisInput(
            target: $request->target,
            graph: $request->graph,
            verificationReport: $request->verificationReport,
            coverageReport: $request->coverageReport,
            manifest: $request->manifest,
            traversalResults: $request->traversalResults,
            conditions: array_values($conditionsById),
            evidences: $sanitizedEvidences,
            hypotheses: [],
            lifecycle: $request->lifecycle,
            unresolvedReferences: $request->unresolvedReferences,
            sourceAnalysisTruncated: $request->sourceAnalysisTruncated,
        );
        $evidenceSupport = AtlasEvidenceSupport::evaluate($provisionalInput);

        if ($request->lifecycle->explicitResolutionCriteriaMet) {
            $reqSnapshot = array_values(array_unique($requiredResolutionConditionIds));
            foreach ($reqSnapshot as $reqCid) {
                $basis = $basesByConditionId[$reqCid] ?? null;
                $cond = $conditionsById[$reqCid] ?? null;
                if ($basis === null || $cond === null) {
                    continue;
                }

                $presentKinds = $evidenceSupport->presentKinds[$reqCid] ?? [];
                $missingKinds = [];
                foreach ($basis->requiredEvidenceKinds as $neededKind) {
                    if (! isset($presentKinds[$neededKind])) {
                        $missingKinds[] = $neededKind;
                    }
                }
                if ($missingKinds !== []) {
                    $evBlockId = AtlasNamespaceGuard::requiredEvidenceKindsConditionId($reqCid);
                    $conditionsById[$evBlockId] = new ConditionFact(
                        id: $evBlockId,
                        description: "Missing applicable required evidence kinds for {$reqCid}: ".implode(', ', $missingKinds),
                        category: DeficiencyCategory::InformationState,
                        status: ConditionFact::STATUS_UNDETERMINED,
                    );
                    $basesByConditionId[$evBlockId] = new ResolutionConditionBasis(
                        conditionId: $evBlockId,
                        requiredTargetScope: $basis->requiredTargetScope,
                        resolutionClaimScope: $basis->resolutionClaimScope,
                        requiredEvidenceKinds: [],
                        dependsOnAbsenceOfUnobservedCode: false,
                    );
                    if (! in_array($evBlockId, $requiredResolutionConditionIds, true)) {
                        $requiredResolutionConditionIds[] = $evBlockId;
                    }
                }
            }
        }

        // 5. Evaluate EC-A01-R mandatory audits via single shared implementation on AtlasAdoptionEvaluation
        $requiredAuditKeys = [];
        foreach ($activeRules as $rule) {
            foreach ($rule->resolutionBasis->requiredAuditKeys as $k) {
                $requiredAuditKeys[] = $k;
            }
        }
        foreach (array_unique([...$requiredResolutionConditionIds, ...$heldConditionIds]) as $conditionId) {
            foreach ($basesByConditionId[$conditionId]->requiredAuditKeys ?? [] as $k) {
                $requiredAuditKeys[] = $k;
            }
        }
        $requiredAuditKeys = array_values(array_unique($requiredAuditKeys));
        sort($requiredAuditKeys, SORT_STRING);

        $auditResult = AtlasAdoptionEvaluation::evaluateMandatoryAudits(
            $requiredAuditKeys,
            $request->facts,
            $request->scope,
            $snapshot,
            $request->targetId,
        );
        $missingAuditKeys = $auditResult['missing'];
        $conflictedAuditKeys = $auditResult['conflicted'];

        if (
            $requiredAuditKeys !== []
            && (! $request->auditContractPinned || $missingAuditKeys !== [] || $conflictedAuditKeys !== [])
        ) {
            $auditCondId = AtlasNamespaceGuard::mandatoryAuditConditionId();
            $auditStatus = $conflictedAuditKeys !== [] ? ConditionFact::STATUS_CONFLICTED : ConditionFact::STATUS_UNDETERMINED;
            $conditionsById[$auditCondId] = new ConditionFact(
                id: $auditCondId,
                description: 'All EC-A01-R mandatory audit obligations must be pinned, reachable, and non-conflicted.',
                category: DeficiencyCategory::CriteriaConstraint,
                status: $auditStatus,
            );
            $basesByConditionId[$auditCondId] = new ResolutionConditionBasis(
                conditionId: $auditCondId,
                requiredTargetScope: $request->scope,
                resolutionClaimScope: 'Mandatory audit obligation completeness.',
                requiredEvidenceKinds: [DiagnosisEvidence::KIND_SPECIFICATION],
                requiredAuditKeys: $requiredAuditKeys,
                dependsOnAbsenceOfUnobservedCode: false,
            );
            if (! in_array($auditCondId, $requiredResolutionConditionIds, true)) {
                $requiredResolutionConditionIds[] = $auditCondId;
            }
        }

        // 6. Enforce OBS-G3-R4-01 policy via sealed AtlasPolicyDeclaration::evaluate() (CE-04, CE-07)
        $requiredResolutionConditionIds = array_values(array_unique($requiredResolutionConditionIds));
        sort($requiredResolutionConditionIds, SORT_STRING);

        foreach ($requiredResolutionConditionIds as $reqCondId) {
            $basis = $basesByConditionId[$reqCondId] ?? null;
            if ($basis !== null) {
                foreach ($basis->requiredTraversalSpecs as $tr) {
                    $addTraversal($tr, 'condition:'.$reqCondId);
                }
            }
        }
        $traversalsById = [];
        $traversalProjection = [];
        ksort($traversalObligations, SORT_STRING);
        $allocatedIds = $traversalObligations;
        foreach ($traversalObligations as $id => $definitions) {
            ksort($definitions, SORT_STRING);
            foreach ($definitions as $contract => $entry) {
                $traversal = $entry['requirement'];
                if (count($definitions) > 1) {
                    $uniqueId = $id.'#'.hash('sha256', $contract);
                    while (isset($allocatedIds[$uniqueId])) {
                        $uniqueId .= '#';
                    }
                    $allocatedIds[$uniqueId] = true;
                    $traversal = new TraversalRequirement(
                        $uniqueId, $traversal->purpose, $traversal->expectedStart, $traversal->expectedTarget,
                        $traversal->direction, $traversal->requiredRelationTypes, $traversal->requireCompleteResultSet,
                    );
                }
                $traversalsById[] = $traversal;
                $origins = array_keys($entry['origins']);
                sort($origins, SORT_STRING);
                $traversalProjection[] = ['sda_id' => $traversal->id, 'contract' => json_decode($contract, true, flags: JSON_THROW_ON_ERROR), 'origins' => $origins];
            }
        }

        if ($request->allowCoverageWaiver
            && (! $request->lifecycle->explicitResolutionCriteriaMet || ! AtlasEvidenceSupport::hasCurrentFocus($request->target, $request->graph->snapshot, $request->manifest))) {
            $extraWaiverDeniedReasons[] = 'unverified_local_resolution_context';
        }

        $policyDeclaration = AtlasPolicyDeclaration::evaluate(
            target: $request->target,
            snapshot: $snapshot,
            requiredResolutionConditionIds: $requiredResolutionConditionIds,
            basesByConditionId: $basesByConditionId,
            declaredTraversalRequirements: $traversalsById,
            requiredAuditKeys: $requiredAuditKeys,
            missingAuditKeys: $missingAuditKeys,
            conflictedAuditKeys: $conflictedAuditKeys,
            auditContractPinned: $request->auditContractPinned,
            allowCoverageWaiver: $request->allowCoverageWaiver,
            coverageWaiverReason: $request->coverageWaiverReason,
            resolutionClaimScope: $request->resolutionClaimScope,
            requireCompleteExploration: $request->requireCompleteExploration,
            extraWaiverDeniedReasons: $extraWaiverDeniedReasons,
            evidenceSupport: $evidenceSupport,
        );

        // 7. Assemble Hypotheses — ALWAYS retain Open-World sentinel `OtherUnidentified`
        foreach ($request->additionalHypotheses as $h) {
            if (isset($hypothesesById[$h->id])) {
                if (
                    $hypothesesById[$h->id]->toArray() !== $h->toArray()
                    || $hypothesesById[$h->id]->isDefectDeniedByFixedValue !== $h->isDefectDeniedByFixedValue
                ) {
                    self::recordHypothesisDefinitionConflict(
                        $h->id,
                        $conditionsById,
                        $basesByConditionId,
                        $requiredResolutionConditionIds,
                        $policyConflictReasons,
                        $atlasWarnings,
                    );
                }

                continue;
            }
            $hypothesesById[$h->id] = $h;
        }
        if ($hypothesesById === []) {
            foreach (DiagnosticHypothesis::defaultOpenWorldStarterSet() as $h) {
                $hypothesesById[$h->id] = $h;
            }
        }

        $hasOtherUnidentified = false;
        foreach ($hypothesesById as $h) {
            if ($h->kind === HypothesisKind::OtherUnidentified) {
                $hasOtherUnidentified = true;

                break;
            }
        }
        if (! $hasOtherUnidentified) {
            // A caller or rule may legitimately use the default ID for a known hypothesis.
            $baseId = 'hyp.other_unidentified';
            $sentinelId = $baseId;
            if (isset($hypothesesById[$baseId])) {
                $occupied = $hypothesesById;
                foreach ($probesByKey as $probe) {
                    foreach ($probe->allowedOutcomesByHypothesisId as $id => $_) {
                        $occupied[$id] = true;
                    }
                }
                $suffix = 0;
                do {
                    $sentinelId = $baseId.'.'.(++$suffix);
                } while (isset($occupied[$sentinelId]));
            }
            $hypothesesById[$sentinelId] = new DiagnosticHypothesis(
                id: $sentinelId,
                kind: HypothesisKind::OtherUnidentified,
                summary: 'Open-world residual hypothesis not covered by current catalog.',
            );
        }

        ksort($conditionsById, SORT_STRING);
        ksort($hypothesesById, SORT_STRING);
        ksort($probesByKey, SORT_STRING);

        // 8. Build unmodified G3-P01-F3 DiagnosisInput and invoke unmodified StructuralDeficiencyDiagnoser
        $buildDiagnosisInput = static fn (array $conditions, array $requiredIds): DiagnosisInput => new DiagnosisInput(
            target: $request->target,
            graph: $request->graph,
            verificationReport: $request->verificationReport,
            coverageReport: $request->coverageReport,
            manifest: $request->manifest,
            traversalResults: $request->traversalResults,
            conditions: $conditions,
            evidences: $sanitizedEvidences,
            hypotheses: array_values($hypothesesById),
            lifecycle: $request->lifecycle,
            requiredResolutionConditionIds: $requiredIds,
            requireCoverageForResolution: $policyDeclaration->effectiveRequireCoverageForResolution,
            requireCompleteExploration: $policyDeclaration->effectiveRequireCompleteExploration,
            traversalRequirements: $traversalsById,
            requireCodeFixVerificationForResolution: $request->requireCodeFixVerificationForResolution || $policyDeclaration->coverageWaiverGranted,
            requireMarkerRemovalForResolution: $request->requireMarkerRemovalForResolution,
            unresolvedReferences: $request->unresolvedReferences,
            sourceAnalysisTruncated: $request->sourceAnalysisTruncated,
        );

        $diagnosisResult = $diagnoser->diagnose($buildDiagnosisInput(array_values($conditionsById), $requiredResolutionConditionIds));

        // Detect the EC-E02 conflict on the candidate diagnosis, then send it through SDA's own condition gate.
        $onlyConfirmedFixed = false;
        $unresolvedFixedMeaning = false;
        if (count($diagnosisResult->survivingKnownHypothesisIds) === 1) {
            $soleSurvivingHypothesisId = $diagnosisResult->survivingKnownHypothesisIds[0];
            foreach ($diagnosisResult->evaluatedHypotheses as $evaluatedHypothesis) {
                $sole = $evaluatedHypothesis->hypothesis;
                if ($sole->id !== $soleSurvivingHypothesisId || $sole->kind !== HypothesisKind::ConfirmedFixedValue) {
                    continue;
                }
                $supported = $evaluatedHypothesis->status === HypothesisEvaluationStatus::Supported;
                $noRequirements = $evaluatedHypothesis->status === HypothesisEvaluationStatus::Undetermined
                    && $sole->requiredSatisfiedConditionIds === [];
                $deniesDefect = $sole->isDefectDeniedByFixedValue
                    || $sole->semanticRole === HypothesisSemanticRole::DefectDeniedByFixedValue;
                $onlyConfirmedFixed = $deniesDefect && ($supported || $noRequirements);

                // An unspecified claim cannot clear an eligible defect. Keep its DTO unchanged.
                // A supported deficiency already blocks resolution on its own (no contrary assertion).
                $unresolvedFixedMeaning = ! $deniesDefect
                    && $sole->semanticRole === HypothesisSemanticRole::Unspecified
                    && ! ($supported && $sole->impliedDeficiencies !== [])
                    && ($supported || $noRequirements || $diagnosisResult->status === DiagnosisStatus::Resolved);

                break;
            }
        }
        $fixedConflicts = [];
        foreach ($evaluations as $eval) {
            if ($eval->sa01State === AtlasEvaluationState::Conflict) {
                $policyConflictReasons[] = 'atlas_rule_guard_or_exception_conflict:'.$eval->ruleCompositeKey();
            }
            if (($onlyConfirmedFixed || $unresolvedFixedMeaning) && $eval->sa01State === AtlasEvaluationState::EligibleForReview) {
                $reason = 'confirmed_fixed_conflicts_with_eligible_deficiency_rule:'.$eval->ruleCompositeKey();
                $fixedConflicts[] = $eval;
                $policyConflictReasons[] = $reason;
            }
        }
        if ($fixedConflicts !== []) {
            // Reserve IDs outside the caller's condition and hypothesis references. The control condition
            // must not change which hypotheses survive or be counted as independent evidence.
            $occupiedIds = array_fill_keys([...array_keys($conditionsById), ...$requiredResolutionConditionIds], true);
            foreach ($hypothesesById as $hypothesis) {
                foreach ([...$hypothesis->requiredSatisfiedConditionIds, ...$hypothesis->refutingConditionIds] as $conditionId) {
                    $occupiedIds[$conditionId] = true;
                }
            }
            $fixedHypothesisId = $diagnosisResult->survivingKnownHypothesisIds[0];
            foreach ($fixedConflicts as $eval) {
                $ruleKey = $eval->ruleCompositeKey();
                $conditionId = AtlasNamespaceGuard::RESERVED_PREFIX.'confirmed_fixed_conflict.'.$ruleKey;
                while (isset($occupiedIds[$conditionId])) {
                    $conditionId .= '#';
                }
                $occupiedIds[$conditionId] = true;
                $conditionsById[$conditionId] = new ConditionFact(
                    id: $conditionId,
                    description: "Confirmed fixed hypothesis {$fixedHypothesisId} conflicts with eligible rule {$ruleKey} (condition {$eval->derivedConditionId}, scope {$eval->scope}, target {$eval->targetId}).",
                    category: DeficiencyCategory::CriteriaConstraint,
                    status: ConditionFact::STATUS_CONFLICTED,
                );
                $requiredResolutionConditionIds[] = $conditionId;
            }
            $diagnosisResult = $diagnoser->diagnose($buildDiagnosisInput(array_values($conditionsById), $requiredResolutionConditionIds));
        }
        $policyConflictReasons = array_values(array_unique($policyConflictReasons));
        sort($policyConflictReasons, SORT_STRING);
        $policyConflictDetected = $policyConflictReasons !== [];

        // 10. Classify resolution (RESOLVED placeholder vs COMPLIANT without placeholder vs UNRESOLVED)
        if ($diagnosisResult->status === DiagnosisStatus::Resolved && ! $policyConflictDetected) {
            $resolutionClass = $request->lifecycle->placeholderCandidatePresent
                ? self::RESOLUTION_CLASS_RESOLVED_PLACEHOLDER
                : self::RESOLUTION_CLASS_COMPLIANT_WITHOUT_PLACEHOLDER;
        } else {
            $resolutionClass = self::RESOLUTION_CLASS_UNRESOLVED;
        }

        // 11. Separate question candidates, question generation eligibility, question necessity, and manual review (CE-09)
        $questionCandidates = [];
        foreach ($evaluations as $eval) {
            if (
                $eval->applicabilityStatus === AtlasApplicabilityStatus::Applicable
                && in_array($eval->sa01State, [AtlasEvaluationState::EligibleForReview, AtlasEvaluationState::NeedsEvidence, AtlasEvaluationState::CandidateOnly], true)
            ) {
                $questionCandidates[] = [
                    'rule_id' => $eval->ruleId,
                    'rule_version' => $eval->ruleVersion,
                    'condition_id' => $eval->derivedConditionId,
                    'sa01_state' => $eval->sa01State->value,
                    'missing_keys' => $eval->missingKeys,
                    'target_id' => $eval->targetId,
                    'scope' => $eval->scope,
                ];
            }
        }

        $isOutOfScopeTarget = $request->target->targetGranularity === DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE;
        $isNonEligibleStatus = $isOutOfScopeTarget
            || $diagnosisResult->status === DiagnosisStatus::InvalidInput
            || $diagnosisResult->status === DiagnosisStatus::TargetNotFound;
        $allEvaluatedExcludedWithoutPlaceholder = $matchedRuleCompositeKeys === []
            && $excludedRuleCompositeKeys !== []
            && ! $request->lifecycle->placeholderCandidatePresent
            && ! $policyConflictDetected;

        [$questionContextStatus, $questionContext, $questionContextBinding] = self::projectQuestionContext($request);
        $requiresFreshContext = $questionContextStatus !== null && $questionContextStatus !== 'current_verified';
        $probeConflict = array_any($atlasWarnings, static fn (string $warning): bool => str_starts_with($warning, 'probe_'));
        $questionGenerationEligible = $resolutionClass === self::RESOLUTION_CLASS_UNRESOLVED
            && ! $isNonEligibleStatus
            && ! $allEvaluatedExcludedWithoutPlaceholder;

        $questionRequired = $questionGenerationEligible
            && ! ($onlyConfirmedFixed && $diagnosisResult->status === DiagnosisStatus::Resolved)
            && ($questionCandidates !== [] || $diagnosisResult->undeterminedConditions !== [] || $diagnosisResult->conflictedConditions !== [] || $request->lifecycle->placeholderCandidatePresent);

        $questionGenerationEligible = $questionGenerationEligible && ! $requiresFreshContext && ! $probeConflict;

        $manualReviewRequired = $isOutOfScopeTarget || $requiresFreshContext || $probeConflict
            || $policyConflictDetected
            || $diagnosisResult->status === DiagnosisStatus::HoldCoverage
            || $diagnosisResult->status === DiagnosisStatus::HoldExplorationLimits
            || $diagnosisResult->status === DiagnosisStatus::Conflict
            || $diagnosisResult->status === DiagnosisStatus::InvalidInput
            || $unknownOrUncatalogued;

        $atlasWarnings = array_values(array_unique($atlasWarnings));
        sort($atlasWarnings, SORT_STRING);

        return new self(
            patternEvaluations: $evaluations,
            adoptionEvaluations: $adoptions,
            policyDeclaration: $policyDeclaration,
            diagnosisResult: $diagnosisResult,
            matchedRuleIds: $uniqueMatchedRuleIds,
            matchedRuleCompositeKeys: $matchedRuleCompositeKeys,
            excludedRuleCompositeKeys: $excludedRuleCompositeKeys,
            competingMatchedRuleIds: $competingMatchedRuleIds,
            unknownOrUncataloguedStructure: $unknownOrUncatalogued,
            policyConflictDetected: $policyConflictDetected,
            policyConflictReasons: $policyConflictReasons,
            conditionDependencies: $dependencies,
            probeCompatibility: array_values($probesByKey),
            resolutionClassification: $resolutionClass,
            questionRequired: $questionRequired,
            questionGenerationEligible: $questionGenerationEligible,
            manualReviewRequired: $manualReviewRequired,
            questionCandidates: $questionCandidates,
            c5QuestionContext: $questionContext,
            questionContextStatus: $questionContextStatus,
            questionContextBinding: $questionContextBinding,
            traversalObligations: $traversalProjection,
            probeDefinitions: $probeDefinitions,
            atlasWarnings: $atlasWarnings,
        );
    }

    /**
     * Perturb (Issue #45 X3) downstream bridge payload (G3-P02-F1 / CE-09 / INV-ATLAS-08, 09).
     *
     * @return array<string, mixed>
     */
    public function toPerturbPayload(): array
    {
        $sdaSummary = $this->diagnosisResult->toAtlasPerturbSummary();

        $pendingObligations = [];
        if ($this->policyDeclaration->missingAuditKeys !== []) {
            $pendingObligations[] = 'missing_required_audits:'.implode(',', $this->policyDeclaration->missingAuditKeys);
        }
        if ($this->policyDeclaration->conflictedAuditKeys !== []) {
            $pendingObligations[] = 'conflicted_required_audits:'.implode(',', $this->policyDeclaration->conflictedAuditKeys);
        }
        if (! $this->policyDeclaration->auditContractPinned && $this->policyDeclaration->requiredAuditKeys !== []) {
            $pendingObligations[] = 'audit_contract_not_pinned';
        }
        if ($this->diagnosisResult->status !== DiagnosisStatus::Resolved) {
            $pendingObligations[] = 'sda_status_not_resolved:'.$this->diagnosisResult->status->value;
        }
        if ($this->manualReviewRequired && ! $this->questionGenerationEligible) {
            $pendingObligations[] = 'manual_review_required_outside_automated_question_scope';
        }

        // Compute explicit unmapped surviving hypotheses per probe so unmapped is NEVER confused with impossible (CE-09)
        $survivingHypIds = $this->diagnosisResult->survivingHypothesisIds;
        $probeMatrix = [];
        foreach ($this->probeCompatibility as $probe) {
            $unmapped = [];
            foreach ($survivingHypIds as $hid) {
                $isUndetermined = array_any($this->probeDefinitions[$probe->probeKey], static fn (array $source): bool => in_array($hid, $source['hypotheses'], true) && ! array_key_exists($hid, $source['definition']['allowed_outcomes_by_hypothesis_id']));
                if ($isUndetermined || ! array_key_exists($hid, $probe->allowedOutcomesByHypothesisId)) {
                    $unmapped[] = $hid;
                }
            }
            sort($unmapped, SORT_STRING);
            $entry = $probe->toArray();
            $entry['unmapped_surviving_hypothesis_ids'] = $unmapped;
            foreach ($unmapped as $id) {
                unset($entry['allowed_outcomes_by_hypothesis_id'][$id]);
            }
            $entry['source_definitions'] = $this->probeDefinitions[$probe->probeKey];
            $entry['unmapped_hypothesis_compatibility_semantics'] = 'undetermined_compatibility_never_treated_as_impossible';
            $probeMatrix[] = $entry;
        }

        return [
            'sda_summary' => $sdaSummary,
            'atlas_pattern_evaluations' => array_map(
                static fn (AtlasPatternEvaluation $e): array => $e->toArray(),
                $this->patternEvaluations,
            ),
            'atlas_adoption_evaluations' => array_map(
                static fn (AtlasAdoptionEvaluation $a): array => $a->toArray(),
                $this->adoptionEvaluations,
            ),
            'matched_rule_ids' => $this->matchedRuleIds,
            'matched_rule_composite_keys' => $this->matchedRuleCompositeKeys,
            'excluded_rule_composite_keys' => $this->excludedRuleCompositeKeys,
            'competing_matched_rule_ids' => $this->competingMatchedRuleIds,
            'unknown_or_uncatalogued_structure' => $this->unknownOrUncataloguedStructure,
            'policy_conflict_detected' => $this->policyConflictDetected,
            'policy_conflict_reasons' => $this->policyConflictReasons,
            'condition_dependencies' => array_map(
                static fn (ConditionDependency $d): array => $d->toArray(),
                $this->conditionDependencies,
            ),
            'condition_dependencies_inferred_by_sda' => false,
            'probe_compatibility_matrix' => $probeMatrix,
            'unmapped_hypothesis_compatibility_policy' => 'undetermined_compatibility_never_treated_as_impossible',
            'required_audit_status' => [
                'contract_pinned' => $this->policyDeclaration->auditContractPinned,
                'required_keys' => $this->policyDeclaration->requiredAuditKeys,
                'missing_keys' => $this->policyDeclaration->missingAuditKeys,
                'conflicted_keys' => $this->policyDeclaration->conflictedAuditKeys,
                'complete' => $this->policyDeclaration->auditContractPinned
                    && $this->policyDeclaration->missingAuditKeys === []
                    && $this->policyDeclaration->conflictedAuditKeys === [],
            ],
            'pending_obligations' => $pendingObligations,
            'resolution_classification' => $this->resolutionClassification,
            'question_required' => $this->questionRequired,
            'question_generation_eligible' => $this->questionGenerationEligible,
            'manual_review_required' => $this->manualReviewRequired,
            'question_candidates' => $this->questionCandidates,
            'c5_question_context' => $this->c5QuestionContext,
            'question_context_status' => $this->questionContextStatus,
            'question_context_binding' => $this->questionContextBinding,
            'question_context_reacquisition_required' => $this->questionContextStatus !== null && $this->questionContextStatus !== 'current_verified',
            'traversal_obligations' => $this->traversalObligations,
            'policy_declaration' => $this->policyDeclaration->toArray(),
            'atlas_warnings' => $this->atlasWarnings,
            'guarantee_limitations' => [
                'pattern_match_is_not_placeholder_truth' => true,
                'pattern_match_is_not_verified_evidence' => true,
                'eidora_canonical_equivalence_claimed' => false,
                'autonomous_pattern_discovery_implemented' => false,
                'real_code_placeholder_completeness_proven' => false,
                'external_evidence_authenticity_proven' => false,
                'perturb_optimal_selection_implemented' => false,
                'direct_sda_bypass_covered_by_atlas_guard' => false,
            ],
        ];
    }

    /** @return array{?string, array<string, mixed>|null, array<string, mixed>|null} */
    private static function projectQuestionContext(AtlasDiagnosisRequest $request): array
    {
        $context = $request->c5QuestionContext;
        if ($context === null) {
            return [null, null, null];
        }
        $target = $request->target;
        $focus = $target->focusLocation;
        $code = $context['code'] ?? null;
        $file = $context['file'] ?? null;
        $snippet = $context['snippet'] ?? null;
        if ($focus === null || $target->structureRef === null || $target->kariCode === null
            || ! is_string($code) || ! is_string($file) || ! is_string($snippet)) {
            return ['unverified', null, null];
        }
        if (! AtlasPatternEvaluation::targetMatchesGraph($target, $request->graph)
            || $target->targetGranularity === DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE
            || $code !== $target->kariCode || $file !== $focus->path) {
            return ['subject_mismatch', null, null];
        }

        $source = $request->questionSourceContents;
        if ($source === null || ! AtlasEvidenceSupport::hasCurrentFocus($request->target, $request->graph->snapshot, $request->manifest)) {
            if ($request->questionContextSnapshot !== null
                && ! $request->questionContextSnapshot->equals($request->graph->snapshot)) {
                return ['historical', null, null];
            }

            return ['unverified', null, null];
        }
        if (hash('sha256', $source) !== $focus->contentSha256) {
            return ['content_mismatch', null, null];
        }
        // Follow GraphInput::countLines. A lone CR is data, a final LF adds no virtual line.
        $lines = preg_split('/\r\n|\n/', $source);
        if ($lines === false || $source === '') {
            return ['content_mismatch', null, null];
        }
        if (str_ends_with($source, "\n")) {
            array_pop($lines);
        }
        if ($focus->endLine > count($lines)
            || ! str_contains(implode("\n", array_slice($lines, $focus->startLine - 1, $focus->endLine - $focus->startLine + 1)), str_replace("\r\n", "\n", trim($snippet)))) {
            return ['content_mismatch', null, null];
        }

        if (! self::targetInManifest($request) || ! self::knownHashesAgree($request, $focus)) {
            return ['unverified', null, null];
        }

        return [
            'current_verified',
            ['code' => $code, 'file' => $file, 'snippet' => $snippet],
            array_intersect_key($target->toArray(), array_fill_keys([
                'snapshot', 'structure_node_id', 'focus_location', 'target_granularity', 'kari_code', 'kari_binding_established',
            ], true)),
        ];
    }

    private static function knownHashesAgree(AtlasDiagnosisRequest $request, SourceRange $focus): bool
    {
        $graph = $request->graph;
        $coverage = $request->coverageReport;
        if ($coverage !== null && $coverage->snapshot->equals($graph->snapshot)) {
            $records = array_filter($coverage->fileRecords, static fn ($record) => $record->logicalPath === $focus->path);
            if (count($records) === 1) {
                $record = reset($records);
                if ($record->snapshot->equals($graph->snapshot)
                    && $record->status !== $record->status::Excluded
                    && $record->contentSha256 !== $focus->contentSha256) {
                    return false;
                }
            }
        }

        // hasCurrentFocus already established one in-scope entry. Do not discard a conflicting hash.
        foreach ($graph->nodes as $node) {
            $source = $node->source;
            if ($node->type !== StructureType::File || $source?->path !== $focus->path || $source->contentSha256 === null
                || AtlasReferenceValidation::currentNode($graph, $node->reference->nodeId) !== $node) {
                continue;
            }
            foreach ($request->manifest->files ?? [] as $file) {
                if ($file->logicalPath === $source->path && $source->endLine <= $file->lineCount
                    && $source->contentSha256 !== $focus->contentSha256) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Conservative lattice join of two ConditionFacts sharing the same ID (CE-08d / INV-ATLAS-05, 06).
     *
     * Status precedence: CONFLICTED > KNOWN_UNSATISFIED > UNDETERMINED > KNOWN_SATISFIED,
     * and SAT + UNSAT -> CONFLICTED. Preserves union of all supporting/contradicting evidence IDs.
     *
     * @param  list<string>  $warnings
     */
    private static function mergeConditionFactsConservative(
        ConditionFact $a,
        ConditionFact $b,
        array &$warnings,
    ): ConditionFact {
        $statuses = [$a->status, $b->status];
        if (
            in_array(ConditionFact::STATUS_CONFLICTED, $statuses, true)
            || (in_array(ConditionFact::STATUS_KNOWN_SATISFIED, $statuses, true) && in_array(ConditionFact::STATUS_KNOWN_UNSATISFIED, $statuses, true))
        ) {
            $mergedStatus = ConditionFact::STATUS_CONFLICTED;
        } elseif (in_array(ConditionFact::STATUS_KNOWN_UNSATISFIED, $statuses, true)) {
            $mergedStatus = ConditionFact::STATUS_KNOWN_UNSATISFIED;
        } elseif (in_array(ConditionFact::STATUS_UNDETERMINED, $statuses, true)) {
            $mergedStatus = ConditionFact::STATUS_UNDETERMINED;
        } else {
            $mergedStatus = ConditionFact::STATUS_KNOWN_SATISFIED;
        }

        if ($a->category !== $b->category) {
            $warnings[] = "merged_condition_category_divergence:{$a->id}:{$a->category->value}:{$b->category->value}";
        }

        // Preserve category deterministically by enum value order (order-independent)
        $category = strcmp($a->category->value, $b->category->value) <= 0 ? $a->category : $b->category;
        $descs = array_values(array_unique([$a->description, $b->description]));
        sort($descs, SORT_STRING);

        return new ConditionFact(
            id: $a->id,
            description: implode(' | ', $descs),
            category: $category,
            status: $mergedStatus,
            supportingEvidenceIds: array_values(array_unique([...$a->supportingEvidenceIds, ...$b->supportingEvidenceIds])),
            contradictingEvidenceIds: array_values(array_unique([...$a->contradictingEvidenceIds, ...$b->contradictingEvidenceIds])),
        );
    }

    private static function targetInManifest(AtlasDiagnosisRequest $request): bool
    {
        $id = $request->target->structureRef?->nodeId;

        return $request->manifest === null || $id === null
            || self::nodeInManifest($request->graph, $id, $request->manifest);
    }

    // This view is only an additional test. Evaluation and SDA still receive the original graph.
    private static function graphWithUsableSites(AtlasDiagnosisRequest $request): GraphResult
    {
        $graph = $request->graph;
        $manifest = $request->manifest;
        if ($manifest === null || ! array_any($request->features, static fn ($feature) => $feature->origin === FeatureOrigin::WayfarerConfirmedRelation)) {
            return $graph;
        }

        $edges = [];
        foreach ($graph->edges as $edge) {
            if ($edge->type === RelationType::Calls
                && ($edge->site === null || ! $edge->source->snapshot->equals($graph->snapshot)
                    || ! $edge->target->snapshot->equals($graph->snapshot)
                    || ! self::nodeInManifest($graph, $edge->source->nodeId, $manifest)
                    || ! self::nodeInManifest($graph, $edge->target->nodeId, $manifest))) {
                continue;
            }
            if ($edge->site === null || self::rangeInManifest($edge->site, $manifest)) {
                $edges[] = $edge;
            }
        }

        return count($edges) === count($graph->edges) ? $graph : new GraphResult($graph->snapshot, $graph->nodes, $edges, $graph->coverage);
    }

    /** @return list<AtlasFeatureObservation> */
    private static function featuresForRule(AtlasDiagnosisRequest $request, AtlasPatternRule $rule, GraphResult $referenceGraph): array
    {
        $features = [];
        foreach ($request->features as $feature) {
            if ($feature->featureKey === $rule->patternFeatureKey) {
                $manifest = $request->manifest;
                if ($manifest !== null && in_array($feature->origin, [FeatureOrigin::FixedSourceLocalObservation, FeatureOrigin::MosaicObservedStructure, FeatureOrigin::WayfarerConfirmedRelation], true)) {
                    if ($request->target->structureRef === null && $feature->targetNodeId !== null
                        && ! self::nodeInManifest($request->graph, $feature->targetNodeId, $manifest)) {
                        continue;
                    }

                    $focus = $request->target->focusLocation;
                    $invalidRange = ($focus !== null && ! self::rangeInManifest($focus, $manifest))
                        || ($feature->focusLocation !== null && ! self::rangeInManifest($feature->focusLocation, $manifest));
                    $checkEdges = $referenceGraph !== $request->graph && $feature->origin === FeatureOrigin::WayfarerConfirmedRelation;
                    $notes = [];
                    if ($invalidRange || ($checkEdges && ! AtlasPatternEvaluation::observationApplies($feature, $rule, $referenceGraph->snapshot, $request->targetId, $request->target, $referenceGraph, $notes))) {
                        // Let the original evaluator report observations it already rejects.
                        if (AtlasPatternEvaluation::observationApplies($feature, $rule, $request->graph->snapshot, $request->targetId, $request->target, $request->graph, $notes)) {
                            continue;
                        }
                    }
                }
            }
            $features[] = $feature;
        }

        return $features;
    }

    private static function nodeInManifest(GraphResult $graph, string $id, AnalysisTargetManifest $manifest): bool
    {
        $node = AtlasReferenceValidation::currentNode($graph, $id);
        if ($node === null || ! $manifest->snapshot->equals($graph->snapshot)) {
            return false;
        }

        return $node->source === null
            ? $node->type === StructureType::File
            : self::rangeInManifest($node->source, $manifest);
    }

    private static function rangeInManifest(SourceRange $range, AnalysisTargetManifest $manifest): bool
    {
        $entries = array_filter($manifest->files, static fn ($file) => $file->logicalPath === $range->path);

        return count($entries) === 1 && reset($entries)->scopeStatus === TargetScopeStatus::InScope
            && AtlasReferenceValidation::evidenceLocationAgrees($range, $manifest->snapshot, $manifest, null);
    }

    /**
     * @param  array<string, ConditionFact>  $conditionsById
     * @param  array<string, ResolutionConditionBasis>  $basesByConditionId
     * @param  list<string>  $requiredResolutionConditionIds
     * @param  list<string>  $policyConflictReasons
     * @param  list<string>  $atlasWarnings
     */
    private static function recordHypothesisDefinitionConflict(
        string $hypothesisId,
        array &$conditionsById,
        array &$basesByConditionId,
        array &$requiredResolutionConditionIds,
        array &$policyConflictReasons,
        array &$atlasWarnings,
    ): void {
        $conditionId = AtlasNamespaceGuard::hypothesisDefinitionConflictConditionId($hypothesisId);
        if (! isset($conditionsById[$conditionId])) {
            $conditionsById[$conditionId] = new ConditionFact(
                id: $conditionId,
                description: "Conflicting definitions were supplied for hypothesis {$hypothesisId}.",
                category: DeficiencyCategory::CriteriaConstraint,
                status: ConditionFact::STATUS_CONFLICTED,
            );
            $basesByConditionId[$conditionId] = new ResolutionConditionBasis(
                conditionId: $conditionId,
                requiredTargetScope: 'internal_hypothesis_definition_conflict',
                resolutionClaimScope: "Hypothesis definition conflict for {$hypothesisId}.",
                requiredEvidenceKinds: [],
                dependsOnAbsenceOfUnobservedCode: false,
            );
        }
        if (! in_array($conditionId, $requiredResolutionConditionIds, true)) {
            $requiredResolutionConditionIds[] = $conditionId;
        }

        $reason = 'hypothesis_definition_conflict:'.$hypothesisId;
        if (! in_array($reason, $policyConflictReasons, true)) {
            $policyConflictReasons[] = $reason;
        }
        if (! in_array($reason, $atlasWarnings, true)) {
            $atlasWarnings[] = $reason;
        }
    }
}
