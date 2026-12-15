<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Traversal;

/**
 * Purpose-driven structural exploration modes adapted from Wayfarer principles (G1-P03).
 */
enum TraversalMode: string
{
    case DirectNeighbors = 'direct_neighbors';
    case ForwardReachability = 'forward_reachability';
    case BackwardReachability = 'backward_reachability';
    case ShortestPath = 'shortest_path';
    case DepthBoundedSubgraph = 'depth_bounded_subgraph';
}
