<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * Atlas-layer metadata describing dependency between two diagnostic conditions (G3-P02-F1 / CE-09 / INV-ATLAS-08).
 *
 * Explicitly maintained outside SDA; SDA (G3-P01-F3) does NOT infer condition dependencies.
 * Rejects contradictory relations on the same pair and ordering-breaking cycles in `prerequisite` / `refines`.
 */
final readonly class ConditionDependency
{
    public const RELATION_PREREQUISITE = 'prerequisite';

    public const RELATION_MUTUALLY_EXCLUSIVE = 'mutually_exclusive';

    public const RELATION_REFINES = 'refines';

    private const ALLOWED_RELATIONS = [
        self::RELATION_PREREQUISITE => true,
        self::RELATION_MUTUALLY_EXCLUSIVE => true,
        self::RELATION_REFINES => true,
    ];

    public string $conditionId;

    public string $dependsOnConditionId;

    public string $relation;

    public string $note;

    public function __construct(
        mixed $conditionId,
        mixed $dependsOnConditionId,
        mixed $relation,
        mixed $note = '',
    ) {
        $this->conditionId = GraphInput::nonBlankString($conditionId, 'conditionId');
        $this->dependsOnConditionId = GraphInput::nonBlankString($dependsOnConditionId, 'dependsOnConditionId');
        if ($this->conditionId === $this->dependsOnConditionId) {
            throw new InvalidArgumentException('conditionId and dependsOnConditionId must differ.');
        }

        $rel = GraphInput::nonBlankString($relation, 'relation');
        if (! isset(self::ALLOWED_RELATIONS[$rel])) {
            throw new InvalidArgumentException("Unsupported condition dependency relation: {$rel}.");
        }
        $this->relation = $rel;

        if (! is_string($note)) {
            throw new InvalidArgumentException('note must be a string.');
        }
        $this->note = $note;
    }

    /**
     * Deduplicate, sort canonically, and reject contradictory pairs or ordering-breaking cycles (CE-09).
     *
     * Note on cycles: `mutually_exclusive` is symmetric and non-ordering (A mutually_exclusive B and
     * B mutually_exclusive A are semantically compatible), whereas `prerequisite` / `refines` define
     * a strict evaluation partial order and MUST be acyclic.
     *
     * @param  list<self>  $dependencies
     * @return list<self>
     */
    public static function validateAndNormalizeSet(array $dependencies): array
    {
        /** @var array<string, self> $dedup */
        $dedup = [];
        /** @var array<string, array<string, true>> $relationsByUnorderedPair */
        $relationsByUnorderedPair = [];
        $endpointsByPair = [];
        /** @var array<string, list<string>> $directedOrderAdj */
        $directedOrderAdj = [];

        foreach ($dependencies as $dep) {
            $exactKey = json_encode($dep->toArray(), JSON_THROW_ON_ERROR);
            if (! isset($dedup[$exactKey])) {
                $dedup[$exactKey] = $dep;
            }

            $pair = [$dep->conditionId, $dep->dependsOnConditionId];
            sort($pair, SORT_STRING);
            $pairKey = json_encode($pair, JSON_THROW_ON_ERROR);
            $endpointsByPair[$pairKey] = $pair;
            $relationsByUnorderedPair[$pairKey][$dep->relation] = true;

            if ($dep->relation === self::RELATION_PREREQUISITE || $dep->relation === self::RELATION_REFINES) {
                $directedOrderAdj[$dep->conditionId][] = $dep->dependsOnConditionId;
            }
        }

        // Reject contradictory relations on the same pair (mutually_exclusive cannot coexist with prerequisite/refines).
        foreach ($relationsByUnorderedPair as $pairKey => $rels) {
            if (
                isset($rels[self::RELATION_MUTUALLY_EXCLUSIVE])
                && (isset($rels[self::RELATION_PREREQUISITE]) || isset($rels[self::RELATION_REFINES]))
            ) {
                $parts = $endpointsByPair[$pairKey];

                throw new InvalidArgumentException(
                    "Contradictory ConditionDependency relations between '{$parts[0]}' and '{$parts[1]}': mutually_exclusive cannot coexist with prerequisite/refines.",
                );
            }
        }

        // Reject directed cycles in ordering relations (`prerequisite` / `refines`) via DFS 3-color detection.
        /** @var array<string, int> $color 0=unvisited, 1=visiting, 2=done */
        $color = [];
        foreach (array_keys($directedOrderAdj) as $node) {
            if (($color[$node] ?? 0) === 0) {
                self::dfsCheckCycle((string) $node, $directedOrderAdj, $color);
            }
        }

        $out = array_values($dedup);
        usort(
            $out,
            static fn (self $a, self $b): int => strcmp($a->conditionId, $b->conditionId)
                ?: strcmp($a->dependsOnConditionId, $b->dependsOnConditionId)
                ?: strcmp($a->relation, $b->relation)
                ?: strcmp($a->note, $b->note),
        );

        return $out;
    }

    /**
     * @param  array<string, list<string>>  $adj
     * @param  array<string, int>  $color
     */
    private static function dfsCheckCycle(string $node, array $adj, array &$color): void
    {
        $color[$node] = 1;
        foreach ($adj[$node] ?? [] as $next) {
            $state = $color[$next] ?? 0;
            if ($state === 1) {
                throw new InvalidArgumentException(
                    "Cyclic ordering ConditionDependency detected involving '{$node}' -> '{$next}'.",
                );
            }
            if ($state === 0) {
                self::dfsCheckCycle($next, $adj, $color);
            }
        }
        $color[$node] = 2;
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'condition_id' => $this->conditionId,
            'depends_on_condition_id' => $this->dependsOnConditionId,
            'relation' => $this->relation,
            'note' => $this->note,
        ];
    }
}
