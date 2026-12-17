<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\HypothesisSemanticRole;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\StructureType;
use InvalidArgumentException;

/**
 * Deterministic registry for Structure Atlas diagnostic pattern rules (G3-P02-F1 / INV-ATLAS-02).
 *
 * Guarantees:
 * - Never silently overwrites an existing `(id, version)` when content differs.
 * - Exposes version lookup (`findById`, `hasMultipleVersionsForId`) so downstream evaluation
 *   never collapses distinct versions onto bare `ruleId`.
 * - Iteration order is canonically sorted by `(id, version)`, ensuring order independence.
 */
final class AtlasPatternRegistry
{
    /** @var array<string, AtlasPatternRule> */
    private array $rulesByCompositeKey = [];

    /** @var array<string, string> */
    private array $digestsByCompositeKey = [];

    /**
     * @param  mixed  $initialRules  list<AtlasPatternRule>
     */
    public function __construct(mixed $initialRules = [])
    {
        if (! is_array($initialRules) || ! array_is_list($initialRules)) {
            throw new InvalidArgumentException('initialRules must be a list of AtlasPatternRule.');
        }
        foreach ($initialRules as $rule) {
            $this->register($rule);
        }
    }

    public function register(mixed $rule): void
    {
        if (! $rule instanceof AtlasPatternRule) {
            throw new InvalidArgumentException('rule must be an instance of AtlasPatternRule.');
        }

        $key = self::compositeKey($rule->id, $rule->version);
        $digest = $rule->contentDigest();

        if (isset($this->rulesByCompositeKey[$key])) {
            if (! hash_equals($this->digestsByCompositeKey[$key], $digest)) {
                throw new InvalidArgumentException(
                    "Conflicting duplicate AtlasPatternRule registration for {$rule->id}@{$rule->version}: silent overwrite is prohibited.",
                );
            }

            return;
        }

        $this->rulesByCompositeKey[$key] = $rule;
        $this->digestsByCompositeKey[$key] = $digest;
    }

    public function get(mixed $id, mixed $version): ?AtlasPatternRule
    {
        $cleanId = GraphInput::nonBlankString($id, 'id');
        $cleanVersion = GraphInput::nonBlankString($version, 'version');

        return $this->rulesByCompositeKey[self::compositeKey($cleanId, $cleanVersion)] ?? null;
    }

    /**
     * Return all registered versions of a given rule ID in canonical version order.
     *
     * @return list<AtlasPatternRule>
     */
    public function findById(mixed $id): array
    {
        $cleanId = GraphInput::nonBlankString($id, 'id');
        $matches = [];
        foreach ($this->all() as $rule) {
            if ($rule->id === $cleanId) {
                $matches[] = $rule;
            }
        }

        return $matches;
    }

    public function hasMultipleVersionsForId(mixed $id): bool
    {
        return count($this->findById($id)) > 1;
    }

    /**
     * Return all registered rules in deterministic `(id, version)` order.
     *
     * @return list<AtlasPatternRule>
     */
    public function all(): array
    {
        $rules = array_values($this->rulesByCompositeKey);
        usort(
            $rules,
            static fn (AtlasPatternRule $a, AtlasPatternRule $b): int => strcmp($a->id, $b->id) ?: strcmp($a->version, $b->version),
        );

        return $rules;
    }

    public function count(): int
    {
        return count($this->rulesByCompositeKey);
    }

