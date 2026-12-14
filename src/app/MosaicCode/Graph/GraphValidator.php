<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

final class GraphValidator
{
    /**
     * An empty list means the graph passed reference validation. Coverage is independent.
     *
     * @return list<array{code: string, path: string}>
     */
    public function validate(GraphResult $graph): array
    {
        $violations = [];
        $nodeIds = [];
        foreach ($graph->nodes as $index => $node) {
            $path = "nodes.$index";
            if (! $graph->snapshot->equals($node->reference->snapshot)) {
                $violations[] = ['code' => 'snapshot_mismatch', 'path' => "$path.reference"];
            } else {
                $key = 'id:'.$node->reference->nodeId;
                if (isset($nodeIds[$key])) {
                    $violations[] = ['code' => 'duplicate_node_id', 'path' => "$path.reference.nodeId"];
                }
                $nodeIds[$key] = true;
            }

            if ($node->source !== null && ! $graph->snapshot->equals($node->source->snapshot)) {
                $violations[] = ['code' => 'snapshot_mismatch', 'path' => "$path.source"];
            }
        }

        $edgeIds = [];
        foreach ($graph->edges as $index => $edge) {
            $path = "edges.$index";
            $key = 'id:'.$edge->id;
            if (isset($edgeIds[$key])) {
                $violations[] = ['code' => 'duplicate_edge_id', 'path' => "$path.id"];
            }
            $edgeIds[$key] = true;

            foreach (['source' => $edge->source, 'target' => $edge->target] as $endpoint => $reference) {
                if (! $graph->snapshot->equals($reference->snapshot)) {
                    $violations[] = ['code' => 'snapshot_mismatch', 'path' => "$path.$endpoint"];
                } elseif (! isset($nodeIds['id:'.$reference->nodeId])) {
                    $violations[] = ['code' => 'missing_endpoint', 'path' => "$path.$endpoint"];
                }
            }

            if ($edge->site !== null && ! $graph->snapshot->equals($edge->site->snapshot)) {
                $violations[] = ['code' => 'snapshot_mismatch', 'path' => "$path.site"];
            }
        }

        return $violations;
    }
}
