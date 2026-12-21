<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\StructureType;
use InvalidArgumentException;

/**
 * Immutable Structure Atlas diagnostic pattern rule (G3-P02-F1 / INV-ATLAS-02, 05, 08).
 *
 * Enforces:
 * - Non-reserved rule ID and derivedConditionId (`atlas.*` prohibited).
 * - Consistency between `requiredRelationTypes` and `resolutionBasis->requiredRelationTypes`.
 * - Unique hypothesis IDs in `hypothesisTemplates` and unique `probeKey`s in `probeCompatibility`.
 * - Referential integrity of `probeCompatibility` hypothesis IDs against `hypothesisTemplates`.
 * - Referential integrity, non-contradiction, and ordering-acyclicity of `conditionDependencies`.
 */
final readonly class AtlasPatternRule
{
    private const ALLOWED_GRANULARITIES = [
        DiagnosisTarget::GRANULARITY_EXACT_NODE => true,
        DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED => true,
        DiagnosisTarget::GRANULARITY_ENCLOSING_METHOD_EXPRESSION => true,
        DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE => true,
    ];

    public string $id;

    public string $version;

    public string $description;

    public string $patternFeatureKey;

    public string $guardKey;

    public string $exceptionKey;

    public string $derivedConditionId;

    public string $derivedConditionDescription;

    public DeficiencyCategory $derivedConditionCategory;

    public bool $accepted;

    /** @var list<StructureType> */
    public array $requiredNodeTypes;

    /** @var list<RelationType> */
    public array $requiredRelationTypes;

    /** @var list<string> */
    public array $requiredGranularities;

    public ResolutionConditionBasis $resolutionBasis;

    /** @var list<DiagnosticHypothesis> */
    public array $hypothesisTemplates;

    /** @var list<ConditionDependency> */
    public array $conditionDependencies;

    /** @var list<ProbeCompatibilityEntry> */
    public array $probeCompatibility;

    public string $applicableScope;

    /** @var list<string> */
    public array $knownLimitations;

    public bool $requiresBehavioralObservation;

    /**
     * @param  mixed  $requiredNodeTypes  list<StructureType>
     * @param  mixed  $requiredRelationTypes  list<RelationType>
     * @param  mixed  $requiredGranularities  list<string>
     * @param  mixed  $hypothesisTemplates  list<DiagnosticHypothesis>
     * @param  mixed  $conditionDependencies  list<ConditionDependency>
     * @param  mixed  $probeCompatibility  list<ProbeCompatibilityEntry>
     * @param  mixed  $knownLimitations  list<string>
     */
    public function __construct(
        mixed $id,
        mixed $version,
        mixed $description,
        mixed $patternFeatureKey,
        mixed $guardKey,
        mixed $exceptionKey,
        mixed $derivedConditionId,
        mixed $derivedConditionDescription,
        mixed $derivedConditionCategory,
        mixed $accepted,
        mixed $resolutionBasis,
        mixed $applicableScope,
        mixed $requiredNodeTypes = [],
        mixed $requiredRelationTypes = [],
        mixed $requiredGranularities = [],
        mixed $hypothesisTemplates = [],
        mixed $conditionDependencies = [],
        mixed $probeCompatibility = [],
        mixed $knownLimitations = [],
        mixed $requiresBehavioralObservation = false,
    ) {
        $this->id = AtlasNamespaceGuard::assertNotReserved($id, 'id');
        $this->version = GraphInput::nonBlankString($version, 'version');
        $this->description = GraphInput::nonBlankString($description, 'description');
        $this->patternFeatureKey = GraphInput::nonBlankString($patternFeatureKey, 'patternFeatureKey');
        $this->guardKey = GraphInput::nonBlankString($guardKey, 'guardKey');
        $this->exceptionKey = GraphInput::nonBlankString($exceptionKey, 'exceptionKey');

        if ($this->guardKey === $this->exceptionKey) {
            throw new InvalidArgumentException('guardKey and exceptionKey must be distinct.');
        }

        $this->derivedConditionId = AtlasNamespaceGuard::assertNotReserved($derivedConditionId, 'derivedConditionId');
        $this->derivedConditionDescription = GraphInput::nonBlankString(
            $derivedConditionDescription,
            'derivedConditionDescription',
        );

        if (! $derivedConditionCategory instanceof DeficiencyCategory) {
            throw new InvalidArgumentException('derivedConditionCategory must be a DeficiencyCategory.');
        }
        $this->derivedConditionCategory = $derivedConditionCategory;
        $this->accepted = GraphInput::strictBool($accepted, 'accepted');

        if (! $resolutionBasis instanceof ResolutionConditionBasis) {
            throw new InvalidArgumentException('resolutionBasis must be a ResolutionConditionBasis.');
        }
        if ($resolutionBasis->conditionId !== $this->derivedConditionId) {
            throw new InvalidArgumentException('resolutionBasis.conditionId must match derivedConditionId.');
        }
        $this->resolutionBasis = $resolutionBasis;

        $this->applicableScope = GraphInput::nonBlankString($applicableScope, 'applicableScope');
        $this->requiredNodeTypes = self::nodeTypeList($requiredNodeTypes);
        $this->requiredRelationTypes = self::relationList($requiredRelationTypes);

        // Enforce consistency: every relation type required for rule applicability must also appear in resolutionBasis (INV-ATLAS-05).
        $basisRelationNames = array_map(
            static fn (RelationType $r): string => $r->name,
            $this->resolutionBasis->requiredRelationTypes,
        );
        foreach ($this->requiredRelationTypes as $reqRel) {
            if (! in_array($reqRel->name, $basisRelationNames, true)) {
                throw new InvalidArgumentException(
                    "requiredRelationTypes includes '{$reqRel->name}', which is missing from resolutionBasis.requiredRelationTypes.",
                );
            }
        }

        $this->requiredGranularities = self::granularityList($requiredGranularities);
        $this->hypothesisTemplates = self::hypothesisList($hypothesisTemplates);
        $this->conditionDependencies = self::dependencyList(
            $conditionDependencies,
            $this->derivedConditionId,
            $this->guardKey,
            $this->exceptionKey,
            $this->resolutionBasis->requiredAuditKeys,
        );
        $this->probeCompatibility = self::probeList($probeCompatibility, $this->hypothesisTemplates);
        $this->knownLimitations = self::stringList($knownLimitations, 'knownLimitations');
        $this->requiresBehavioralObservation = GraphInput::strictBool(
            $requiresBehavioralObservation,
            'requiresBehavioralObservation',
        );
    }

    /**
     * Return a copy with a different `accepted` flag (used for SA-01 finite matrix enumeration).
     */
    public function withAccepted(mixed $accepted): self
    {
        return new self(
            id: $this->id,
            version: $this->version,
            description: $this->description,
            patternFeatureKey: $this->patternFeatureKey,
            guardKey: $this->guardKey,
            exceptionKey: $this->exceptionKey,
            derivedConditionId: $this->derivedConditionId,
            derivedConditionDescription: $this->derivedConditionDescription,
            derivedConditionCategory: $this->derivedConditionCategory,
            accepted: GraphInput::strictBool($accepted, 'accepted'),
            resolutionBasis: $this->resolutionBasis,
            applicableScope: $this->applicableScope,
            requiredNodeTypes: $this->requiredNodeTypes,
            requiredRelationTypes: $this->requiredRelationTypes,
            requiredGranularities: $this->requiredGranularities,
            hypothesisTemplates: $this->hypothesisTemplates,
            conditionDependencies: $this->conditionDependencies,
            probeCompatibility: $this->probeCompatibility,
            knownLimitations: $this->knownLimitations,
            requiresBehavioralObservation: $this->requiresBehavioralObservation,
        );
    }

    public function compositeKey(): string
    {
        return AtlasRuleIdentity::key($this->id, $this->version);
    }

    public function identity(): AtlasRuleIdentity
    {
        return new AtlasRuleIdentity($this->id, $this->version, $this->contentDigest());
    }

    /**
     * Canonical SHA-256 content digest for detecting conflicting registrations and binding adoption records (INV-ATLAS-02).
     */
    public function contentDigest(): string
    {
        $content = $this->toArray();
        $defectDeniedHypothesisIds = [];
        foreach ($this->hypothesisTemplates as $hypothesis) {
            if ($hypothesis->isDefectDeniedByFixedValue) {
                $defectDeniedHypothesisIds[] = $hypothesis->id;
            }
        }
        if ($defectDeniedHypothesisIds !== []) {
            sort($defectDeniedHypothesisIds, SORT_STRING);
            $content['defect_denied_by_fixed_value_hypothesis_ids'] = $defectDeniedHypothesisIds;
        }
        $encoded = json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return hash('sha256', $encoded);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'description' => $this->description,
            'pattern_feature_key' => $this->patternFeatureKey,
            'guard_key' => $this->guardKey,
            'exception_key' => $this->exceptionKey,
            'derived_condition_id' => $this->derivedConditionId,
            'derived_condition_description' => $this->derivedConditionDescription,
            'derived_condition_category' => $this->derivedConditionCategory->value,
            'accepted' => $this->accepted,
            'required_node_types' => array_map(static fn (StructureType $t): string => $t->name, $this->requiredNodeTypes),
            'required_relation_types' => array_map(static fn (RelationType $r): string => $r->name, $this->requiredRelationTypes),
            'required_granularities' => $this->requiredGranularities,
            'resolution_basis' => $this->resolutionBasis->toArray(),
            'hypothesis_templates' => array_map(static fn (DiagnosticHypothesis $h): array => $h->toArray(), $this->hypothesisTemplates),
            'condition_dependencies' => array_map(static fn (ConditionDependency $d): array => $d->toArray(), $this->conditionDependencies),
            'probe_compatibility' => array_map(static fn (ProbeCompatibilityEntry $p): array => $p->toArray(), $this->probeCompatibility),
            'applicable_scope' => $this->applicableScope,
            'known_limitations' => $this->knownLimitations,
            'requires_behavioral_observation' => $this->requiresBehavioralObservation,
        ];
    }

    /**
     * @return list<StructureType>
     */
    private static function nodeTypeList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('requiredNodeTypes must be a list of StructureType.');
        }
        $byName = [];
        foreach ($value as $i => $item) {
            if (! $item instanceof StructureType) {
                throw new InvalidArgumentException("requiredNodeTypes[{$i}] must be a StructureType.");
            }
            $byName[$item->name] = $item;
        }
        ksort($byName, SORT_STRING);

        return array_values($byName);
    }

    /**
     * @return list<RelationType>
     */
    private static function relationList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('requiredRelationTypes must be a list of RelationType.');
        }
        $byName = [];
        foreach ($value as $i => $item) {
            if (! $item instanceof RelationType) {
                throw new InvalidArgumentException("requiredRelationTypes[{$i}] must be a RelationType.");
            }
            $byName[$item->name] = $item;
        }
        ksort($byName, SORT_STRING);

        return array_values($byName);
    }

    /**
     * @return list<string>
     */
    private static function granularityList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('requiredGranularities must be a list of allowed DiagnosisTarget granularities.');
        }
        $out = [];
        foreach ($value as $i => $item) {
            $g = GraphInput::nonBlankString($item, "requiredGranularities[{$i}]");
            if (! isset(self::ALLOWED_GRANULARITIES[$g])) {
                throw new InvalidArgumentException("Unsupported target granularity: {$g}.");
            }
            $out[] = $g;
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);

        return $out;
    }

    /**
     * @return list<DiagnosticHypothesis>
     */
    private static function hypothesisList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('hypothesisTemplates must be a list of DiagnosticHypothesis.');
        }
        $seen = [];
        $out = [];
        foreach ($value as $i => $item) {
            if (! $item instanceof DiagnosticHypothesis) {
                throw new InvalidArgumentException("hypothesisTemplates[{$i}] must be a DiagnosticHypothesis.");
            }
            AtlasNamespaceGuard::assertNotReserved($item->id, "hypothesisTemplates[{$i}].id");
            if (isset($seen[$item->id])) {
                throw new InvalidArgumentException("Duplicate hypothesisTemplate ID '{$item->id}' in AtlasPatternRule.");
            }
            $seen[$item->id] = true;
            $out[] = $item;
        }
        usort($out, static fn (DiagnosticHypothesis $a, DiagnosticHypothesis $b): int => strcmp($a->id, $b->id));

        return $out;
    }

    /**
     * Validate ConditionDependency list for symbol validity, non-contradiction, and acyclicity (CE-09 / INV-ATLAS-08).
     *
     * @param  list<string>  $requiredAuditKeys
     * @return list<ConditionDependency>
     */
    private static function dependencyList(
        mixed $value,
        string $derivedConditionId,
        string $guardKey,
        string $exceptionKey,
        array $requiredAuditKeys,
    ): array {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('conditionDependencies must be a list of ConditionDependency.');
        }

        $knownSymbols = [
            $derivedConditionId => true,
            $guardKey => true,
            $exceptionKey => true,
        ];
        foreach ($requiredAuditKeys as $k) {
            $knownSymbols[$k] = true;
        }

        $out = [];
        foreach ($value as $i => $item) {
            if (! $item instanceof ConditionDependency) {
                throw new InvalidArgumentException("conditionDependencies[{$i}] must be a ConditionDependency.");
            }
            if (! isset($knownSymbols[$item->conditionId])) {
                throw new InvalidArgumentException(
                    "conditionDependencies[{$i}].conditionId '{$item->conditionId}' is not declared by this rule.",
                );
            }
            if (! isset($knownSymbols[$item->dependsOnConditionId])) {
                throw new InvalidArgumentException(
                    "conditionDependencies[{$i}].dependsOnConditionId '{$item->dependsOnConditionId}' is not declared by this rule.",
                );
            }
            $out[] = $item;
        }

        return ConditionDependency::validateAndNormalizeSet($out);
    }

    /**
     * Validate ProbeCompatibilityEntry list for uniqueness and hypothesis referential integrity (CE-09 / INV-ATLAS-08).
     *
     * @param  list<DiagnosticHypothesis>  $hypothesisTemplates
     * @return list<ProbeCompatibilityEntry>
     */
    private static function probeList(mixed $value, array $hypothesisTemplates): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('probeCompatibility must be a list of ProbeCompatibilityEntry.');
        }

        $knownHypothesisIds = [];
        foreach ($hypothesisTemplates as $h) {
            $knownHypothesisIds[$h->id] = true;
        }

        $seenKeys = [];
        $out = [];
        foreach ($value as $i => $item) {
            if (! $item instanceof ProbeCompatibilityEntry) {
                throw new InvalidArgumentException("probeCompatibility[{$i}] must be a ProbeCompatibilityEntry.");
            }
            if (isset($seenKeys[$item->probeKey])) {
                throw new InvalidArgumentException(
                    "Duplicate probeKey '{$item->probeKey}' in AtlasPatternRule probeCompatibility.",
                );
            }
            $seenKeys[$item->probeKey] = true;

            foreach (array_keys($item->allowedOutcomesByHypothesisId) as $hypId) {
                if (! isset($knownHypothesisIds[$hypId])) {
                    throw new InvalidArgumentException(
                        "probeCompatibility[{$item->probeKey}] references undeclared hypothesisId '{$hypId}'.",
                    );
                }
            }
            $out[] = $item;
        }
        usort($out, static fn (ProbeCompatibilityEntry $a, ProbeCompatibilityEntry $b): int => strcmp($a->probeKey, $b->probeKey));

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("{$field} must be a list of non-blank strings.");
        }
        $out = [];
        foreach ($value as $i => $item) {
            $out[] = GraphInput::nonBlankString($item, "{$field}[{$i}]");
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);

        return $out;
    }
}
