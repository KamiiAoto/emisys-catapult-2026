<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\StructureRef;
use InvalidArgumentException;

/**
 * Witness path from start to end preserving every traversed node and exact edge step.
 *
 * Shortest-path evaluation criterion is explicitly recorded (`minimum_edge_count`).
 * Validates strict list structure, snapshot alignment, step continuity, and non-coercive criterion.
 */
final readonly class TraversalPath
{
    public const CRITERION_MINIMUM_EDGE_COUNT = 'minimum_edge_count';

    public StructureRef $start;

    public StructureRef $end;

    /** @var non-empty-list<StructureRef> */
    public array $nodes;

    /** @var list<TraversalStep> */
    public array $steps;

    public int $hopCount;

    public string $evaluationCriterion;

    /**
     * @param  non-empty-list<StructureRef>  $nodes
     * @param  list<TraversalStep>  $steps
     */
    public function __construct(
        mixed $nodes,
        mixed $steps,
        mixed $evaluationCriterion = self::CRITERION_MINIMUM_EDGE_COUNT,
    ) {
        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse, booleanOr.alwaysFalse, identical.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($nodes) || ! array_is_list($nodes) || $nodes === []) {
            throw new InvalidArgumentException('nodes must be a non-empty list of StructureRef.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($steps) || ! array_is_list($steps)) {
            throw new InvalidArgumentException('steps must be a list of TraversalStep.');
        }

        if (count($nodes) !== count($steps) + 1) {
            throw new InvalidArgumentException('TraversalPath must satisfy count(nodes) === count(steps) + 1.');
        }

        $criterion = GraphInput::nonBlankString($evaluationCriterion, 'evaluationCriterion');
        if ($criterion !== self::CRITERION_MINIMUM_EDGE_COUNT) {
            throw new InvalidArgumentException("Unsupported evaluationCriterion '{$criterion}'; expected '".self::CRITERION_MINIMUM_EDGE_COUNT."'.");
        }

        /** @var list<StructureRef> $validatedNodes */
        $validatedNodes = [];
        foreach ($nodes as $idx => $node) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element guard for untyped/coercive callers despite PHPDoc)
            if (! $node instanceof StructureRef) {
                throw new InvalidArgumentException("nodes.{$idx} must be an instance of StructureRef.");
            }
            $validatedNodes[] = $node;
        }

        $snap = $validatedNodes[0]->snapshot;
        foreach ($validatedNodes as $idx => $node) {
            if (! $snap->equals($node->snapshot)) {
                throw new InvalidArgumentException("nodes.{$idx} snapshot does not match path start snapshot.");
            }
        }

        /** @var list<TraversalStep> $validatedSteps */
        $validatedSteps = [];
        foreach ($steps as $idx => $step) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element guard for untyped/coercive callers despite PHPDoc)
            if (! $step instanceof TraversalStep) {
                throw new InvalidArgumentException("steps.{$idx} must be an instance of TraversalStep.");
            }
            $fromMatches = $step->from->nodeId === $validatedNodes[$idx]->nodeId
                && $step->from->snapshot->equals($validatedNodes[$idx]->snapshot);
            $toMatches = $step->to->nodeId === $validatedNodes[$idx + 1]->nodeId
                && $step->to->snapshot->equals($validatedNodes[$idx + 1]->snapshot);
            if (! $fromMatches || ! $toMatches) {
                throw new InvalidArgumentException("steps.{$idx} endpoints do not match adjacent path nodes.");
            }
            $validatedSteps[] = $step;
        }

        /** @var non-empty-list<StructureRef> $validatedNodes */
        $this->nodes = $validatedNodes;
        $this->steps = $validatedSteps;
        $this->start = $validatedNodes[0];
        $this->end = $validatedNodes[count($validatedNodes) - 1];
        $this->hopCount = count($validatedSteps);
        $this->evaluationCriterion = $criterion;
    }

    /**
     * @return list<string>
     */
    public function nodeIds(): array
    {
        return array_map(static fn (StructureRef $ref): string => $ref->nodeId, $this->nodes);
    }

    /**
     * @return list<string>
     */
    public function edgeIds(): array
    {
        return array_map(static fn (TraversalStep $step): string => $step->edgeId, $this->steps);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'start_node_id' => $this->start->nodeId,
            'end_node_id' => $this->end->nodeId,
            'hop_count' => $this->hopCount,
            'evaluation_criterion' => $this->evaluationCriterion,
            'node_ids' => $this->nodeIds(),
            'steps' => array_map(static fn (TraversalStep $s): array => $s->toArray(), $this->steps),
        ];
    }
}
