<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\GraphInput;

/**
 * Explicit exploration and projection limits for deterministic bounded traversal (G1-P03).
 *
 * Separates exploration bounds (`maxDepth`, `maxVisitedNodes`, `maxProcessedEdges`)
 * from returned result projection bounds (`maxResults`). Zero is explicitly permitted
 * as a boundary limit and never silently upgraded.
 */
final readonly class TraversalLimits
{
    public int $maxDepth;

    public int $maxVisitedNodes;

    public int $maxProcessedEdges;

    public int $maxResults;

    public function __construct(
        mixed $maxDepth = 10,
        mixed $maxVisitedNodes = 1_000,
        mixed $maxProcessedEdges = 5_000,
        mixed $maxResults = 500,
    ) {
        $this->maxDepth = GraphInput::nonNegativeInt($maxDepth, 'maxDepth');
        $this->maxVisitedNodes = GraphInput::nonNegativeInt($maxVisitedNodes, 'maxVisitedNodes');
        $this->maxProcessedEdges = GraphInput::nonNegativeInt($maxProcessedEdges, 'maxProcessedEdges');
        $this->maxResults = GraphInput::nonNegativeInt($maxResults, 'maxResults');
    }

    /**
     * @return array{max_depth: int, max_visited_nodes: int, max_processed_edges: int, max_results: int}
     */
    public function toArray(): array
    {
        return [
            'max_depth' => $this->maxDepth,
            'max_visited_nodes' => $this->maxVisitedNodes,
            'max_processed_edges' => $this->maxProcessedEdges,
            'max_results' => $this->maxResults,
        ];
    }
}
