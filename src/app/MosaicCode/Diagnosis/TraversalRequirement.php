<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalResult;
use InvalidArgumentException;

/**
 * Explicit Wayfarer traversal contract required or expected by a diagnosis (G3-P01-F1 / Section 4).
 *
 * Allows applicability checking on both positive (Found/Reachable) and negative
 * (NotFoundInObservedGraph) traversal results by matching query contract fields rather
 * than merely checking whether the target appears in the returned subgraph.
 */
final readonly class TraversalRequirement
{
    public string $id;

    public string $purpose;

    public ?StructureRef $expectedStart;

    public ?StructureRef $expectedTarget;

    public TraversalDirection $direction;

    /** @var non-empty-list<RelationType> */
    public array $requiredRelationTypes;

    public bool $requireCompleteResultSet;

    /**
     * @param  non-empty-list<RelationType>  $requiredRelationTypes
     */
    public function __construct(
        mixed $id,
        mixed $purpose,
        mixed $expectedStart,
        mixed $expectedTarget,
        mixed $direction,
        mixed $requiredRelationTypes,
        mixed $requireCompleteResultSet = false,
    ) {
        $this->id = GraphInput::nonBlankString($id, 'id');
        $this->purpose = GraphInput::nonBlankString($purpose, 'purpose');

        if ($expectedStart !== null && ! $expectedStart instanceof StructureRef) {
            throw new InvalidArgumentException('expectedStart must be an instance of StructureRef or null.');
        }
        if ($expectedTarget !== null && ! $expectedTarget instanceof StructureRef) {
            throw new InvalidArgumentException('expectedTarget must be an instance of StructureRef or null.');
        }
        if ($expectedStart === null && $expectedTarget === null) {
            throw new InvalidArgumentException('TraversalRequirement requires at least one of expectedStart or expectedTarget.');
        }
        if (! $direction instanceof TraversalDirection) {
            throw new InvalidArgumentException('direction must be an instance of TraversalDirection.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse, booleanOr.alwaysFalse, identical.alwaysFalse (runtime guard for coercive callers)
        if (! is_array($requiredRelationTypes) || ! array_is_list($requiredRelationTypes) || $requiredRelationTypes === []) {
            throw new InvalidArgumentException('requiredRelationTypes must be a non-empty list of RelationType.');
        }
        /** @var array<string, RelationType> $relMap */
        $relMap = [];
        foreach ($requiredRelationTypes as $idx => $rel) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for coercive callers)
            if (! $rel instanceof RelationType) {
                throw new InvalidArgumentException("requiredRelationTypes.{$idx} must be an instance of RelationType.");
            }
            $relMap[$rel->name] = $rel;
        }
        ksort($relMap, SORT_STRING);
        /** @var non-empty-list<RelationType> $sortedRels */
        $sortedRels = array_values($relMap);

        $this->expectedStart = $expectedStart;
        $this->expectedTarget = $expectedTarget;
        $this->direction = $direction;
        $this->requiredRelationTypes = $sortedRels;
        $this->requireCompleteResultSet = GraphInput::strictBool($requireCompleteResultSet, 'requireCompleteResultSet');
    }

    public function matches(TraversalResult $result): bool
    {
        $query = $result->query;

        if ($query->direction !== $this->direction) {
            return false;
        }

        if ($this->expectedStart !== null && ! self::sameRef($query->start, $this->expectedStart)) {
            return false;
        }

        if ($this->expectedTarget !== null) {
            if ($query->target === null || ! self::sameRef($query->target, $this->expectedTarget)) {
                return false;
            }
        }

        $queryRelNames = array_map(static fn (RelationType $r): string => $r->name, $query->allowedRelationTypes);
        foreach ($this->requiredRelationTypes as $reqRel) {
            if (! in_array($reqRel->name, $queryRelNames, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'purpose' => $this->purpose,
            'expected_start' => $this->expectedStart?->nodeId,
            'expected_target' => $this->expectedTarget?->nodeId,
            'direction' => $this->direction->value,
            'required_relation_types' => array_map(static fn (RelationType $r): string => $r->name, $this->requiredRelationTypes),
            'require_complete_result_set' => $this->requireCompleteResultSet,
        ];
    }

    private static function sameRef(StructureRef $a, StructureRef $b): bool
    {
        return $a->nodeId === $b->nodeId && $a->snapshot->equals($b->snapshot);
    }
}
