<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\TraversalRequirement;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\StructureRef;
use InvalidArgumentException;

/**
 * Per-condition resolution requirement declaration for OBS-G3-R4-01 (G3-P02-F1 / CE-07 / INV-ATLAS-05).
 *
 * Determines coverage, exploration, evidence, and audit obligations purely from actual required
 * structures, relation types, traversals, independent evidence, mandatory audits, and
 * absence claims — NEVER solely from U_I / U_S / U_C category labels.
 *
 * Supports monotonic `mergeStrict()` so caller-supplied bases or competing rules can ONLY strengthen
 * obligations and NEVER weaken or erase rule-derived or explicit-relation obligations.
 */
final readonly class ResolutionConditionBasis
{
    public string $conditionId;

    /** @var list<string> */
    public array $requiredStructureKinds;

    /** @var list<RelationType> */
    public array $requiredRelationTypes;

    public string $requiredTargetScope;

    /** @var list<TraversalRequirement> */
    public array $requiredTraversalSpecs;

    /** @var list<string> */
    public array $requiredEvidenceKinds;

    /** @var list<string> */
    public array $requiredAuditKeys;

    public bool $dependsOnAbsenceOfUnobservedCode;

    public string $resolutionClaimScope;

    /** @var non-empty-list<string> */
    public array $targetScopes;

    /** @var non-empty-list<string> */
    public array $claimScopes;

    /**
     * @param  mixed  $requiredStructureKinds  list<string>
     * @param  mixed  $requiredRelationTypes  list<RelationType>
     * @param  mixed  $requiredTraversalSpecs  list<TraversalRequirement>
     * @param  mixed  $requiredEvidenceKinds  list<string>
     * @param  mixed  $requiredAuditKeys  list<string>
     */
    public function __construct(
        mixed $conditionId,
        mixed $requiredTargetScope,
        mixed $resolutionClaimScope,
        mixed $requiredStructureKinds = [],
        mixed $requiredRelationTypes = [],
        mixed $requiredTraversalSpecs = [],
        mixed $requiredEvidenceKinds = [],
        mixed $requiredAuditKeys = [],
        mixed $dependsOnAbsenceOfUnobservedCode = true,
        mixed $targetScopes = null,
        mixed $claimScopes = null,
    ) {
        $this->conditionId = GraphInput::nonBlankString($conditionId, 'conditionId');
        $targetScope = GraphInput::nonBlankString($requiredTargetScope, 'requiredTargetScope');
        $claimScope = GraphInput::nonBlankString($resolutionClaimScope, 'resolutionClaimScope');
        $targets = self::stringList($targetScopes ?? [$targetScope], 'targetScopes');
        $claims = self::stringList($claimScopes ?? [$claimScope], 'claimScopes');
        if ($targets === [] || $claims === []) {
            throw new InvalidArgumentException('Resolution scope sets must not be empty.');
        }
        $this->targetScopes = $targets;
        $this->claimScopes = $claims;
        $this->requiredTargetScope = implode(' | ', $targets);
        $this->resolutionClaimScope = implode(' | ', $claims);
        $this->requiredStructureKinds = self::stringList($requiredStructureKinds, 'requiredStructureKinds');
        $this->requiredRelationTypes = self::relationList($requiredRelationTypes);
        $this->requiredTraversalSpecs = self::traversalList($requiredTraversalSpecs);
        $this->requiredEvidenceKinds = self::stringList($requiredEvidenceKinds, 'requiredEvidenceKinds');
        $this->requiredAuditKeys = self::stringList($requiredAuditKeys, 'requiredAuditKeys');
        $this->dependsOnAbsenceOfUnobservedCode = GraphInput::strictBool(
            $dependsOnAbsenceOfUnobservedCode,
            'dependsOnAbsenceOfUnobservedCode',
        );
    }

    /**
     * Monotonic conservative join of two ResolutionConditionBasis objects for the same conditionId (CE-07 / INV-ATLAS-05).
     *
     * Guarantees order-independence (`mergeStrict($a, $b)->toArray() === mergeStrict($b, $a)->toArray()`)
     * and ensures that NO requirement from either basis can ever be weakened or lost.
     */
    public static function mergeStrict(self $a, self $b): self
    {
        if ($a->conditionId !== $b->conditionId) {
            throw new InvalidArgumentException(
                "Cannot merge ResolutionConditionBasis with mismatched conditionIds: '{$a->conditionId}' vs '{$b->conditionId}'.",
            );
        }

        return new self(
            conditionId: $a->conditionId,
            requiredTargetScope: $a->requiredTargetScope,
            resolutionClaimScope: $a->resolutionClaimScope,
            targetScopes: [...$a->targetScopes, ...$b->targetScopes],
            claimScopes: [...$a->claimScopes, ...$b->claimScopes],
            requiredStructureKinds: [...$a->requiredStructureKinds, ...$b->requiredStructureKinds],
            requiredRelationTypes: [...$a->requiredRelationTypes, ...$b->requiredRelationTypes],
            requiredTraversalSpecs: [...$a->requiredTraversalSpecs, ...$b->requiredTraversalSpecs],
            requiredEvidenceKinds: [...$a->requiredEvidenceKinds, ...$b->requiredEvidenceKinds],
            requiredAuditKeys: [...$a->requiredAuditKeys, ...$b->requiredAuditKeys],
            dependsOnAbsenceOfUnobservedCode: $a->dependsOnAbsenceOfUnobservedCode || $b->dependsOnAbsenceOfUnobservedCode,
        );
    }

    /**
     * Whether resolving this condition requires full declared-scope coverage (C1 / OBS-G3-R4-01).
     */
    public function requiresFullDeclaredScopeCoverage(): bool
    {
        return $this->requiredStructureKinds !== []
            || $this->requiredRelationTypes !== []
            || $this->requiredTraversalSpecs !== []
            || $this->dependsOnAbsenceOfUnobservedCode;
    }

    /**
     * @return list<string>
     */
    public function coverageRequirementReasons(): array
    {
        $reasons = [];
        if ($this->requiredStructureKinds !== []) {
            $reasons[] = 'requires_structure_kinds:'.implode(',', $this->requiredStructureKinds);
        }
        if ($this->requiredRelationTypes !== []) {
            $names = array_map(static fn (RelationType $r): string => $r->name, $this->requiredRelationTypes);
            $reasons[] = 'requires_relation_types:'.implode(',', $names);
        }
        if ($this->requiredTraversalSpecs !== []) {
            $ids = array_map(static fn (TraversalRequirement $t): string => $t->id, $this->requiredTraversalSpecs);
            $reasons[] = 'requires_traversal_specs:'.implode(',', $ids);
        }
        if ($this->dependsOnAbsenceOfUnobservedCode) {
            $reasons[] = 'depends_on_absence_of_unobserved_code';
        }

        return $reasons;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'condition_id' => $this->conditionId,
            'required_structure_kinds' => $this->requiredStructureKinds,
            'required_relation_types' => array_map(
                static fn (RelationType $r): string => $r->name,
                $this->requiredRelationTypes,
            ),
            'required_target_scope' => $this->requiredTargetScope,
            'required_target_scopes' => $this->targetScopes,
            'required_traversal_specs' => array_map(
                self::traversalContract(...),
                $this->requiredTraversalSpecs,
            ),
            'required_evidence_kinds' => $this->requiredEvidenceKinds,
            'required_audit_keys' => $this->requiredAuditKeys,
            'depends_on_absence_of_unobserved_code' => $this->dependsOnAbsenceOfUnobservedCode,
            'resolution_claim_scope' => $this->resolutionClaimScope,
            'resolution_claim_scopes' => $this->claimScopes,
            'requires_full_declared_scope_coverage' => $this->requiresFullDeclaredScopeCoverage(),
        ];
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
     * @return list<TraversalRequirement>
     */
    private static function traversalList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('requiredTraversalSpecs must be a list of TraversalRequirement.');
        }
        $byId = [];
        foreach ($value as $i => $item) {
            if (! $item instanceof TraversalRequirement) {
                throw new InvalidArgumentException("requiredTraversalSpecs[{$i}] must be a TraversalRequirement.");
            }
            $byId[self::traversalKey($item)] = $item;
        }
        ksort($byId, SORT_STRING);

        return array_values($byId);
    }

    public static function traversalKey(TraversalRequirement $requirement): string
    {
        return json_encode(self::traversalContract($requirement), JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function traversalContract(TraversalRequirement $requirement): array
    {
        $reference = static fn (?StructureRef $ref): ?array => $ref === null
            ? null
            : ['node_id' => $ref->nodeId, 'snapshot' => get_object_vars($ref->snapshot)];

        return array_replace($requirement->toArray(), [
            'expected_start' => $reference($requirement->expectedStart),
            'expected_target' => $reference($requirement->expectedTarget),
        ]);
    }
}
