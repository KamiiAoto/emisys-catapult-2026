<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * Separates source-analysis truncation, exploration-limit truncation (depth/nodes/edges),
 * and returned-result projection truncation (`maxResults`) so they are never conflated (G1-P03-F1).
 *
 * Strictly separates exact matched total (`totalMatchedResultCount`, null when not fully enumerated)
 * from confirmed lower bound (`matchedResultCountLowerBound`) and `totalCountExact`.
 */
final readonly class TraversalLimitsReport
{
    public TraversalLimits $configuredLimits;

    public int $maxDepthReached;

    public int $visitedNodeCount;

    public int $processedEdgeCount;

    public ?int $totalMatchedResultCount;

    public int $matchedResultCountLowerBound;

    public bool $totalCountExact;

    public int $returnedResultCount;

    public bool $truncatedByDepth;

    public bool $truncatedByVisitedNodes;

    public bool $truncatedByProcessedEdges;

    public bool $sourceAnalysisTruncated;

    public bool $explorationTruncated;

    public bool $resultsTruncated;

    public function __construct(
        mixed $configuredLimits,
        mixed $maxDepthReached,
        mixed $visitedNodeCount,
        mixed $processedEdgeCount,
        mixed $totalMatchedResultCount,
        mixed $returnedResultCount,
        mixed $truncatedByDepth,
        mixed $truncatedByVisitedNodes,
        mixed $truncatedByProcessedEdges,
        mixed $sourceAnalysisTruncated,
        mixed $resultsTruncatedOverride = null,
        mixed $matchedResultCountLowerBound = null,
        mixed $totalCountExact = null,
    ) {
        if (! $configuredLimits instanceof TraversalLimits) {
            throw new InvalidArgumentException('configuredLimits must be an instance of TraversalLimits.');
        }

        $depthReached = GraphInput::nonNegativeInt($maxDepthReached, 'maxDepthReached');
        $visited = GraphInput::nonNegativeInt($visitedNodeCount, 'visitedNodeCount');
        $processed = GraphInput::nonNegativeInt($processedEdgeCount, 'processedEdgeCount');
        $returned = GraphInput::nonNegativeInt($returnedResultCount, 'returnedResultCount');
        $truncDepth = GraphInput::strictBool($truncatedByDepth, 'truncatedByDepth');
        $truncNodes = GraphInput::strictBool($truncatedByVisitedNodes, 'truncatedByVisitedNodes');
        $truncEdges = GraphInput::strictBool($truncatedByProcessedEdges, 'truncatedByProcessedEdges');
        $srcTrunc = GraphInput::strictBool($sourceAnalysisTruncated, 'sourceAnalysisTruncated');

        $totalMatched = $totalMatchedResultCount === null
            ? null
            : GraphInput::nonNegativeInt($totalMatchedResultCount, 'totalMatchedResultCount');

        $exact = $totalCountExact === null
            ? ($totalMatched !== null)
            : GraphInput::strictBool($totalCountExact, 'totalCountExact');

        if ($exact && $totalMatched === null) {
            throw new InvalidArgumentException('totalMatchedResultCount cannot be null when totalCountExact is true.');
        }
        if (! $exact && $totalMatched !== null) {
            throw new InvalidArgumentException('totalMatchedResultCount must be null when totalCountExact is false.');
        }

        if ($matchedResultCountLowerBound === null) {
            if ($totalMatched === null) {
                throw new InvalidArgumentException('matchedResultCountLowerBound is required when totalMatchedResultCount is null.');
            }
            $lowerBound = $totalMatched;
        } else {
            $lowerBound = GraphInput::nonNegativeInt($matchedResultCountLowerBound, 'matchedResultCountLowerBound');
        }

        if ($returned > $lowerBound) {
            throw new InvalidArgumentException('returnedResultCount cannot exceed matchedResultCountLowerBound.');
        }

        if ($exact && $totalMatched !== $lowerBound) {
            throw new InvalidArgumentException('matchedResultCountLowerBound must equal totalMatchedResultCount when totalCountExact is true.');
        }

        $explorationTruncated = $truncDepth || $truncNodes || $truncEdges;
        $resTrunc = $resultsTruncatedOverride === null
            ? ($lowerBound > $returned || (! $exact && ! $explorationTruncated))
            : GraphInput::strictBool($resultsTruncatedOverride, 'resultsTruncatedOverride');

        if ($exact && $resTrunc !== ($totalMatched > $returned)) {
            throw new InvalidArgumentException('resultsTruncated must match (totalMatchedResultCount > returnedResultCount) when totalCountExact is true.');
        }

        // Interrupted exploration need not have omitted any known results.
        if (! $exact && ! $resTrunc && (! $explorationTruncated || $lowerBound !== $returned)) {
            throw new InvalidArgumentException('An unknown total without omitted results requires interrupted exploration and all known matches returned.');
        }

        if (! $exact && $resTrunc && $lowerBound <= $returned && $returned < PHP_INT_MAX) {
            throw new InvalidArgumentException('matchedResultCountLowerBound must exceed returnedResultCount when totalCountExact is false.');
        }

        $this->configuredLimits = $configuredLimits;
        $this->maxDepthReached = $depthReached;
        $this->visitedNodeCount = $visited;
        $this->processedEdgeCount = $processed;
        $this->totalMatchedResultCount = $totalMatched;
        $this->matchedResultCountLowerBound = $lowerBound;
        $this->totalCountExact = $exact;
        $this->returnedResultCount = $returned;
        $this->truncatedByDepth = $truncDepth;
        $this->truncatedByVisitedNodes = $truncNodes;
        $this->truncatedByProcessedEdges = $truncEdges;
        $this->sourceAnalysisTruncated = $srcTrunc;
        $this->explorationTruncated = $explorationTruncated;
        $this->resultsTruncated = $resTrunc;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'configured' => $this->configuredLimits->toArray(),
            'max_depth_reached' => $this->maxDepthReached,
            'visited_node_count' => $this->visitedNodeCount,
            'processed_edge_count' => $this->processedEdgeCount,
            'total_matched_result_count' => $this->totalMatchedResultCount,
            'matched_result_count_lower_bound' => $this->matchedResultCountLowerBound,
            'total_count_exact' => $this->totalCountExact,
            'returned_result_count' => $this->returnedResultCount,
            'truncated_by_depth' => $this->truncatedByDepth,
            'truncated_by_visited_nodes' => $this->truncatedByVisitedNodes,
            'truncated_by_processed_edges' => $this->truncatedByProcessedEdges,
            'exploration_truncated' => $this->explorationTruncated,
            'results_truncated' => $this->resultsTruncated,
            'source_analysis_truncated' => $this->sourceAnalysisTruncated,
        ];
    }
}