    /**
     * Exact SA-01 synthetic rule catalog (`R1`, `R2`, `R3`) from EP-H01/experiments/sa_01.py.
     */
    public static function sa01Catalog(): self
    {
        $pt01Hypotheses = [
            new DiagnosticHypothesis(
                id: 'hyp.formula_verified',
                kind: HypothesisKind::ConfirmedFixedValue,
                summary: 'Formally approved and behaviorally verified quantity-dependent formula.',
                semanticRole: HypothesisSemanticRole::VerifiedFormula,
                requiredSatisfiedConditionIds: ['output_depends_on_x'],
                refutingConditionIds: [],
                impliedDeficiencies: [],
            ),
            new DiagnosticHypothesis(
                id: 'hyp.fixed',
                kind: HypothesisKind::ConfirmedFixedValue,
                summary: 'Formally approved fixed constant or flat-rate behavior.',
                semanticRole: HypothesisSemanticRole::DefectDeniedByFixedValue,
                requiredSatisfiedConditionIds: [],
                refutingConditionIds: ['output_depends_on_x'],
                impliedDeficiencies: [],
            ),
            new DiagnosticHypothesis(
                id: 'hyp.value_temp',
                kind: HypothesisKind::PlaceholderValueOnly,
                summary: 'Provisional constant value awaiting formal value decision.',
                requiredSatisfiedConditionIds: [],
                refutingConditionIds: ['output_depends_on_x'],
                impliedDeficiencies: [DeficiencyCategory::InformationState],
            ),
            new DiagnosticHypothesis(
                id: 'hyp.formula_temp',
                kind: HypothesisKind::PlaceholderLogic,
                summary: 'Provisional constant replacing quantity-dependent formula.',
                requiredSatisfiedConditionIds: [],
                refutingConditionIds: ['output_depends_on_x'],
                impliedDeficiencies: [DeficiencyCategory::InformationState, DeficiencyCategory::StructureRelation],
            ),
            new DiagnosticHypothesis(
                id: 'hyp.bug',
                kind: HypothesisKind::ImplementationBug,
                summary: 'Unintended implementation defect violating formula requirement.',
                requiredSatisfiedConditionIds: [],
                refutingConditionIds: ['output_depends_on_x'],
                impliedDeficiencies: [DeficiencyCategory::CriteriaConstraint],
            ),
            new DiagnosticHypothesis(
                id: 'hyp.delegated',
                kind: HypothesisKind::ExternalDelegation,
                summary: 'Intentionally delegated choice within authorized bounds.',
                requiredSatisfiedConditionIds: [],
                refutingConditionIds: ['output_depends_on_x'],
                impliedDeficiencies: [],
            ),
        ];

        // CE-09 fix: every hypothesis in $pt01Hypotheses (including hyp.formula_verified) is explicitly represented;
        // hyp.other_unidentified remains unmapped under open-world undetermined-compatibility semantics.
        $pt01Probes = [
            new ProbeCompatibilityEntry(
                probeKey: 'temporary_record',
                allowedOutcomesByHypothesisId: [
                    'hyp.formula_verified' => ['0'],
                    'hyp.fixed' => ['0'],
                    'hyp.value_temp' => ['1'],
                    'hyp.formula_temp' => ['1'],
                    'hyp.bug' => ['0'],
                    'hyp.delegated' => ['0'],
                ],
                auditRequired: true,
                description: 'Independent record of temporary/provisional adoption.',
            ),
            new ProbeCompatibilityEntry(
                probeKey: 'dependence_required',
                allowedOutcomesByHypothesisId: [
                    'hyp.formula_verified' => ['1'],
                    'hyp.fixed' => ['0'],
                    'hyp.value_temp' => ['0'],
                    'hyp.formula_temp' => ['1'],
                    'hyp.bug' => ['1'],
                    'hyp.delegated' => ['0'],
                ],
                auditRequired: true,
                description: 'Specification requirement that output must depend on quantity/input.',
            ),
            new ProbeCompatibilityEntry(
                probeKey: 'delegated_choice',
                allowedOutcomesByHypothesisId: [
                    'hyp.formula_verified' => ['0'],
                    'hyp.fixed' => ['0'],
                    'hyp.value_temp' => ['0'],
                    'hyp.formula_temp' => ['0'],
                    'hyp.bug' => ['0'],
                    'hyp.delegated' => ['1'],
                ],
                auditRequired: true,
                description: 'Authorized delegation record for implementation choice.',
            ),
            new ProbeCompatibilityEntry(
                probeKey: 'hint',
                allowedOutcomesByHypothesisId: [
                    'hyp.formula_verified' => ['0', '1'],
                    'hyp.fixed' => ['0'],
                    'hyp.value_temp' => ['0', '1'],
                    'hyp.formula_temp' => ['0', '1'],
                    'hyp.bug' => ['1'],
                    'hyp.delegated' => ['0', '1'],
                ],
                auditRequired: false,
                description: 'PT-01 nondeterministic overlapping hint probe (allows both 0 and 1 in multiple hypotheses).',
            ),
        ];

        return new self([
            new AtlasPatternRule(
                id: 'R1',
                version: 'sa-01.v1',
                description: 'SA-01 pricing rule: metered quantity sensitivity requires behavioral output dependence on x unless flat_rate applies.',
                patternFeatureKey: 'pricing',
                guardKey: 'quantity_sensitive',
                exceptionKey: 'flat_rate',
                derivedConditionId: 'output_depends_on_x',
                derivedConditionDescription: 'Pricing computation output must behaviorally depend on quantity x.',
                derivedConditionCategory: DeficiencyCategory::StructureRelation,
                accepted: true,
                resolutionBasis: new ResolutionConditionBasis(
                    conditionId: 'output_depends_on_x',
                    requiredTargetScope: 'billing',
                    resolutionClaimScope: 'Behavioral dependence on x verified within declared finite scope; not general runtime completeness.',
                    requiredStructureKinds: ['function_body', 'call_consumers'],
                    requiredRelationTypes: [RelationType::Calls],
                    requiredEvidenceKinds: [DiagnosisEvidence::KIND_SPECIFICATION, DiagnosisEvidence::KIND_VERIFICATION_RECORD],
                    requiredAuditKeys: ['temporary_record', 'dependence_required', 'delegated_choice', 'quantity_sensitive', 'flat_rate'],
                    dependsOnAbsenceOfUnobservedCode: true,
                ),
                applicableScope: 'billing',
                hypothesisTemplates: $pt01Hypotheses,
                conditionDependencies: [
                    new ConditionDependency('output_depends_on_x', 'quantity_sensitive', ConditionDependency::RELATION_PREREQUISITE, 'Applies only when quantity_sensitive is established.'),
                    new ConditionDependency('output_depends_on_x', 'flat_rate', ConditionDependency::RELATION_MUTUALLY_EXCLUSIVE, 'Excluded when flat_rate exception holds.'),
                ],
                probeCompatibility: $pt01Probes,
                knownLimitations: [
                    'Synthetic SA-01 rule; not Eidora canonical Atlas.',
                    'Cannot authenticate externally declared accepted facts.',
                    'Syntactic mention of x (e.g. x - x + y) does not prove behavioral dependence.',
                ],
                requiresBehavioralObservation: true,
            ),
            new AtlasPatternRule(
                id: 'R2',
                version: 'sa-01.v1',
                description: 'SA-01 shared parameter rule: shared parameter requires compatible values across contexts unless context_split_allowed holds.',
                patternFeatureKey: 'shared_parameter',
                guardKey: 'single_value_required',
                exceptionKey: 'context_split_allowed',
                derivedConditionId: 'compatible_values',
                derivedConditionDescription: 'Shared parameter values across consumers must satisfy all active context requirements without last-write-wins.',
                derivedConditionCategory: DeficiencyCategory::CriteriaConstraint,
                accepted: true,
                resolutionBasis: new ResolutionConditionBasis(
                    conditionId: 'compatible_values',
                    requiredTargetScope: 'shared_parameter_consumers',
                    resolutionClaimScope: 'Cross-context compatibility verified for declared consumers; unseen external consumers not guaranteed.',
                    requiredStructureKinds: ['shared_parameter', 'consumer_contexts'],
                    requiredRelationTypes: [RelationType::Calls],
                    requiredEvidenceKinds: [DiagnosisEvidence::KIND_SPECIFICATION, DiagnosisEvidence::KIND_VERIFICATION_RECORD],
                    requiredAuditKeys: ['single_value_required', 'context_split_allowed'],
                    dependsOnAbsenceOfUnobservedCode: true,
                ),
                applicableScope: 'billing',
                conditionDependencies: [
                    new ConditionDependency('compatible_values', 'single_value_required', ConditionDependency::RELATION_PREREQUISITE, 'Applies only when single value across contexts is required.'),
                    new ConditionDependency('compatible_values', 'context_split_allowed', ConditionDependency::RELATION_MUTUALLY_EXCLUSIVE, 'Excluded when context split is explicitly permitted.'),
                ],
                knownLimitations: [
                    'Synthetic SA-01 rule; requires explicit context requirement facts.',
                    'Does not resolve requirement conflicts via last-write-wins.',
                ],
            ),
            new AtlasPatternRule(
                id: 'R3',
                version: 'sa-01.v1',
                description: 'SA-01 unaccepted hypothesis rule: bounded loop configurability (accepted=false -> remains CANDIDATE_ONLY).',
                patternFeatureKey: 'bounded_loop',
                guardKey: 'runtime_count_required',
                exceptionKey: 'fixed_count_allowed',
                derivedConditionId: 'configurable_count',
                derivedConditionDescription: 'Loop bound must be runtime configurable rather than hardcoded.',
                derivedConditionCategory: DeficiencyCategory::CriteriaConstraint,
                accepted: false,
                resolutionBasis: new ResolutionConditionBasis(
                    conditionId: 'configurable_count',
                    requiredTargetScope: 'loop_target',
                    resolutionClaimScope: 'Candidate rule only; cannot be formally adopted while accepted=false.',
                    requiredStructureKinds: ['control_loop'],
                    requiredEvidenceKinds: [DiagnosisEvidence::KIND_SPECIFICATION],
                    dependsOnAbsenceOfUnobservedCode: true,
                ),
                applicableScope: 'billing',
                knownLimitations: [
                    'Unaccepted hypothesis rule (accepted=false); must never produce ELIGIBLE_FOR_REVIEW or adoption.',
                ],
            ),
        ]);
    }

