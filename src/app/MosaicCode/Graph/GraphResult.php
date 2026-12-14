<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

final readonly class GraphResult
{
    /** @var list<StructureNode> */
    public array $nodes;

    /** @var list<TypedEdge> */
    public array $edges;

    /**
     * Holds the input lists in order. GraphValidator checks their references.
     *
     * @param  list<StructureNode>  $nodes
     * @param  list<TypedEdge>  $edges
     */
    public function __construct(
        public SnapshotId $snapshot,
        array $nodes,
        array $edges,
        public AnalysisCoverage $coverage = AnalysisCoverage::Unestablished,
    ) {
        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime list guard for untyped/coercive callers despite PHPDoc)
        if (! array_is_list($nodes) || ! array_is_list($edges)) {
            throw new InvalidArgumentException('Graph nodes and edges must be lists.');
        }

        $nodeList = [];
        foreach ($nodes as $node) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element type guard for untyped/coercive callers despite PHPDoc)
            if (! $node instanceof StructureNode) {
                throw new InvalidArgumentException('Each node must be a StructureNode.');
            }

            $nodeList[] = $node;
        }

        $edgeList = [];
        foreach ($edges as $edge) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element type guard for untyped/coercive callers despite PHPDoc)
            if (! $edge instanceof TypedEdge) {
                throw new InvalidArgumentException('Each edge must be a TypedEdge.');
            }

            $edgeList[] = $edge;
        }

        $this->nodes = $nodeList;
        $this->edges = $edgeList;
    }
}
