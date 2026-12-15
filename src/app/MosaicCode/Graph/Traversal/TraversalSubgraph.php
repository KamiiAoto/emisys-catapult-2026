<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\TypedEdge;
use InvalidArgumentException;

/**
 * Deterministic explored subgraph projection preserving cycles, self-edges, and parallel edges
 * without mutating or DAG-ifying the source GraphResult (G1-P03-F1).
 *
 * Explicitly separates:
 * - `$edges`: allowed-relation edges between returned `$nodes` (induced subgraph on visited nodes,
 *   subject to `maxProcessedEdges`).
 * - `$traversedEdgeIds`: exact subset of `$edges` actually traversed during BFS/search.
 * - `$inducedEdgeSetComplete`: whether all allowed-relation edges between `$nodes` were captured
 *   without hitting `maxProcessedEdges`.
 */
final readonly class TraversalSubgraph
{
    public const SEMANTICS_INDUCED_COMPLETE = 'induced_on_visited_nodes_for_allowed_relations';

    public const SEMANTICS_INDUCED_PARTIAL_BY_EDGE_LIMIT = 'partial_induced_due_to_processed_edge_limit';

    public SnapshotId $snapshot;

    /** @var list<StructureNode> */
    public array $nodes;

    /** @var list<TypedEdge> */
    public array $edges;

    /** @var array<string, int> */
    public array $nodeDepths;

    /** @var list<string> */
    public array $traversedEdgeIds;

    public bool $inducedEdgeSetComplete;

    public string $edgeSetSemantics;

    /**
     * @param  list<StructureNode>  $nodes
     * @param  list<TypedEdge>  $edges
     * @param  array<string, int>  $nodeDepths
     * @param  list<string>  $traversedEdgeIds
     */
    public function __construct(
        mixed $snapshot,
        mixed $nodes,
        mixed $edges,
        mixed $nodeDepths,
        mixed $traversedEdgeIds = [],
        mixed $inducedEdgeSetComplete = true,
    ) {
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($nodes) || ! array_is_list($nodes)) {
            throw new InvalidArgumentException('nodes must be a list of StructureNode.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($edges) || ! array_is_list($edges)) {
            throw new InvalidArgumentException('edges must be a list of TypedEdge.');
        }

        // @phpstan-ignore function.alreadyNarrowedType (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($nodeDepths)) {
            throw new InvalidArgumentException('nodeDepths must be a map of nodeId => non-negative int.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($traversedEdgeIds) || ! array_is_list($traversedEdgeIds)) {
            throw new InvalidArgumentException('traversedEdgeIds must be a list of edge ID strings.');
        }

        $complete = GraphInput::strictBool($inducedEdgeSetComplete, 'inducedEdgeSetComplete');

        /** @var array<string, true> $nodeIdSet */
        $nodeIdSet = [];
        /** @var list<StructureNode> $validatedNodes */
        $validatedNodes = [];
        foreach ($nodes as $idx => $node) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $node instanceof StructureNode) {
                throw new InvalidArgumentException("nodes.{$idx} must be an instance of StructureNode.");
            }
            if (! $snapshot->equals($node->reference->snapshot)) {
                throw new InvalidArgumentException("nodes.{$idx} snapshot does not match subgraph snapshot.");
            }
            if ($node->source !== null && ! $snapshot->equals($node->source->snapshot)) {
                throw new InvalidArgumentException("nodes.{$idx}.source snapshot does not match subgraph snapshot.");
            }
            $nid = $node->reference->nodeId;
            if (isset($nodeIdSet[$nid])) {
                throw new InvalidArgumentException("Duplicate node ID '{$nid}' in TraversalSubgraph.");
            }
            $nodeIdSet[$nid] = true;
            $validatedNodes[] = $node;
        }

        /** @var array<string, true> $edgeIdSet */
        $edgeIdSet = [];
        /** @var list<TypedEdge> $validatedEdges */
        $validatedEdges = [];
        foreach ($edges as $idx => $edge) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! $edge instanceof TypedEdge) {
                throw new InvalidArgumentException("edges.{$idx} must be an instance of TypedEdge.");
            }
            if (! $snapshot->equals($edge->source->snapshot) || ! $snapshot->equals($edge->target->snapshot)) {
                throw new InvalidArgumentException("edges.{$idx} endpoint snapshot does not match subgraph snapshot.");
            }
            if ($edge->site !== null && ! $snapshot->equals($edge->site->snapshot)) {
                throw new InvalidArgumentException("edges.{$idx}.site snapshot does not match subgraph snapshot.");
            }
            if (! isset($nodeIdSet[$edge->source->nodeId]) || ! isset($nodeIdSet[$edge->target->nodeId])) {
                throw new InvalidArgumentException("edges.{$idx} ('{$edge->id}') references an endpoint missing from subgraph nodes.");
            }
            if (isset($edgeIdSet[$edge->id])) {
                throw new InvalidArgumentException("Duplicate edge ID '{$edge->id}' in TraversalSubgraph.");
            }
            $edgeIdSet[$edge->id] = true;
            $validatedEdges[] = $edge;
        }

        /** @var array<string, int> $validatedDepths */
        $validatedDepths = [];
        foreach ($nodeDepths as $nid => $depth) {
            // @phpstan-ignore function.alreadyNarrowedType (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! is_string($nid) || ! isset($nodeIdSet[$nid])) {
                throw new InvalidArgumentException('nodeDepths keys must match subgraph node IDs.');
            }
            $validatedDepths[$nid] = GraphInput::nonNegativeInt($depth, "nodeDepths.{$nid}");
        }
        if (count($validatedDepths) !== count($nodeIdSet)) {
            throw new InvalidArgumentException('nodeDepths must provide a depth entry for every subgraph node.');
        }
        ksort($validatedDepths, SORT_STRING);

        /** @var array<string, true> $seenTraversed */
        $seenTraversed = [];
        /** @var list<string> $validatedTraversed */
        $validatedTraversed = [];
        foreach ($traversedEdgeIds as $idx => $eid) {
            $id = GraphInput::nonBlankString($eid, "traversedEdgeIds.{$idx}");
            if (! isset($edgeIdSet[$id])) {
                throw new InvalidArgumentException("traversedEdgeIds.{$idx} ('{$id}') is not present in subgraph edges.");
            }
            if (! isset($seenTraversed[$id])) {
                $seenTraversed[$id] = true;
                $validatedTraversed[] = $id;
            }
        }
        sort($validatedTraversed, SORT_STRING);

        $this->snapshot = $snapshot;
        $this->nodes = $validatedNodes;
        $this->edges = $validatedEdges;
        $this->nodeDepths = $validatedDepths;
        $this->traversedEdgeIds = $validatedTraversed;
        $this->inducedEdgeSetComplete = $complete;
        $this->edgeSetSemantics = $complete
            ? self::SEMANTICS_INDUCED_COMPLETE
            : self::SEMANTICS_INDUCED_PARTIAL_BY_EDGE_LIMIT;
    }

    /**
     * @return list<string>
     */
    public function nodeIds(): array
    {
        return array_map(static fn (StructureNode $n): string => $n->reference->nodeId, $this->nodes);
    }

    /**
     * @return list<string>
     */
    public function edgeIds(): array
    {
        return array_map(static fn (TypedEdge $e): string => $e->id, $this->edges);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $nodeDepths = $this->nodeDepths;

        return [
            'node_count' => count($this->nodes),
            'edge_count' => count($this->edges),
            'traversed_edge_count' => count($this->traversedEdgeIds),
            'induced_edge_set_complete' => $this->inducedEdgeSetComplete,
            'edge_set_semantics' => $this->edgeSetSemantics,
            'traversed_edge_ids' => $this->traversedEdgeIds,
            'nodes' => array_map(
                static fn (StructureNode $n): array => [
                    'id' => $n->reference->nodeId,
                    'type' => $n->type->name,
                    'depth' => $nodeDepths[$n->reference->nodeId] ?? null,
                    'path' => $n->source?->path,
                    'start_line' => $n->source?->startLine,
                    'end_line' => $n->source?->endLine,
                    'content_sha256' => $n->source?->contentSha256,
                ],
                $this->nodes,
            ),
            'edges' => array_map(
                static fn (TypedEdge $e): array => [
                    'id' => $e->id,
                    'source' => $e->source->nodeId,
                    'target' => $e->target->nodeId,
                    'type' => $e->type->name,
                    'site' => $e->site === null ? null : [
                        'path' => $e->site->path,
                        'start_line' => $e->site->startLine,
                        'end_line' => $e->site->endLine,
                        'content_sha256' => $e->site->contentSha256,
                    ],
                ],
                $this->edges,
            ),
        ];
    }
}