    /**
     * Explicit Emisys C4 variation catalog built on top of SA-01 principles without fabricating unmodeled Mosaic nodes.
     */
    public static function emisysC4Catalog(): self
    {
        return new self([
            new AtlasPatternRule(
                id: 'EM-C4-CONST',
                version: 'g3-p02.v1',
                description: 'Emisys C4 constant/hardcoded parameter candidate (e.g. Q-001 SLOT_MINUTES, Q-006 YEN_PER_HOUR): auxiliary source observation bound to enclosing class/method.',
                patternFeatureKey: 'hardcoded_business_constant',
                guardKey: 'business_rule_unconfirmed',
                exceptionKey: 'formally_fixed_or_delegated',
                derivedConditionId: 'cond.business_constant_confirmed',
                derivedConditionDescription: 'Hardcoded business constant/literal matches formally confirmed client specification.',
                derivedConditionCategory: DeficiencyCategory::InformationState,
                accepted: true,
                resolutionBasis: new ResolutionConditionBasis(
                    conditionId: 'cond.business_constant_confirmed',
                    requiredTargetScope: 'enclosing_class_or_method_constant',
                    resolutionClaimScope: 'Local constant value confirmation and source hash verification only; does not prove absence of cross-file consumers.',
                    requiredStructureKinds: [],
                    requiredRelationTypes: [],
                    requiredTraversalSpecs: [],
                    requiredEvidenceKinds: [DiagnosisEvidence::KIND_CLIENT_ANSWER, DiagnosisEvidence::KIND_VERIFICATION_RECORD],
                    requiredAuditKeys: ['business_rule_unconfirmed', 'formally_fixed_or_delegated'],
                    dependsOnAbsenceOfUnobservedCode: false,
                ),
                applicableScope: 'emisys_php_app_scope',
                requiredNodeTypes: [StructureType::ClassDefinition, StructureType::Method],
                requiredRelationTypes: [],
                requiredGranularities: [
                    DiagnosisTarget::GRANULARITY_EXACT_NODE,
                    DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
                    DiagnosisTarget::GRANULARITY_ENCLOSING_METHOD_EXPRESSION,
                ],
                hypothesisTemplates: [
                    new DiagnosticHypothesis(
                        id: 'hyp.confirmed_fixed_value',
                        kind: HypothesisKind::ConfirmedFixedValue,
                        summary: 'Formally approved fixed business constant (constantization alone is NOT proof).',
                        semanticRole: HypothesisSemanticRole::DefectDeniedByFixedValue,
                        requiredSatisfiedConditionIds: ['cond.business_constant_confirmed'],
                        refutingConditionIds: [],
                        impliedDeficiencies: [],
                    ),
                    new DiagnosticHypothesis(
                        id: 'hyp.placeholder_value_only',
                        kind: HypothesisKind::PlaceholderValueOnly,
                        summary: 'Provisional numeric/literal value awaiting client confirmation.',
                        requiredSatisfiedConditionIds: [],
                        refutingConditionIds: ['cond.business_constant_confirmed'],
                        impliedDeficiencies: [DeficiencyCategory::InformationState],
                    ),
                    new DiagnosticHypothesis(
                        id: 'hyp.placeholder_logic',
                        kind: HypothesisKind::PlaceholderLogic,
                        summary: 'Provisional constant standing in for unimplemented domain formula/rule.',
                        requiredSatisfiedConditionIds: [],
                        refutingConditionIds: ['cond.business_constant_confirmed'],
                        impliedDeficiencies: [DeficiencyCategory::InformationState, DeficiencyCategory::StructureRelation],
                    ),
                    new DiagnosticHypothesis(
                        id: 'hyp.external_delegation',
                        kind: HypothesisKind::ExternalDelegation,
                        summary: 'Value intentionally delegated to configuration or authorized policy bounds.',
                        requiredSatisfiedConditionIds: [],
                        refutingConditionIds: [],
                        impliedDeficiencies: [],
                    ),
                    new DiagnosticHypothesis(
                        id: 'hyp.implementation_bug',
                        kind: HypothesisKind::ImplementationBug,
                        summary: 'Unintended wrong literal value violating confirmed specification.',
                        requiredSatisfiedConditionIds: [],
                        refutingConditionIds: ['cond.business_constant_confirmed'],
                        impliedDeficiencies: [DeficiencyCategory::CriteriaConstraint],
                    ),
                ],
                conditionDependencies: [
                    new ConditionDependency('cond.business_constant_confirmed', 'business_rule_unconfirmed', ConditionDependency::RELATION_PREREQUISITE, 'Triggered as review candidate when business rule confirmation is lacking.'),
                    new ConditionDependency('cond.business_constant_confirmed', 'formally_fixed_or_delegated', ConditionDependency::RELATION_MUTUALLY_EXCLUSIVE, 'Excluded when formally fixed or authorized delegation is established.'),
                ],
                probeCompatibility: [
                    new ProbeCompatibilityEntry(
                        probeKey: 'client_specification_answer',
                        allowedOutcomesByHypothesisId: [
                            'hyp.confirmed_fixed_value' => ['matches_current'],
                            'hyp.placeholder_value_only' => ['differs_value'],
                            'hyp.placeholder_logic' => ['requires_formula'],
                            'hyp.external_delegation' => ['delegated_range'],
                            'hyp.implementation_bug' => ['differs_value', 'requires_formula'],
                        ],
                        auditRequired: true,
                        description: 'Client answer distinguishing fixed value, provisional value, provisional formula, delegation, or bug.',
                    ),
                    new ProbeCompatibilityEntry(
                        probeKey: 'constantization_refactor_hint',
                        allowedOutcomesByHypothesisId: [
                            'hyp.confirmed_fixed_value' => ['literal', 'class_const'],
                            'hyp.placeholder_value_only' => ['literal', 'class_const'],
                            'hyp.placeholder_logic' => ['literal', 'class_const'],
                            'hyp.external_delegation' => ['literal', 'class_const'],
                            'hyp.implementation_bug' => ['literal', 'class_const'],
                        ],
                        auditRequired: false,
                        description: 'Overlapping non-discriminating observation (Q-006): moving a literal into a class constant does NOT prove formal confirmation.',
                    ),
                ],
                knownLimitations: [
                    'PHP constants/literals are not direct G1 Mosaic nodes; relies on auxiliary source observation.',
                    'Constantization or marker deletion alone never proves resolution.',
                ],
            ),
            new AtlasPatternRule(
                id: 'EM-C4-REFACTOR',
                version: 'g3-p02.v1',
                description: 'Emisys C4 structural extraction/call-graph refactor check (e.g. Q-004 CancellationPolicy::deadline): distinguishes code extraction from specification resolution.',
                patternFeatureKey: 'extracted_helper_method',
                guardKey: 'prior_placeholder_obligation_open',
                exceptionKey: 'spec_and_callers_verified',
                derivedConditionId: 'cond.extracted_logic_spec_verified',
                derivedConditionDescription: 'Extracted helper method and its callers satisfy confirmed business specification.',
                derivedConditionCategory: DeficiencyCategory::StructureRelation,
                accepted: true,
                resolutionBasis: new ResolutionConditionBasis(
                    conditionId: 'cond.extracted_logic_spec_verified',
                    requiredTargetScope: 'extracted_method_and_callers',
                    resolutionClaimScope: 'Requires CALLS coverage and caller traversal; structural extraction alone never proves resolution.',
                    requiredStructureKinds: ['method', 'callers'],
                    requiredRelationTypes: [RelationType::Calls],
                    requiredEvidenceKinds: [DiagnosisEvidence::KIND_SPECIFICATION, DiagnosisEvidence::KIND_VERIFICATION_RECORD],
                    requiredAuditKeys: ['prior_placeholder_obligation_open', 'spec_and_callers_verified'],
                    dependsOnAbsenceOfUnobservedCode: true,
                ),
                applicableScope: 'emisys_php_app_scope',
                requiredNodeTypes: [StructureType::Method, StructureType::ClassDefinition],
                requiredRelationTypes: [RelationType::Calls],
                requiredGranularities: [
                    DiagnosisTarget::GRANULARITY_EXACT_NODE,
                    DiagnosisTarget::GRANULARITY_ENCLOSING_METHOD_EXPRESSION,
                ],
                hypothesisTemplates: [
                    new DiagnosticHypothesis(
                        id: 'hyp.refactor_without_spec_resolution',
                        kind: HypothesisKind::PlaceholderLogic,
                        summary: 'Code was extracted into a helper method, but underlying business rule remains unconfirmed.',
                        requiredSatisfiedConditionIds: [],
                        refutingConditionIds: ['cond.extracted_logic_spec_verified'],
                        impliedDeficiencies: [DeficiencyCategory::InformationState, DeficiencyCategory::StructureRelation],
                    ),
                    new DiagnosticHypothesis(
                        id: 'hyp.confirmed_extracted_rule',
                        kind: HypothesisKind::ConfirmedFixedValue,
                        summary: 'Extracted method and callers implement a formally confirmed and verified rule.',
                        semanticRole: HypothesisSemanticRole::Other,
                        requiredSatisfiedConditionIds: ['cond.extracted_logic_spec_verified'],
                        refutingConditionIds: [],
                        impliedDeficiencies: [],
                    ),
                ],
                knownLimitations: [
                    'Static CALLS extraction cannot prove absence of dynamic calls or unanalyzed callers.',
                ],
            ),
            new AtlasPatternRule(
                id: 'EM-C4-REL-OBLIGATION',
                version: 'g3-p02.v1',
                description: 'Emisys explicit cross-structure relation obligation (EC-A01-R): checked ONLY when an explicit cross-consumer relation requirement is declared.',
                patternFeatureKey: 'explicit_cross_consumer_relation',
                guardKey: 'cross_consumer_consistency_required',
                exceptionKey: 'independent_consumer_divergence_allowed',
                derivedConditionId: 'cond.cross_consumer_consistency',
                derivedConditionDescription: 'Explicitly paired consumers satisfy the declared cross-structure relation obligation.',
                derivedConditionCategory: DeficiencyCategory::CriteriaConstraint,
                accepted: true,
                resolutionBasis: new ResolutionConditionBasis(
                    conditionId: 'cond.cross_consumer_consistency',
                    requiredTargetScope: 'declared_consumer_pair',
                    resolutionClaimScope: 'Applies strictly to explicitly declared consumer pairs; never forces arbitrary cross-consumer equality when undeclared.',
                    requiredStructureKinds: ['consumer_pair'],
                    requiredRelationTypes: [RelationType::Calls],
                    requiredEvidenceKinds: [DiagnosisEvidence::KIND_SPECIFICATION, DiagnosisEvidence::KIND_VERIFICATION_RECORD],
                    requiredAuditKeys: ['cross_consumer_consistency_required', 'independent_consumer_divergence_allowed'],
                    dependsOnAbsenceOfUnobservedCode: true,
                ),
                applicableScope: 'emisys_php_app_scope',
                requiredRelationTypes: [RelationType::Calls],
                knownLimitations: [
                    'Must never be auto-triggered without explicit cross-consumer relation declaration.',
                ],
            ),
        ]);
    }

    /**
     * Combined default catalog containing both SA-01 research rules and Emisys C4 variation rules.
     */
    public static function defaultResearchAndEmisysCatalog(): self
    {
        return new self([
            ...self::sa01Catalog()->all(),
            ...self::emisysC4Catalog()->all(),
        ]);
    }

    private static function compositeKey(string $id, string $version): string
    {
        return AtlasRuleIdentity::key($id, $version);
    }
}
