<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\StructureRef;
use InvalidArgumentException;

/**
 * Immutable structural traversal contract specifying mode, start/target, direction,
 * allowed relation types, and explicit exploration limits (G1-P03).
 */
final readonly class TraversalQuery
{
    public TraversalMode $mode;

    public StructureRef $start;

    public ?StructureRef $target;

    public TraversalDirection $direction;

    /** @var non-empty-list<RelationType> */
    public array $allowedRelationTypes;

    public TraversalLimits $limits;

    /**
     * @param  mixed  $allowedRelationTypes  non-empty list of RelationType
     */
    public function __construct(
        mixed $mode,
        mixed $start,
        mixed $direction,
        mixed $allowedRelationTypes,
        mixed $target = null,
        mixed $limits = new TraversalLimits,
    ) {
        if (! $mode instanceof TraversalMode) {
            throw new InvalidArgumentException('mode must be an instance of TraversalMode.');
        }

        if (! $start instanceof StructureRef) {
            throw new InvalidArgumentException('start must be an instance of StructureRef.');
        }

        if (! $direction instanceof TraversalDirection) {
            throw new InvalidArgumentException('direction must be an instance of TraversalDirection.');
        }

        if ($target !== null && ! $target instanceof StructureRef) {
            throw new InvalidArgumentException('target must be an instance of StructureRef or null.');
        }

        if (! $limits instanceof TraversalLimits) {
            throw new InvalidArgumentException('limits must be an instance of TraversalLimits.');
        }

        if (! is_array($allowedRelationTypes) || ! array_is_list($allowedRelationTypes) || $allowedRelationTypes === []) {
            throw new InvalidArgumentException('allowedRelationTypes must be a non-empty list of RelationType.');
        }

        /** @var array<string, RelationType> $deduped */
        $deduped = [];
        foreach ($allowedRelationTypes as $idx => $relType) {
            if (! $relType instanceof RelationType) {
                throw new InvalidArgumentException("allowedRelationTypes.{$idx} must be an instance of RelationType.");
            }
            $deduped[$relType->name] = $relType;
        }
        ksort($deduped, SORT_STRING);
        /** @var non-empty-list<RelationType> $normalizedRelations */
        $normalizedRelations = array_values($deduped);

        if ($mode === TraversalMode::ShortestPath && $target === null) {
            throw new InvalidArgumentException('ShortestPath mode requires a non-null target StructureRef.');
        }

        if ($mode !== TraversalMode::ShortestPath && $target !== null) {
            throw new InvalidArgumentException("Mode '{$mode->value}' does not accept a target StructureRef.");
        }

        if ($mode === TraversalMode::ForwardReachability && $direction !== TraversalDirection::Forward) {
            throw new InvalidArgumentException('ForwardReachability mode requires TraversalDirection::Forward.');
        }

        if ($mode === TraversalMode::BackwardReachability && $direction !== TraversalDirection::Backward) {
            throw new InvalidArgumentException('BackwardReachability mode requires TraversalDirection::Backward.');
        }

        $this->mode = $mode;
        $this->start = $start;
        $this->target = $target;
        $this->direction = $direction;
        $this->allowedRelationTypes = $normalizedRelations;
        $this->limits = $limits;
    }

    /**
     * @param  non-empty-list<RelationType>  $allowedRelationTypes
     */
    public static function directNeighbors(
        StructureRef $start,
        TraversalDirection $direction,
        array $allowedRelationTypes,
        TraversalLimits $limits = new TraversalLimits(maxDepth: 1),
    ): self {
        return new self(
            mode: TraversalMode::DirectNeighbors,
            start: $start,
            direction: $direction,
            allowedRelationTypes: $allowedRelationTypes,
            target: null,
            limits: $limits,
        );
    }

    /**
     * @param  non-empty-list<RelationType>  $allowedRelationTypes
     */
    public static function forwardReachability(
        StructureRef $start,
        array $allowedRelationTypes,
        TraversalLimits $limits = new TraversalLimits,
    ): self {
        return new self(
            mode: TraversalMode::ForwardReachability,
            start: $start,
            direction: TraversalDirection::Forward,
            allowedRelationTypes: $allowedRelationTypes,
            target: null,
            limits: $limits,
        );
    }

    /**
     * @param  non-empty-list<RelationType>  $allowedRelationTypes
     */
    public static function backwardReachability(
        StructureRef $start,
        array $allowedRelationTypes,
        TraversalLimits $limits = new TraversalLimits,
    ): self {
        return new self(
            mode: TraversalMode::BackwardReachability,
            start: $start,
            direction: TraversalDirection::Backward,
            allowedRelationTypes: $allowedRelationTypes,
            target: null,
            limits: $limits,
        );
    }

    /**
     * @param  non-empty-list<RelationType>  $allowedRelationTypes
     */
    public static function shortestPath(
        StructureRef $start,
        StructureRef $target,
        TraversalDirection $direction,
        array $allowedRelationTypes,
        TraversalLimits $limits = new TraversalLimits,
    ): self {
        return new self(
            mode: TraversalMode::ShortestPath,
            start: $start,
            direction: $direction,
            allowedRelationTypes: $allowedRelationTypes,
            target: $target,
            limits: $limits,
        );
    }

    /**
     * @param  non-empty-list<RelationType>  $allowedRelationTypes
     */
    public static function depthBoundedSubgraph(
        StructureRef $start,
        TraversalDirection $direction,
        array $allowedRelationTypes,
        TraversalLimits $limits = new TraversalLimits,
    ): self {
        return new self(
            mode: TraversalMode::DepthBoundedSubgraph,
            start: $start,
            direction: $direction,
            allowedRelationTypes: $allowedRelationTypes,
            target: null,
            limits: $limits,
        );
    }

    public function includesBackwardCalls(): bool
    {
        if ($this->direction === TraversalDirection::Forward) {
            return false;
        }

        foreach ($this->allowedRelationTypes as $rel) {
            if ($rel === RelationType::Calls) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode->value,
            'start_node_id' => $this->start->nodeId,
            'target_node_id' => $this->target?->nodeId,
            'direction' => $this->direction->value,
            'allowed_relation_types' => array_map(
                static fn (RelationType $r): string => $r->name,
                $this->allowedRelationTypes,
            ),
            'limits' => $this->limits->toArray(),
        ];
    }
}
